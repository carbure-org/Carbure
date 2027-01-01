<?php

/**
 * RuleConditions.php
 *
 * Check and normalization of what a categorization rule receives (see RuleMatcher): its
 * conditions, its mode (all, any) and the amounts. No database access here.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Error;

final class RuleConditions {

    /** Most conditions in a rule */
    public const MAX_CONDITIONS = 10;

    /** Longest text of a condition on the label (as a keyword rule) */
    public const MAX_LABEL = 60;

    /** Longest account of a condition (number of 100 characters, "@", bank of 50) */
    public const MAX_ACCOUNT = 151;

    /** Modes of a rule: every condition, or at least one */
    public const MATCHES = ['all', 'any'];

    /**
     * Check the conditions of a rule and return them normalized: label text trimmed in
     * upper case, absolute amount with 2 decimals, direction in lower case, account (bankId)
     * as given, day of the month without a leading zero.
     *
     * @param mixed $conditions The conditions: [{field, operator, value}, ...]
     * @return list<array{field: string, operator: string, value: string}> The conditions
     * @throws ApiError 400 If there is none, too many, or one is invalid
     */
    public static function normalize(mixed $conditions): array
    {
        if (!is_array($conditions) || $conditions === []) {
            throw new ApiError("A rule needs at least one condition", 400, 'rule_conditions_empty');
        }
        if (count($conditions) > self::MAX_CONDITIONS) {
            throw new ApiError("A rule has too many conditions", 400, 'rule_conditions_limit',
                ['max' => self::MAX_CONDITIONS]);
        }
        return array_values(array_map(self::condition(...), $conditions));
    }

    /**
     * Check one condition.
     *
     * @param mixed $condition The condition {field, operator, value}
     * @return array{field: string, operator: string, value: string} The condition normalized
     * @throws ApiError 400 If its field, its operator or its value is invalid
     */
    private static function condition(mixed $condition): array
    {
        $condition = is_array($condition) ? $condition : [];
        $field = is_string($condition['field'] ?? null) ? $condition['field'] : '';
        if (!isset(RuleMatcher::FIELDS[$field])) {
            throw new ApiError("Invalid field of a condition", 400, 'rule_condition_field_invalid', ['field' => $field]);
        }
        $operator = is_scalar($condition['operator'] ?? null) ? (string)$condition['operator'] : '';
        if (!in_array($operator, RuleMatcher::FIELDS[$field], true)) {
            throw new ApiError("Invalid operator of a condition", 400, 'rule_condition_operator_invalid',
                ['field' => $field, 'operator' => $operator]);
        }
        return ['field' => $field, 'operator' => $operator, 'value' => self::value($field, $condition['value'] ?? null)];
    }

    /**
     * Check the value of a condition.
     *
     * @param string $field The field of the condition (RuleMatcher::FIELDS)
     * @param mixed  $value Its value
     * @return string The value normalized
     * @throws ApiError 400 If it is invalid
     */
    private static function value(string $field, mixed $value): string
    {
        return match ($field) {
            'label' => self::label($value),
            'amount' => (string)self::amount(is_scalar($value) ? $value : null, false),
            'account' => self::account($value),
            'day' => self::day($value),
            default => self::direction($value),
        };
    }

    /**
     * Check the text of a condition on the label.
     *
     * @param mixed $value The text
     * @return string The text trimmed, in upper case
     * @throws ApiError 400 If empty or too long
     */
    public static function label(mixed $value): string
    {
        $text = strtoupper(trim(is_scalar($value) ? (string)$value : ''));
        if ($text === '' || strlen($text) > self::MAX_LABEL) {
            throw new ApiError("The keyword must contain 1 to 60 characters", 400, 'keyword_length');
        }
        return $text;
    }

    /**
     * Normalize an amount: its absolute value with 2 decimals.
     *
     * @param int|float|string|bool|null $amount   The amount ("10", "10.5", "-10,50"...)
     * @param bool                       $optional True if null or '' means no amount
     * @return string|null The amount ("10.50"), null when optional and not given
     * @throws ApiError 400 If not a number, 0 or too large
     */
    public static function amount(int|float|string|bool|null $amount, bool $optional = true): ?string
    {
        if ($optional && ($amount === null || trim((string)$amount) === '')) {
            return null;
        }
        $value = str_replace(',', '.', trim((string)$amount));
        $cents = is_numeric($value) ? (int)round(abs((float)$value) * 100) : 0;
        if ($cents <= 0 || $cents >= 10000000000) {
            throw new ApiError("Invalid amount", 400, 'rule_amount_invalid');
        }
        return sprintf('%.2f', $cents / 100);
    }

    /**
     * Check the value of a condition on the direction.
     *
     * @param mixed $value debit or credit
     * @return string The direction in lower case
     * @throws ApiError 400 If it is neither
     */
    private static function direction(mixed $value): string
    {
        $direction = strtolower(trim(is_scalar($value) ? (string)$value : ''));
        if (!in_array($direction, RuleMatcher::DIRECTIONS, true)) {
            throw new ApiError("The direction must be debit or credit", 400, 'rule_direction_invalid');
        }
        return $direction;
    }

    /**
     * Check the value of a condition on the account. An account no more followed is accepted:
     * its past transactions keep their rule.
     *
     * @param mixed $value The bankId of the account ("number@bank")
     * @return string The account, trimmed
     * @throws ApiError 400 If it is not a bankId
     */
    private static function account(mixed $value): string
    {
        $account = trim(is_scalar($value) ? (string)$value : '');
        if (strlen($account) > self::MAX_ACCOUNT || preg_match('/^.+@[^@]+$/u', $account) !== 1) {
            throw new ApiError("The account of a condition must be its number and its bank (number@bank)", 400, 'rule_account_invalid');
        }
        return $account;
    }

    /**
     * Check the value of a condition on the day of the month.
     *
     * @param mixed $value The day, 1 to 31
     * @return string The day
     * @throws ApiError 400 If it is not a day
     */
    private static function day(mixed $value): string
    {
        $day = filter_var(ltrim(trim(is_scalar($value) ? (string)$value : ''), '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 31]]);
        if ($day === false) {
            throw new ApiError("The day must be between 1 and 31", 400, 'rule_day_invalid');
        }
        return (string)$day;
    }

    /**
     * Check the mode of a rule.
     *
     * @param mixed $match all (every condition) or any (at least one)
     * @return string The mode
     * @throws ApiError 400 If it is neither
     */
    public static function mode(mixed $match): string
    {
        $mode = strtolower(trim(is_scalar($match) ? (string)$match : ''));
        if (!in_array($mode, self::MATCHES, true)) {
            throw new ApiError("The match of a rule must be all or any", 400, 'rule_match_invalid');
        }
        return $mode;
    }

    /**
     * The keyword and the amount of a simple rule, the one a keyword rule
     * (/category/keyword) can show: enabled, one condition "label contains" and at most
     * one "amount =" with every condition required.
     *
     * @param array<string, mixed> $rule The rule (match, enabled, conditions)
     * @return array{string, string|null}|null [keyword, amount or null], null if the rule is not simple
     */
    public static function simple(array $rule): ?array
    {
        $conditions = $rule['conditions'] ?? [];
        if ((int)($rule['enabled'] ?? 1) !== 1 || count($conditions) > 2 || (count($conditions) === 2 && ($rule['match'] ?? 'all') !== 'all')) {
            return null;
        }
        $kinds = [];
        foreach ($conditions as $condition) {
            $kinds[$condition['field'] . ' ' . $condition['operator']][] = (string)$condition['value'];
        }
        $keyword = $kinds['label contains'] ?? [];
        $amount = $kinds['amount ='] ?? [];
        if (count($keyword) !== 1 || count($amount) + 1 !== count($conditions)) {
            return null;
        }
        return [$keyword[0], $amount[0] ?? null];
    }
}
