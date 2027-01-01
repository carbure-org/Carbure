<?php

/**
 * ScamPrint.php
 *
 * Lab option (setting lab_scamprint, off by default): the labels of the transactions
 * checked against ScamPrint (https://github.com/carbure-org/Carbure-scamprint, MIT), an open
 * referential of the labels of suspicious bank transactions reported publicly (SEPA
 * direct debits without a mandate, hidden card subscriptions...).
 *
 * The server checks bsl-fr.yaml on GitHub when the option is on, at most once a week,
 * and downloads it only when it changed (conditional request with the ETag of the last
 * download, then a hash of its content); it keeps the entries it uses in
 * data/cache/scamprint.json: nothing about the instance is sent, a failure keeps the
 * previous list. Only the labels are checked: the normalization of the file, the
 * patterns of its entries (with their channel: card, SEPA direct debit, incoming
 * transfer, PayPal) and its allowlist, then, for a label nobody reported, the scoring of
 * its heuristics and contextual signals (ScamSignals). A match is a signal
 * ("label reported by other victims"), never a verdict.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use CurlHandle;
use Error;
use Throwable;

final class ScamPrint {

    /** The referential of France (the tests point CARBURE_SCAMPRINT_URL to their file) */
    public const URL = 'https://raw.githubusercontent.com/carbure-org/Carbure-scamprint/main/bsl-fr.yaml';

    /** Page of the referential, shown with the matches */
    public const PAGE = 'https://github.com/carbure-org/Carbure-scamprint';

    /** Environment variable replacing URL in the tests */
    public const TEST_URL_VARIABLE = 'CARBURE_SCAMPRINT_URL';

    /** Setting of the option ("1": on) */
    public const SETTING = 'lab_scamprint';

    /** Version of what is kept of the referential: an older one is downloaded again */
    private const FORMAT = 2;

    /** Seconds between two checks of the referential (a week) */
    public const INTERVAL = 604800;

    /** Largest referential accepted (bytes) */
    private const MAX_SIZE = 1048576;

    /** Channels of an entry; "all" matches any transaction */
    private const CHANNELS = ['card', 'sepa_debit', 'incoming_transfer', 'paypal', 'all'];

    /** Confidence of an entry (reliability of the signal, not gravity) */
    private const CONFIDENCES = ['low', 'medium', 'high'];

    /** Types of woob of each channel (7 card, 11 card summary, 12 deferred card, 2 order, 1 transfer, 13 instant transfer) */
    private const TYPES = ['card' => [7, 11, 12], 'sepa_debit' => [2], 'incoming_transfer' => [1, 13]];

    /** Start of a raw label giving its channel, when the type of woob does not */
    private const PREFIXES = [
        'card' => '/^((PAIEMENT|PAIEMT|ACHAT) (PAR )?(CARTE|CB)|CARTE X?\d{4}|CB )/',
        'sepa_debit' => '/^(PRLV|PRELEVEMENT)\b/',
        'incoming_transfer' => '/^VIR(EMENT)?\b/',
        'paypal' => '/PAYPAL/',
    ];

    /** Accented letters (upper case) and their letter without accent */
    private const ACCENTS = [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE', 'Ç' => 'C',
        'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O', 'Œ' => 'OE',
        'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'Ÿ' => 'Y', 'ß' => 'SS',
    ];

    /** Cache file of the entries (tests: a file of their own) */
    public static ?string $cacheFile = null;

    /** @var array<string, mixed>|null The referential read in this request */
    private static ?array $list = null;

    /** ETag of the last answer of GitHub (null: none) */
    private static ?string $etag = null;

    /**
     * Whether the option is on.
     *
     * @return bool
     */
    public static function enabled(): bool
    {
        return Setting::get(self::SETTING, '0') === '1';
    }

    /**
     * Turn the option on or off; turned on, the referential is downloaded at once.
     *
     * @param bool          $enabled On
     * @param callable|null $fetch   The referential, raw (null: failed); the HTTP call by default
     * @return void
     */
    public static function setEnabled(bool $enabled, ?callable $fetch = null): void
    {
        Setting::set(self::SETTING, $enabled ? '1' : '0');
        if ($enabled) {
            self::refresh($fetch, null, true);
        }
    }

    /**
     * The state of the option, for the administrators.
     *
     * @return array{enabled: bool, source: string, version: int|string|null, updated_at: string|null, entries: int, checked_at: string|null, error: string|null}
     */
    public static function status(): array
    {
        $list = self::list();
        $checked = Setting::get('lab_scamprint_checked_at');
        $error = Setting::get('lab_scamprint_error');
        return [
            'enabled' => self::enabled(),
            'source' => self::PAGE,
            'version' => $list['version'] ?? null,
            'updated_at' => $list['updated_at'] ?? null,
            'entries' => count($list['entries'] ?? []),
            'checked_at' => $checked === '' ? null : $checked,
            'error' => $error === '' ? null : $error,
        ];
    }

    /**
     * Check the referential again when the option is on and the last check is a week old
     * (or always, $force), and keep it only when it changed: a conditional request (the
     * ETag of the last download), then a hash of its content. A failure keeps the previous
     * referential, and is kept for the administrators.
     *
     * @param callable|null $fetch The referential, raw, given the ETag kept ('' if none): null if
     *                             failed, false if not modified; the HTTP call by default
     * @param int|null      $now   Current time (tests)
     * @param bool          $force Even if the last check is recent
     * @return bool Whether a new referential was kept
     */
    public static function refresh(?callable $fetch = null, ?int $now = null, bool $force = false): bool
    {
        $now ??= time();
        if (!self::enabled() || (!$force && !self::due($now))) {
            return false;
        }
        Setting::set('lab_scamprint_checked_at', date('Y-m-d H:i:s', $now));
        try {
            $changed = self::update($fetch ?? [self::class, 'fetch']);
        } catch (Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 200);
            Logger::warn("ScamPrint not updated: $message");
            Setting::set('lab_scamprint_error', $message);
            return false;
        }
        Setting::set('lab_scamprint_error', '');
        return $changed;
    }

    /**
     * The entries a referential gives, checked: its normalization, the label entries
     * (not obsolete, with a valid pattern), the allowlist, the categories and the places
     * to report a fraud.
     *
     * @param mixed $document The referential, read
     * @return array<string, mixed> version, updated_at, steps, entries, allowlist, categories, resources,
     *                              heuristics, signals, thresholds (see ScamSignals)
     * @throws Error If it is not a referential of ScamPrint or has no valid entry (400)
     */
    public static function compile(mixed $document): array
    {
        if (!is_array($document) || !is_array($document['entries'] ?? null)) {
            throw new Error('not a ScamPrint referential', 400);
        }
        $entries = array_values(array_filter(array_map([self::class, 'entry'], $document['entries'])));
        if (!$entries) {
            throw new Error('no valid entry in the referential', 400);
        }
        $version = $document['version'] ?? null;
        return [
            'version' => is_int($version) || is_string($version) ? $version : null,
            'updated_at' => is_string($document['updated_at'] ?? null) ? $document['updated_at'] : null,
            'steps' => self::steps($document['normalization']['steps'] ?? []),
            'entries' => $entries,
            'allowlist' => self::patterns(array_column(self::listOf($document['allowlist'] ?? null), 'pattern')),
            'categories' => self::categories($document['categories'] ?? null),
            'resources' => self::resources($document['resources'] ?? null),
            'format' => self::FORMAT,
        ] + ScamSignals::compile($document);
    }

    /**
     * The entry of the referential a label matches, when the option is on.
     *
     * @param string    $label  The label of the transaction
     * @param int       $type   The type of woob of the transaction (0: unknown)
     * @param float     $amount The amount (positive: income)
     * @return array<string, mixed>|null id, category, category_text, confidence, advice, remedy, sources; null if none
     */
    public static function match(string $label, int $type, float $amount): ?array
    {
        $list = self::enabled() ? self::list() : null;
        return $list === null ? null : self::matchIn($list, $label, $type, $amount);
    }

    /**
     * Add to each transaction that matches the referential its entry (key scam), else what
     * makes it look like a known scam (key suspicion, see ScamSignals), when the option is on.
     *
     * @param list<array<string, mixed>> $transactions The transactions (label, type, amount)
     * @return list<array<string, mixed>>
     */
    public static function annotate(array $transactions): array
    {
        $list = self::enabled() ? self::list() : null;
        if ($list === null) {
            return $transactions;
        }
        $signals = self::signalsOf($list);
        foreach ($transactions as &$transaction) {
            $match = self::matchIn($list, stripslashes((string)$transaction['label']), (int)($transaction['type'] ?? 0),
                (float)$transaction['amount']);
            $suspicion = $match === null ? $signals->evaluate($transaction) : null;
            $transaction += array_filter(['scam' => $match, 'suspicion' => $suspicion]);
        }
        return $transactions;
    }

    /**
     * The scoring of the transactions whose label nobody reported, the history of the
     * household read when it is needed; null when the option is off.
     *
     * @return ScamSignals|null
     */
    public static function signals(): ?ScamSignals
    {
        $list = self::enabled() ? self::list() : null;
        return $list === null ? null : self::signalsOf($list);
    }

    /**
     * The scoring of a referential on the transactions of the household.
     *
     * @param array<string, mixed> $list The referential (compiled)
     * @return ScamSignals
     */
    private static function signalsOf(array $list): ScamSignals
    {
        $micro = Db::select("SELECT DISTINCT rdate FROM bank_transaction WHERE amount > 0 AND amount <= ?", "d", ScamSignals::MICRO_MAX)
            ->fetch_all(MYSQLI_NUM);
        // A split transaction counts once: its parts have its label
        return new ScamSignals($list, array_map('strval', array_column($micro, 0)), fn(): iterable => Db::select(
            "SELECT id, rdate, label, amount FROM bank_transaction WHERE amount < 0 AND split_of IS NULL ORDER BY rdate, id", ""));
    }

    /**
     * Whether a label is an official one of the allowlist of a referential.
     *
     * @param array<string, mixed> $list  The referential (compiled)
     * @param string               $label The label
     * @return bool
     */
    public static function isAllowed(array $list, string $label): bool
    {
        foreach ($list['allowlist'] as $pattern) {
            if (self::matchesLabel($list, $pattern, $label)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a pattern of a referential matches a label, normalized with and without its domains.
     *
     * @param array<string, mixed> $list    The referential (compiled)
     * @param string               $pattern The expression (delimited)
     * @param string               $label   The label
     * @return bool
     */
    public static function matchesLabel(array $list, string $pattern, string $label): bool
    {
        return self::matches($pattern, self::labels($list, $label));
    }

    /**
     * A label normalized, with its domains turned into words and kept.
     *
     * @param array<string, mixed> $list  The referential (compiled)
     * @param string               $label The label
     * @return list<string>
     */
    private static function labels(array $list, string $label): array
    {
        return array_values(array_unique([self::normalize($label, $list['steps']), self::normalize($label, $list['steps'], true)]));
    }

    /**
     * The channel of an entry, "all" when the referential gives none (or an unknown one).
     *
     * @param mixed $channel The channel, read
     * @return string
     */
    public static function channelOf(mixed $channel): string
    {
        return is_string($channel) && in_array($channel, self::CHANNELS, true) ? $channel : 'all';
    }

    /**
     * Where to report a fraud, and the page of the referential (the option on).
     *
     * @return array{enabled: bool, source: string, resources: list<array{name: string, usage: string, url: string}>}
     */
    public static function resourcesOf(): array
    {
        $list = self::enabled() ? self::list() : null;
        return ['enabled' => $list !== null, 'source' => self::PAGE, 'resources' => $list['resources'] ?? []];
    }

    /**
     * A label normalized as the referential says (upper case, no accent, prefixes of the
     * bank removed...).
     *
     * @param string                    $label The label
     * @param list<array<string, mixed>> $steps The steps of the normalization (compiled)
     * @param bool                      $keepDomains Skip the "replace" steps, which turn the dots of a domain into spaces
     * @return string
     */
    public static function normalize(string $label, array $steps, bool $keepDomains = false): string
    {
        foreach ($steps as $step) {
            if (!$keepDomains || $step['step'] !== 'replace') {
                $label = self::apply($step, $label);
            }
        }
        return $label;
    }

    /**
     * The channels of a transaction: from its type of woob, else from its label. Empty
     * when unknown (every entry may then match).
     *
     * @param string $label  The label
     * @param int    $type   The type of woob
     * @param float  $amount The amount
     * @return list<string>
     */
    public static function channels(string $label, int $type, float $amount): array
    {
        $upper = self::upper($label);
        $channels = [];
        foreach (self::PREFIXES as $channel => $prefix) {
            if (in_array($type, self::TYPES[$channel] ?? [], true) || preg_match($prefix, $upper)) {
                $channels[] = $channel;
            }
        }
        // A transfer is a channel of the referential only when it is received
        return array_values(array_filter($channels, fn(string $channel): bool => $channel !== 'incoming_transfer' || $amount > 0));
    }

    /**
     * Forget the referential read in this request (tests).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$list = null;
    }

    /**
     * The entry a label matches in a referential (allowlist first, then the entries in
     * their order, on the channel of the transaction).
     *
     * @param array<string, mixed> $list   The referential (compiled)
     * @param string               $label  The label
     * @param int                  $type   The type of woob
     * @param float                $amount The amount
     * @return array<string, mixed>|null
     */
    public static function matchIn(array $list, string $label, int $type, float $amount): ?array
    {
        if (self::isAllowed($list, $label)) {
            return null;
        }
        $labels = self::labels($list, $label);
        $channels = self::channels($label, $type, $amount);
        foreach ($list['entries'] as $entry) {
            $channel = $entry['channel'];
            if (($channel === 'all' || !$channels || in_array($channel, $channels, true)) && self::matches($entry['pattern'], $labels)) {
                return self::describe($entry, $list['categories']);
            }
        }
        return null;
    }

    /**
     * What a match tells the household.
     *
     * @param array<string, mixed>                $entry      The entry
     * @param array<string, array<string, string>> $categories The categories of the referential
     * @return array<string, mixed>
     */
    private static function describe(array $entry, array $categories): array
    {
        $category = $categories[$entry['category']] ?? [];
        return [
            'id' => $entry['id'],
            'category' => $entry['category'],
            'category_text' => $category['description'] ?? null,
            'confidence' => $entry['confidence'],
            'advice' => $entry['advice'],
            'remedy' => $category['remedy'] ?? null,
            'sources' => $entry['sources'],
        ];
    }

    /**
     * Whether a pattern matches one of the labels (an error of the expression: no match).
     *
     * @param string       $pattern The expression (delimited)
     * @param list<string> $labels  The labels
     * @return bool
     */
    private static function matches(string $pattern, array $labels): bool
    {
        foreach ($labels as $label) {
            if (@preg_match($pattern, $label) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Apply one step of the normalization.
     *
     * @param array<string, mixed> $step  The step (compiled)
     * @param string               $label The label
     * @return string
     */
    private static function apply(array $step, string $label): string
    {
        switch ($step['step']) {
            case 'uppercase':
                return mb_strtoupper($label, 'UTF-8');
            case 'strip_accents':
                return strtr($label, self::ACCENTS);
            case 'collapse_spaces':
                return trim((string)preg_replace('/\s+/u', ' ', $label));
            case 'replace':
                return @preg_replace($step['from'], $step['to'], $label) ?? $label;
            case 'strip_prefixes':
                // The first prefix found only: the bank writes one
                foreach ($step['patterns'] as $pattern) {
                    $stripped = @preg_replace($pattern, '', $label, 1, $count);
                    if ($count > 0 && $stripped !== null) {
                        return ltrim($stripped);
                    }
                }
                return $label;
            default:
                return @preg_replace($step['patterns'], ' ', $label) ?? $label;
        }
    }

    /**
     * A label in upper case without accents.
     *
     * @param string $label The label
     * @return string
     */
    private static function upper(string $label): string
    {
        return strtr(mb_strtoupper(trim($label), 'UTF-8'), self::ACCENTS);
    }

    /**
     * The steps of the normalization of a referential, compiled (unknown steps skipped).
     *
     * @param mixed $steps The steps, read
     * @return list<array<string, mixed>>
     */
    private static function steps(mixed $steps): array
    {
        $compiled = [];
        foreach (self::listOf($steps) as $step) {
            $name = is_string($step) ? $step : (is_array($step) ? (string)array_key_first($step) : '');
            $value = is_array($step) ? $step[$name] : null;
            $one = self::step($name, $value);
            if ($one !== null) {
                $compiled[] = $one;
            }
        }
        return $compiled;
    }

    /**
     * One step of the normalization, compiled.
     *
     * @param string $name  The step
     * @param mixed  $value Its parameters
     * @return array<string, mixed>|null Null for an unknown or invalid step
     */
    private static function step(string $name, mixed $value): ?array
    {
        if (in_array($name, ['uppercase', 'strip_accents', 'collapse_spaces'], true)) {
            return ['step' => $name];
        }
        if ($name === 'replace' && is_array($value) && is_string($value['to'] ?? null)) {
            $from = self::patterns([$value['from'] ?? null]);
            return $from ? ['step' => 'replace', 'from' => $from[0], 'to' => $value['to']] : null;
        }
        if ($name === 'strip_prefixes' || $name === 'strip_patterns') {
            $patterns = self::patterns(self::listOf($value));
            return $patterns ? ['step' => $name, 'patterns' => $patterns] : null;
        }
        return null;
    }

    /**
     * A label entry of a referential, checked.
     *
     * @param mixed $entry The entry, read
     * @return array<string, mixed>|null Null for an entry not used (heuristic, obsolete, invalid)
     */
    private static function entry(mixed $entry): ?array
    {
        if (!is_array($entry) || ($entry['type'] ?? 'label') !== 'label' || ($entry['status'] ?? '') === 'obsolete') {
            return null;
        }
        $pattern = self::patterns([$entry['pattern'] ?? null]);
        $id = $entry['id'] ?? null;
        if (!$pattern || !is_string($id) || !is_string($entry['category'] ?? null)) {
            return null;
        }
        return [
            'id' => $id,
            'pattern' => $pattern[0],
            'channel' => self::channelOf($entry['channel'] ?? null),
            'category' => $entry['category'],
            'confidence' => in_array($entry['confidence'] ?? null, self::CONFIDENCES, true) ? $entry['confidence'] : 'low',
            'advice' => is_string($entry['advice'] ?? null) ? trim($entry['advice']) : null,
            'sources' => self::urls($entry['sources'] ?? null),
        ];
    }

    /**
     * The valid regular expressions of a list, delimited (an invalid one is skipped).
     *
     * @param list<mixed> $patterns The expressions of the referential
     * @return list<string>
     */
    public static function patterns(array $patterns): array
    {
        $valid = [];
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || $pattern === '') {
                continue;
            }
            $delimited = '~' . str_replace('~', '\~', $pattern) . '~u';
            if (@preg_match($delimited, '') !== false) {
                $valid[] = $delimited;
            }
        }
        return $valid;
    }

    /**
     * The categories of a referential: their description and their remedy.
     *
     * @param mixed $categories The categories, read
     * @return array<string, array<string, string>>
     */
    private static function categories(mixed $categories): array
    {
        $compiled = [];
        foreach (is_array($categories) ? $categories : [] as $key => $category) {
            if (is_array($category)) {
                $compiled[(string)$key] = array_map('trim', array_filter([
                    'description' => $category['description'] ?? null,
                    'remedy' => $category['remedy'] ?? null,
                ], 'is_string'));
            }
        }
        return $compiled;
    }

    /**
     * The places to report a fraud of a referential (https links only).
     *
     * @param mixed $resources The resources, read
     * @return list<array{name: string, usage: string, url: string}>
     */
    private static function resources(mixed $resources): array
    {
        $compiled = [];
        foreach (self::listOf($resources) as $resource) {
            $url = is_array($resource) ? self::urls([$resource['url'] ?? null]) : [];
            if ($url && is_scalar($resource['name'] ?? null)) {
                $compiled[] = ['name' => (string)$resource['name'], 'usage' => is_string($resource['usage'] ?? null) ? $resource['usage'] : '',
                    'url' => $url[0]];
            }
        }
        return $compiled;
    }

    /**
     * The web links of a list (http and https only: they are shown as links).
     *
     * @param mixed $urls The links, read
     * @return list<string>
     */
    private static function urls(mixed $urls): array
    {
        return array_values(array_filter(self::listOf($urls),
            fn(mixed $url): bool => is_string($url) && preg_match('#^https?://[^\s"<>]+$#', $url) === 1));
    }

    /**
     * A sequence of the referential, or an empty list.
     *
     * @param mixed $value The value, read
     * @return list<mixed>
     */
    private static function listOf(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * Download the referential when it changed, and keep it.
     *
     * @param callable $fetch The referential, raw, given the ETag kept (null: failed, false: not modified)
     * @return bool Whether a new referential was kept (false: unchanged)
     * @throws Error If it cannot be downloaded, read or kept
     */
    private static function update(callable $fetch): bool
    {
        // Without a referential kept, nothing to compare with: downloaded in full
        $known = self::isCurrent();
        self::$etag = null;
        $yaml = $fetch($known ? Setting::get('lab_scamprint_etag') : '');
        if ($yaml === false && $known) {
            return false;
        }
        if (!is_string($yaml)) {
            throw new Error('the referential cannot be downloaded');
        }
        $hash = hash('sha256', $yaml);
        $changed = false;
        if (!$known || $hash !== Setting::get('lab_scamprint_hash')) {
            self::save(self::compile(Yaml::parse($yaml)));
            Setting::set('lab_scamprint_hash', $hash);
            $changed = true;
        }
        Setting::set('lab_scamprint_etag', self::$etag ?? '');
        return $changed;
    }

    /**
     * The referential kept, null if none (never downloaded, or an unreadable cache).
     *
     * @return array<string, mixed>|null
     */
    private static function list(): ?array
    {
        if (self::$list === null) {
            $file = self::file();
            $content = is_file($file) ? @file_get_contents($file) : false;
            $list = is_string($content) ? json_decode($content, true) : null;
            self::$list = is_array($list) && is_array($list['entries'] ?? null) ? $list : null;
        }
        return self::$list;
    }

    /**
     * Whether the referential kept has all that this version of Carbure uses.
     *
     * @return bool False if there is none, or if an older version kept it
     */
    private static function isCurrent(): bool
    {
        return (self::list()['format'] ?? null) === self::FORMAT;
    }

    /**
     * Keep a referential.
     *
     * @param array<string, mixed> $list The referential (compiled)
     * @return void
     * @throws Error If the cache cannot be written
     */
    private static function save(array $list): void
    {
        $file = self::file();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new Error("the cache folder cannot be created");
        }
        if (@file_put_contents($file, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new Error("the cache cannot be written");
        }
        self::$list = $list;
    }

    /**
     * The cache file of the referential.
     *
     * @return string
     */
    private static function file(): string
    {
        return self::$cacheFile ?? Config::get('data_dir') . '/cache/scamprint.json';
    }

    /**
     * Whether the last check is a week old (or there was none, or an older version of
     * Carbure made it).
     *
     * @param int $now Current time
     * @return bool
     */
    private static function due(int $now): bool
    {
        $checked = strtotime(Setting::get('lab_scamprint_checked_at'));
        return $checked === false || (self::list() !== null && !self::isCurrent()) || $now - $checked >= self::INTERVAL;
    }

    /**
     * The referential from GitHub, unless it did not change since the ETag given (its
     * ETag kept in self::$etag).
     *
     * @param string $etag ETag of the referential kept ('': none, downloaded in full)
     * @return string|false|null Its content, false when not modified, null when it cannot be downloaded
     */
    private static function fetch(string $etag = ''): string|false|null
    {
        $test = getenv(self::TEST_URL_VARIABLE);
        $test = is_string($test) && $test !== '' ? $test : null;
        $curl = curl_init($test ?? self::URL);
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => self::headers($etag),
            CURLOPT_HEADERFUNCTION => self::header(...),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_MAXFILESIZE => self::MAX_SIZE,
            // A local file only for the tests (their referential)
            CURLOPT_PROTOCOLS => $test !== null ? CURLPROTO_HTTPS | CURLPROTO_HTTP | CURLPROTO_FILE : CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $response = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($code === 304) {
            return false;
        }
        if (!is_string($response) || ($code !== 200 && $code !== 0) || strlen($response) > self::MAX_SIZE) {
            Logger::info("ScamPrint cannot be downloaded: " . (is_string($response) ? "HTTP $code" : curl_error($curl)));
            return null;
        }
        return $response;
    }

    /**
     * The headers of the request: a conditional one with the ETag kept, GitHub then
     * answers 304, without the file, when it did not change.
     *
     * @param string $etag ETag of the referential kept ('': none)
     * @return list<string>
     */
    private static function headers(string $etag): array
    {
        $headers = ['User-Agent: Carbure'];
        if (preg_match('/^(W\/)?"[^"\r\n]{1,200}"$/', $etag) === 1) {
            $headers[] = "If-None-Match: $etag";
        }
        return $headers;
    }

    /**
     * Keep the ETag of an answer (header callback of cURL).
     *
     * @param CurlHandle $curl   The handle
     * @param string     $header One header line
     * @return int Its length (read)
     */
    private static function header(CurlHandle $curl, string $header): int
    {
        if (preg_match('/^etag:\s*((W\/)?"[^"\r\n]{1,200}")\s*$/i', $header, $match) === 1) {
            self::$etag = $match[1];
        }
        return strlen($header);
    }
}
