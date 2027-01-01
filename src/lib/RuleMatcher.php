<?php

/**
 * RuleMatcher.php
 *
 * The categorization engine: the rules (Carbure\Resources\Rule) tried in their order on a
 * transaction, the first one that matches gives its category. Used everywhere a rule meets
 * a transaction (synchronization, file import, resynchronization, notifications, apply,
 * count): no SQL twin, so that a rule matches the same transactions everywhere.
 *
 * A rule: id, category, notify, match (all: every condition, any: at least one), enabled
 * (a disabled rule never matches) and its conditions {field, operator, value}:
 *   - label: contains, starts_with, ends_with, equals, not_contains. The value is stored in
 *     upper case (strtoupper: ASCII letters, accents kept) and compared with the label in
 *     upper case, accents significant, as the keyword rules always did;
 *   - amount: =, <>, <, <=, >, >= on the absolute amount, to the cent ("10.50");
 *   - direction: = debit (amount < 0) or credit (amount > 0); a zero amount is neither.
 * An unknown amount (null) matches no amount or direction condition. A rule without
 * condition never matches.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

final class RuleMatcher {

    /** Operators of a condition on the label */
    public const LABEL_OPERATORS = ['contains', 'starts_with', 'ends_with', 'equals', 'not_contains'];

    /** Operators of a condition on a number: the absolute amount, the day of the month */
    public const AMOUNT_OPERATORS = ['=', '<>', '<', '<=', '>', '>='];

    /** Values of a condition on the direction (operator =) */
    public const DIRECTIONS = ['debit', 'credit'];

    /** Operators of a condition on the account: this one, or any other one */
    public const ACCOUNT_OPERATORS = ['=', '<>'];

    /** Fields of a condition, with their operators */
    public const FIELDS = [
        'label' => self::LABEL_OPERATORS,
        'amount' => self::AMOUNT_OPERATORS,
        'direction' => ['='],
        'account' => self::ACCOUNT_OPERATORS,
        'day' => self::AMOUNT_OPERATORS,
    ];

    /**
     * The enabled rules, in their order, their amounts in cents
     *
     * @var list<array<string, mixed>>
     */
    private array $rules;

    /**
     * Build the matcher of rules.
     *
     * @param list<array<string, mixed>> $rules The rules in their order (id, category, notify, match, enabled, conditions)
     */
    public function __construct(array $rules)
    {
        $enabled = array_filter($rules, fn(array $rule): bool => (int)($rule['enabled'] ?? 1) === 1);
        $this->rules = array_values(array_map(self::compile(...), $enabled));
    }

    /**
     * The enabled rules, in their order.
     *
     * @return list<array<string, mixed>> The rules
     */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * The first rule that matches a transaction.
     *
     * @param string                $label  The label of the transaction
     * @param int|float|string|null $amount The amount of the transaction (null: unknown)
     * @param string|null           $account The account of the transaction (bankId, see accountOf(); null: unknown)
     * @param string|null           $date    The real date of the transaction (YYYY-MM-DD; null: unknown)
     * @return array<string, mixed>|null The rule, or null if none matches
     */
    public function first(string $label, int|float|string|null $amount, ?string $account = null, ?string $date = null): ?array
    {
        $facts = self::facts($label, $amount, $account, $date);
        foreach ($this->rules as $rule) {
            if (self::test($rule, $facts)) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * The first rule that matches a transaction, from its row.
     *
     * @param array<string, mixed> $row The transaction: label, amount, bank_name, account_number, rdate (or date)
     * @return array<string, mixed>|null The rule, or null if none matches
     */
    public function firstOf(array $row): ?array
    {
        $date = $row['rdate'] ?? $row['date'] ?? null;
        return $this->first((string)$row['label'], $row['amount'] ?? null, self::accountOf($row), $date === null ? null : (string)$date);
    }

    /**
     * The account of a transaction, as the value of a condition (bankId).
     *
     * @param array<string, mixed> $row The transaction (bank_name, account_number)
     * @return string|null "number@bank", or null if the transaction has no account
     */
    public static function accountOf(array $row): ?string
    {
        $bank = (string)($row['bank_name'] ?? '');
        $number = (string)($row['account_number'] ?? '');
        return $bank === '' || $number === '' ? null : "$number@$bank";
    }

    /**
     * The category given to a transaction by the first rule that matches it.
     *
     * @param array<string, mixed> $row The transaction (see firstOf())
     * @return int|null The category, or null if no rule matches
     */
    public function category(array $row): ?int
    {
        $rule = $this->firstOf($row);
        return $rule === null ? null : (int)$rule['category'];
    }

    /**
     * Check if one rule matches a transaction (whatever its place among the rules; a
     * disabled rule is tested too).
     *
     * @param array<string, mixed>  $rule   The rule (match, conditions)
     * @param string                $label  The label of the transaction
     * @param int|float|string|null $amount The amount of the transaction (null: unknown)
     * @param string|null           $account The account of the transaction (see accountOf(); null: unknown)
     * @param string|null           $date    The real date of the transaction (YYYY-MM-DD; null: unknown)
     * @return bool True if it matches
     */
    public static function matches(array $rule, string $label, int|float|string|null $amount, ?string $account = null, ?string $date = null): bool
    {
        return self::test(self::compile($rule), self::facts($label, $amount, $account, $date));
    }

    /**
     * What the conditions test on a transaction.
     *
     * @param string                $label   The label
     * @param int|float|string|null $amount  The amount (null: unknown)
     * @param string|null           $account The account (null: unknown)
     * @param string|null           $date    The real date (YYYY-MM-DD; null: unknown)
     * @return array{label: string, cents: int|null, account: string|null, day: int|null} The label in
     *         upper case, the signed amount in cents, the account and the day of the month (null: unknown)
     */
    private static function facts(string $label, int|float|string|null $amount, ?string $account, ?string $date): array
    {
        $day = (int)substr((string)$date, 8, 2);
        return ['label' => strtoupper($label), 'cents' => self::cents($amount), 'account' => $account, 'day' => $day > 0 ? $day : null];
    }

    /**
     * Signed amount in cents.
     *
     * @param int|float|string|null $amount The amount ("-10.50", -10.5...)
     * @return int|null The cents, or null if not a number
     */
    public static function cents(int|float|string|null $amount): ?int
    {
        return is_numeric($amount) ? (int)round((float)$amount * 100) : null;
    }

    /**
     * A rule ready to be tested: the amount of each condition in cents (absolute value).
     *
     * @param array<string, mixed> $rule The rule
     * @return array<string, mixed> The rule, its conditions with cents
     */
    private static function compile(array $rule): array
    {
        $conditions = [];
        foreach ($rule['conditions'] ?? [] as $condition) {
            $condition['cents'] = $condition['field'] === 'amount' ? abs((int)self::cents((string)$condition['value'])) : 0;
            $conditions[] = $condition;
        }
        $rule['conditions'] = $conditions;
        return $rule;
    }

    /**
     * Check a compiled rule on a transaction.
     *
     * @param array<string, mixed> $rule The compiled rule
     * @param array{label: string, cents: int|null, account: string|null, day: int|null} $facts The transaction (see facts())
     * @return bool True if it matches
     */
    private static function test(array $rule, array $facts): bool
    {
        if ($rule['conditions'] === []) {
            return false;
        }
        $any = ($rule['match'] ?? 'all') === 'any';
        foreach ($rule['conditions'] as $condition) {
            if (self::condition($condition, $facts) === $any) {
                return $any;
            }
        }
        return !$any;
    }

    /**
     * Check one condition on a transaction.
     *
     * @param array<string, mixed> $condition The condition (field, operator, value, cents)
     * @param array{label: string, cents: int|null, account: string|null, day: int|null} $facts The transaction (see facts())
     * @return bool True if it holds (an unknown fact: never)
     */
    private static function condition(array $condition, array $facts): bool
    {
        $cents = $facts['cents'];
        $operator = (string)$condition['operator'];
        return match ($condition['field']) {
            'label' => self::label($operator, $facts['label'], (string)$condition['value']),
            'amount' => $cents !== null && self::compare($operator, abs($cents), (int)$condition['cents']),
            'direction' => self::direction($cents) === $condition['value'],
            'account' => self::account($operator, $facts['account'], (string)$condition['value']),
            'day' => $facts['day'] !== null && self::compare($operator, $facts['day'], (int)$condition['value']),
            default => false,
        };
    }

    /**
     * Direction of an amount.
     *
     * @param int|null $cents The signed amount in cents (null: unknown)
     * @return string|null debit or credit, null for none
     */
    private static function direction(?int $cents): ?string
    {
        return match (true) {
            $cents === null, $cents === 0 => null,
            default => $cents < 0 ? 'debit' : 'credit',
        };
    }

    /**
     * Check a condition on the account.
     *
     * @param string      $operator = or <>
     * @param string|null $account  The account of the transaction (null: unknown)
     * @param string      $value    The account of the condition
     * @return bool True if it holds
     */
    private static function account(string $operator, ?string $account, string $value): bool
    {
        return $account !== null && ($account === $value) === ($operator === '=');
    }

    /**
     * Check a condition on the label.
     *
     * @param string $operator contains, starts_with, ends_with, equals or not_contains
     * @param string $label    The label in upper case
     * @param string $value    The text of the condition (upper case)
     * @return bool True if it holds
     */
    private static function label(string $operator, string $label, string $value): bool
    {
        return match ($operator) {
            'contains' => str_contains($label, $value),
            'starts_with' => str_starts_with(ltrim($label), $value),
            'ends_with' => str_ends_with(rtrim($label), $value),
            'equals' => trim($label) === $value,
            'not_contains' => !str_contains($label, $value),
            default => false,
        };
    }

    /**
     * Compare a number of a transaction (its absolute amount in cents, its day) with the one of a condition.
     *
     * @param string $operator =, <>, <, <=, > or >=
     * @param int    $number   The number of the transaction
     * @param int    $value    The number of the condition
     * @return bool True if it holds
     */
    private static function compare(string $operator, int $number, int $value): bool
    {
        return match ($operator) {
            '=' => $number === $value,
            '<>' => $number !== $value,
            '<' => $number < $value,
            '<=' => $number <= $value,
            '>' => $number > $value,
            '>=' => $number >= $value,
            default => false,
        };
    }
}
