<?php

/**
 * ScamSignals.php
 *
 * The scoring of ScamPrint (#695): a transaction whose label nobody reported may still look
 * like a known scam. Its score adds the weights of the generic patterns of the referential
 * (heuristics) and of the signals of its context (contextual_signals) computed here:
 *
 * - s-nouveau-creancier-sepa: first direct debit of a creditor;
 * - s-montant-signature: one of the amounts seen in the scams reported;
 * - s-micro-virement-puis-prelevement: a new creditor in the 30 days after a transfer of a
 *   few cents received;
 * - s-petit-paiement-puis-recurrent: second payment to a merchant, much higher than the first
 *   one, of a few euros (only with a pattern or an amount of the referential: a first small
 *   purchase in a shop means nothing).
 *
 * s-frais-etranger-recurrent is not computed: the fees of a bank are not recognized.
 *
 * Only an expense to a creditor new to the household is scored (or its second payment): a
 * merchant already known is never suspicious. The history must go back HISTORY_DAYS before
 * the transaction, every creditor being new at first. The thresholds of the referential
 * give the level: information ("do you recognize it?") or alert.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Closure;

final class ScamSignals {

    /** Days of history needed before a transaction to tell that its creditor is new */
    private const HISTORY_DAYS = 60;

    /** Days after a micro-transfer, or after a first small payment, when the next debit is suspicious */
    private const MICRO_DAYS = 30;
    private const SECOND_DAYS = 60;

    /** Bounds of the amounts of the signals */
    public const MICRO_MAX = 0.05;
    private const SMALL_MAX = 5.0;
    private const SECOND_MIN = 20.0;
    private const SECOND_MAX = 80.0;

    /** Signals computed here */
    private const NEW_CREDITOR = 's-nouveau-creancier-sepa';
    private const SIGNATURE = 's-montant-signature';
    private const MICRO = 's-micro-virement-puis-prelevement';
    private const SECOND = 's-petit-paiement-puis-recurrent';

    /** Thresholds of the score, when the referential gives none */
    private const THRESHOLDS = ['information' => 2, 'alert' => 4];

    /** @var array{start: string, creditors: array<string, list<array{id: int, date: string, amount: float}>>}|null The history, once read */
    private ?array $history = null;

    /** @var array<string, string> Key of the creditor of each label already normalized */
    private array $keys = [];

    /**
     * Build the scoring of a referential.
     *
     * @param array<string, mixed> $list  The referential, compiled (ScamPrint::compile())
     * @param list<string>         $micro Real dates of the transfers of a few cents received (MICRO_MAX at most)
     * @param Closure(): iterable<array<string, mixed>> $load Gives the expenses of the household {id, rdate, label,
     *                                    amount}, oldest first: called once, and only when a transaction needs them
     */
    public function __construct(private array $list, private array $micro, private Closure $load)
    {
    }

    /**
     * What the scoring uses of a referential, checked.
     *
     * @param array<mixed> $document The referential, read
     * @return array{heuristics: list<array<string, mixed>>, signals: array<string, array<string, mixed>>, thresholds: array{information: int, alert: int}}
     */
    public static function compile(array $document): array
    {
        $signals = [];
        foreach (self::items($document['contextual_signals'] ?? null) as $signal) {
            if (in_array($signal['id'], [self::NEW_CREDITOR, self::SIGNATURE, self::MICRO, self::SECOND], true)) {
                $signals[$signal['id']] = self::scored($signal) + ['amounts' => self::cents($signal['amounts'] ?? null)];
            }
        }
        $heuristics = [];
        foreach (self::items($document['heuristics'] ?? null) as $heuristic) {
            $pattern = ScamPrint::patterns([$heuristic['pattern'] ?? null]);
            if ($pattern) {
                $heuristics[] = self::scored($heuristic) + ['pattern' => $pattern[0], 'channel' => ScamPrint::channelOf($heuristic['channel'] ?? null)];
            }
        }
        $thresholds = $document['score_thresholds'] ?? null;
        $threshold = fn(string $level): int => is_int($thresholds[$level] ?? null) && $thresholds[$level] > 0 ? $thresholds[$level] : self::THRESHOLDS[$level];
        return ['heuristics' => $heuristics, 'signals' => $signals,
            'thresholds' => ['information' => $threshold('information'), 'alert' => $threshold('alert')]];
    }

    /**
     * The suspicion on a transaction whose label nobody reported.
     *
     * @param array<string, mixed> $row The transaction (id, rdate, label, type, amount)
     * @return array{score: int, level: string, signals: list<array{id: string, text: string|null}>}|null
     *         level: information or alert; null below the first threshold
     */
    public function evaluate(array $row): ?array
    {
        $amount = (float)$row['amount'];
        $label = stripslashes((string)$row['label']);
        if ($amount >= 0 || ScamPrint::isAllowed($this->list, $label)) {
            return null;
        }
        $channels = ScamPrint::channels($label, (int)($row['type'] ?? 0), $amount);
        $signals = $this->patterns($label, $channels);
        if (in_array((int)round(-$amount * 100), $this->signal(self::SIGNATURE)['amounts'] ?? [], true)) {
            $signals[] = $this->signal(self::SIGNATURE);
        }
        $context = $this->context($row, $signals !== [], in_array('sepa_debit', $channels, true));
        return $context === null ? null : $this->level(array_merge($signals, $context));
    }

    /**
     * The signals of the context of an expense.
     *
     * @param array<string, mixed> $row    The transaction
     * @param bool                 $signal Its label or its amount is already a signal
     * @param bool                 $debit  A SEPA direct debit
     * @return list<array<string, mixed>>|null The signals, null when nothing is suspicious (a known creditor)
     */
    private function context(array $row, bool $signal, bool $debit): ?array
    {
        $date = (string)($row['rdate'] ?? $row['date'] ?? '');
        $micro = $debit && $this->followsMicroTransfer($date);
        // The history is only read for a transaction that may reach a threshold
        $before = $signal || $micro ? $this->before($row, $date) : null;
        if ($before === []) {
            return array_merge($debit ? [$this->signal(self::NEW_CREDITOR)] : [], $micro ? [$this->signal(self::MICRO)] : []);
        }
        return $signal && count($before ?? []) === 1 && self::isSecondPayment($before[0], (float)$row['amount'], $date)
            ? [$this->signal(self::SECOND)] : null;
    }

    /**
     * The score of signals and its level.
     *
     * @param list<array<string, mixed>> $signals The signals (an empty one is left out)
     * @return array{score: int, level: string, signals: list<array{id: string, text: string|null}>}|null
     */
    private function level(array $signals): ?array
    {
        $signals = array_values(array_filter($signals));
        $score = array_sum(array_column($signals, 'weight'));
        $thresholds = $this->list['thresholds'] ?? self::THRESHOLDS;
        if ($score < $thresholds['information']) {
            return null;
        }
        return ['score' => $score, 'level' => $score >= $thresholds['alert'] ? 'alert' : 'information',
            'signals' => array_map(fn(array $signal): array => ['id' => $signal['id'], 'text' => $signal['text']], $signals)];
    }

    /**
     * The generic patterns a label matches, on its channel.
     *
     * @param string       $label    The label
     * @param list<string> $channels The channels of the transaction (empty: unknown)
     * @return list<array<string, mixed>> The heuristics
     */
    private function patterns(string $label, array $channels): array
    {
        return array_values(array_filter($this->list['heuristics'] ?? [], fn(array $heuristic): bool =>
            ($heuristic['channel'] === 'all' || in_array($heuristic['channel'], $channels, true))
            && ScamPrint::matchesLabel($this->list, $heuristic['pattern'], $label)));
    }

    /**
     * A signal of the referential.
     *
     * @param string $id Its id
     * @return array<string, mixed> The signal, empty when the referential does not have it
     */
    private function signal(string $id): array
    {
        return $this->list['signals'][$id] ?? [];
    }

    /**
     * The payments to the creditor of an expense before it.
     *
     * @param array<string, mixed> $row  The transaction
     * @param string               $date Its real date
     * @return list<array{id: int, date: string, amount: float}>|null The payments, oldest first (two at most); null
     *                                                               when the history is too short to tell
     */
    private function before(array $row, string $date): ?array
    {
        $history = $this->history();
        $key = $this->key(stripslashes((string)$row['label']));
        if ($key === '' || $history['start'] === '' || self::days($history['start'], $date) < self::HISTORY_DAYS) {
            return null;
        }
        $id = (int)($row['id'] ?? 0);
        $before = array_filter($history['creditors'][$key] ?? [], fn(array $payment): bool => $payment['id'] !== $id
            && ($payment['date'] < $date || ($payment['date'] === $date && $payment['id'] < $id)));
        return array_slice(array_values($before), 0, 2);
    }

    /**
     * The history of the household: its start and the first payments to each creditor.
     *
     * @return array{start: string, creditors: array<string, list<array{id: int, date: string, amount: float}>>}
     */
    private function history(): array
    {
        if ($this->history !== null) {
            return $this->history;
        }
        $history = ['start' => '', 'creditors' => []];
        foreach (($this->load)() as $row) {
            $date = (string)$row['rdate'];
            $history['start'] = $history['start'] === '' ? $date : $history['start'];
            $key = $this->key(stripslashes((string)$row['label']));
            // The first ones are enough: the creditor is known after them
            if (count($history['creditors'][$key] ?? []) < 3) {
                $history['creditors'][$key][] = ['id' => (int)$row['id'], 'date' => $date, 'amount' => (float)$row['amount']];
            }
        }
        return $this->history = $history;
    }

    /**
     * Key of the creditor of a label: the label normalized by the referential, without its numbers.
     *
     * @param string $label The label
     * @return string The key, '' when the label has no letter
     */
    private function key(string $label): string
    {
        return $this->keys[$label] ??= SpendingAnalysis::seriesKey(ScamPrint::normalize($label, $this->list['steps'] ?? []), -1);
    }

    /**
     * Whether a transfer of a few cents was received in the MICRO_DAYS days before a date.
     *
     * @param string $date The date
     * @return bool
     */
    private function followsMicroTransfer(string $date): bool
    {
        foreach ($this->micro as $micro) {
            if ($micro <= $date && self::days($micro, $date) <= self::MICRO_DAYS) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an expense is the much higher payment that follows a first one of a few euros.
     *
     * @param array{id: int, date: string, amount: float} $first  The first payment
     * @param float                                       $amount The amount of the expense (negative)
     * @param string                                      $date   Its date
     * @return bool
     */
    private static function isSecondPayment(array $first, float $amount, string $date): bool
    {
        return -$first['amount'] <= self::SMALL_MAX && -$amount >= self::SECOND_MIN && -$amount <= self::SECOND_MAX
            && self::days($first['date'], $date) <= self::SECOND_DAYS;
    }

    /**
     * Days between two dates.
     *
     * @param string $from The first one (YYYY-MM-DD)
     * @param string $to   The last one
     * @return int
     */
    private static function days(string $from, string $to): int
    {
        return (int)floor(((int)strtotime("$to UTC") - (int)strtotime("$from UTC")) / 86400);
    }

    /**
     * The id, the text and the weight of an item of the referential.
     *
     * @param array<mixed> $item The item, read (see items())
     * @return array{id: string, text: string|null, weight: int}
     */
    private static function scored(array $item): array
    {
        return ['id' => (string)$item['id'], 'text' => is_string($item['description'] ?? null) ? trim($item['description']) : null,
            'weight' => (int)$item['weight']];
    }

    /**
     * The items of a list of the referential that have an id and a weight.
     *
     * @param mixed $items The list, read
     * @return list<array<mixed>>
     */
    private static function items(mixed $items): array
    {
        return array_values(array_filter(is_array($items) ? $items : [], fn(mixed $item): bool => is_array($item)
            && is_string($item['id'] ?? null) && is_int($item['weight'] ?? null) && $item['weight'] > 0));
    }

    /**
     * Amounts in cents.
     *
     * @param mixed $amounts The amounts, read
     * @return list<int>
     */
    private static function cents(mixed $amounts): array
    {
        return array_map(fn(mixed $amount): int => (int)round((float)$amount * 100), array_values(array_filter(is_array($amounts) ? $amounts : [], 'is_numeric')));
    }
}
