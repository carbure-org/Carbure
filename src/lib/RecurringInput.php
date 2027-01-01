<?php

/**
 * RecurringInput.php
 *
 * Check and normalization of what a saved recurring series receives
 * (Carbure\Resources\Recurring).
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use DateTime;
use Error;

final class RecurringInput {

    /** Values of the options of a series */
    private const OPTIONS = [
        'match' => ['label', 'contains'],
        'direction' => ['debit', 'credit'],
        'status' => ['confirmed', 'ignored'],
    ];

    /** Longest name of a series, longest pattern (a label) */
    private const MAX_LABEL = 100;
    private const MAX_PATTERN = 300;

    /**
     * Check the values of a series.
     *
     * @param string                $label     Name shown
     * @param string                $pattern   Label or text of its transactions
     * @param string                $direction debit or credit
     * @param string                $start     First due date
     * @param string|null           $match     label (default) or contains
     * @param string|null           $frequency One of RecurringSchedule::FREQUENCIES (monthly by default)
     * @param string|null           $end       Last day (empty: still running)
     * @param int|float|string|null $amount    Amount expected (empty: variable)
     * @param int|string|null       $category  Category (empty or 0: none)
     * @param string|null           $status    confirmed (default) or ignored
     * @return list<string|int|null> label, pattern, match, direction, category, frequency, start,
     *                               end, amount, status
     * @throws Error If one is invalid (400)
     */
    public static function validate(string $label, string $pattern, string $direction, string $start, ?string $match, ?string $frequency,
        ?string $end, int|float|string|null $amount, int|string|null $category, ?string $status): array
    {
        $options = ['match' => $match ?? 'label', 'direction' => $direction, 'status' => $status ?? 'confirmed'];
        $frequency ??= 'monthly';
        foreach ($options as $name => $value) {
            if (!in_array($value, self::OPTIONS[$name], true)) {
                throw self::invalidOption($name);
            }
        }
        if (!isset(RecurringSchedule::FREQUENCIES[$frequency])) {
            throw self::invalidOption('frequency');
        }
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > self::MAX_LABEL) {
            throw new ApiError("The name of a recurring series has 1 to 100 characters", 400, 'recurring_label_invalid');
        }
        return [$label, self::pattern($pattern, $options['match']), $options['match'], $direction, self::category($category), $frequency,
            ...self::period($start, $end), self::amount($amount), $options['status']];
    }

    /**
     * Key of a label in a direction, whatever its case and the slashes of the saved labels.
     *
     * @param string $label     The label
     * @param string $direction debit or credit
     * @return string The key, "" for a label made of numbers only
     */
    public static function key(string $label, string $direction): string
    {
        return SpendingAnalysis::seriesKey(strtoupper(stripslashes($label)), $direction === 'debit' ? -1 : 1);
    }

    /**
     * Error of an option that is not one of its values.
     *
     * @param string $name The option
     * @return ApiError The error (400)
     */
    private static function invalidOption(string $name): ApiError
    {
        return new ApiError("Invalid $name of a recurring series", 400, 'recurring_option_invalid', ['name' => $name]);
    }

    /**
     * The label or the text that finds the transactions.
     *
     * @param string $pattern The text sent
     * @param string $match   label (it needs letters: its numbers are ignored) or contains
     * @return string The text, trimmed
     * @throws Error If it is empty, too long or without letters (400)
     */
    private static function pattern(string $pattern, string $match): string
    {
        $pattern = trim($pattern);
        if ($pattern === '' || mb_strlen($pattern) > self::MAX_PATTERN || ($match === 'label' && self::key($pattern, 'debit') === '')) {
            throw new ApiError("The text that finds the transactions has 1 to 300 characters, and letters", 400, 'recurring_pattern_invalid');
        }
        return $pattern;
    }

    /**
     * The category.
     *
     * @param int|string|null $category The category sent
     * @return int|null The category, null if none
     * @throws Error If it does not exist (400)
     */
    private static function category(int|string|null $category): ?int
    {
        if ((int)$category === 0) {
            return null;
        }
        if (Db::queryOne("SELECT id FROM bank_transaction_category WHERE id = ?", "i", (int)$category) === null) {
            throw new ApiError("Category not found", 400, 'recurring_category_invalid');
        }
        return (int)$category;
    }

    /**
     * The first due date and the end.
     *
     * @param string      $start The first due date sent
     * @param string|null $end   The end sent (empty: still running)
     * @return array{0: string, 1: string|null} The dates
     * @throws Error If one is invalid, or the end before the start (400)
     */
    private static function period(string $start, ?string $end): array
    {
        $start = self::date($start);
        $end = trim((string)$end) === '' ? null : self::date((string)$end);
        if ($end !== null && $end < $start) {
            throw new ApiError("The end of a recurring series cannot be before its first due date", 400, 'recurring_period_invalid');
        }
        return [$start, $end];
    }

    /**
     * The amount expected, without its sign.
     *
     * @param int|float|string|null $amount The amount sent
     * @return string|null The amount ("10.50"), null if variable
     * @throws Error If it is not a number, zero or too large (400)
     */
    private static function amount(int|float|string|null $amount): ?string
    {
        $value = str_replace(',', '.', trim((string)$amount));
        if ($value === '') {
            return null;
        }
        $cents = is_numeric($value) ? round(abs((float)$value) * 100) : 0;
        if ($cents < 1 || $cents >= 10000000000) {
            throw new ApiError("Invalid amount", 400, 'recurring_amount_invalid');
        }
        return sprintf('%.2f', $cents / 100);
    }

    /**
     * A date sent by a user.
     *
     * @param string $date The date (YYYY-MM-DD)
     * @return string The date
     * @throws Error If it is invalid (400)
     */
    private static function date(string $date): string
    {
        $date = trim($date);
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new ApiError("Invalid date (YYYY-MM-DD)", 400, 'recurring_date_invalid');
        }
        return $date;
    }
}
