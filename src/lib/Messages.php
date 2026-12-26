<?php

/**
 * Messages.php
 *
 * Texts written by the server to a user (notifications pushed or emailed), in the
 * language of his profile (users.language: fr, en, es, it, de or pt; anything else gives
 * fr, as the installation does), and the format of the amounts and dates in that language.
 * The texts are in the translation files of the portal (portal/i18n/<language>.json,
 * object serverMessages), so that a translator works in a single place.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Exception;

final class Messages {

    /** Languages of the messages; the first one is the default */
    const LANGUAGES = ['fr', 'en', 'es', 'it', 'de', 'pt'];

    /** Key of the texts of the server in portal/i18n/<language>.json (the other ones are of the portal) */
    private const SECTION = 'serverMessages';

    /** @var array<string, array<string, string>> Texts by language and key, read once per request */
    private static array $texts = [];

    /** Short names of the months in English (no locale data needed) */
    private const MONTHS_EN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /** Separators of the amounts by language: [decimal, thousands] */
    /** Code of a currency (ISO 4217) */
    public const CURRENCY = '/^[A-Z]{3}$/';

    /** Symbol of the most common currencies (the code for the others), as in the portal */
    private const CURRENCY_SYMBOLS = [
        'EUR' => '€', 'USD' => '$', 'GBP' => '£', 'JPY' => '¥', 'CNY' => '¥', 'CAD' => '$', 'AUD' => '$',
        'NZD' => '$', 'INR' => '₹', 'KRW' => '₩', 'BRL' => 'R$', 'ILS' => '₪', 'TRY' => '₺', 'UAH' => '₴',
        'RUB' => '₽', 'PLN' => 'zł', 'VND' => '₫', 'NGN' => '₦', 'PHP' => '₱', 'THB' => '฿',
    ];

    private const AMOUNT_SEPARATORS = [
        'fr' => [',', ' '],
        'en' => ['.', ','],
        'es' => [',', '.'],
        'it' => [',', '.'],
        'de' => [',', '.'],
        'pt' => [',', ' '],
    ];

    /** Format of the dates by language (date()); English: see date() */
    private const DATE_FORMATS = ['fr' => 'd/m/Y', 'es' => 'd/m/Y', 'it' => 'd/m/Y', 'de' => 'd.m.Y', 'pt' => 'd/m/Y'];

    /**
     * Language of the messages of a user: one of LANGUAGES, anything else (empty, unknown) fr.
     *
     * @param string|null $language The language of the profile
     * @return string
     */
    public static function language(?string $language): string
    {
        $language = strtolower(trim((string)$language));
        return in_array($language, self::LANGUAGES, true) ? $language : self::LANGUAGES[0];
    }

    /**
     * Texts of the server in a language ({name}: a parameter). A key ending in _one /
     * _other is a plural form (see plural()). Every language has the keys and the parameters
     * of French (checked by the unit tests).
     *
     * @param string|null $language The language (see language())
     * @return array<string, string> Text by key
     * @throws Exception If the file of the language cannot be read
     */
    public static function texts(?string $language): array
    {
        $language = self::language($language);
        if (!isset(self::$texts[$language])) {
            $file = json_decode(File::read(dirname(__DIR__, 2) . "/portal/i18n/$language.json"), true, 512, JSON_THROW_ON_ERROR);
            self::$texts[$language] = $file[self::SECTION];
        }
        return self::$texts[$language];
    }

    /**
     * A text in a language, its parameters replaced.
     *
     * @param string|null          $language The language (see language())
     * @param string               $key      The key
     * @param array<string, mixed> $params   The values of the {parameters}
     * @return string
     * @throws Exception If the key is unknown or the file of the language cannot be read
     */
    public static function t(?string $language, string $key, array $params = []): string
    {
        $text = self::texts($language)[$key] ?? null;
        if ($text === null) {
            throw new Exception("Unknown message: $key");
        }
        $replace = [];
        foreach ($params as $name => $value) {
            $replace['{' . $name . '}'] = (string)$value;
        }
        return strtr($text, $replace);
    }

    /**
     * A text with a count: <key>_one or <key>_other (French: 0 and 1 are singular;
     * the other languages: only 1), {count} given.
     *
     * @param string|null          $language The language
     * @param string               $key      The key, without _one / _other
     * @param int                  $count    The count
     * @param array<string, mixed> $params   The other parameters
     * @return string
     */
    public static function plural(?string $language, string $key, int $count, array $params = []): string
    {
        $one = self::language($language) === 'fr' ? abs($count) < 2 : abs($count) === 1;
        return self::t($language, $key . ($one ? '_one' : '_other'), ['count' => $count] + $params);
    }

    /**
     * An amount in the currency of the instance: fr/pt "-1 234,56 €", en "-1,234.56 €",
     * es/it/de "-1.234,56 €".
     *
     * @param string|null $language The language
     * @param float       $amount   The amount
     * @return string
     */
    public static function amount(?string $language, float $amount): string
    {
        [$decimal, $thousands] = self::AMOUNT_SEPARATORS[self::language($language)];
        return number_format($amount, 2, $decimal, $thousands) . ' ' . self::currencySymbol();
    }

    /**
     * Currency of the amounts of the instance: the setting currency (ISO 4217 code: EUR,
     * USD, CHF...), its default (EUR) when it is not set or not a currency code.
     *
     * @return string
     */
    public static function currency(): string
    {
        $currency = strtoupper(trim((string)(Config::has('currency') ? Config::get('currency') : '')));
        return preg_match(self::CURRENCY, $currency) ? $currency : Config::DEFAULTS['currency'];
    }

    /**
     * Symbol of the currency of the instance (€, $, £...), its code when it has no common
     * symbol (CHF, SEK...).
     *
     * @return string
     */
    public static function currencySymbol(): string
    {
        $currency = self::currency();
        return self::CURRENCY_SYMBOLS[$currency] ?? $currency;
    }

    /**
     * A date: fr/es/it/pt "15/10/2026", de "15.10.2026", en "Oct 15, 2026"; '' if it
     * cannot be read.
     *
     * @param string|null $language The language
     * @param string      $date     The date (Y-m-d, or any format strtotime() reads)
     * @return string
     */
    public static function date(?string $language, string $date): string
    {
        $time = strtotime($date);
        if ($time === false) {
            return '';
        }
        $format = self::DATE_FORMATS[self::language($language)] ?? null;
        if ($format !== null) {
            return date($format, $time);
        }
        return self::MONTHS_EN[(int)date('n', $time) - 1] . date(' j, Y', $time);
    }

    /**
     * Text of a transaction in a notification: label and amount, and its date when known.
     *
     * @param string|null $language The language
     * @param string      $label    The label
     * @param float       $amount   The amount
     * @param string|null $date     The date (null: not shown)
     * @return string
     */
    public static function transaction(?string $language, string $label, float $amount, ?string $date = null): string
    {
        $params = ['label' => trim($label), 'amount' => self::amount($language, $amount)];
        $date = $date === null ? '' : self::date($language, $date);
        if ($date === '') {
            return self::t($language, 'transaction_body', $params);
        }
        return self::t($language, 'transaction_body_dated', $params + ['date' => $date]);
    }
}
