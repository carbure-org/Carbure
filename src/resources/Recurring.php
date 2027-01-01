<?php

/**
 * Recurring.php
 *
 * Recurring series saved by the household (#408), on top of the detection of
 * Transaction::findRecurring(): a series confirmed or added by hand follows its own
 * frequency, due date and amount instead of the heuristics, an ignored one is no more
 * found. Shared by the household, as the tags. Table recurring_series (migration
 * 2027-01-01_recurring_series): without it, only the detection.
 *
 * A saved series keeps the label of one of its transactions (match "label": the same label
 * without its numbers, SpendingAnalysis::seriesKey()), or a text (match "contains"). A
 * transaction belongs to the first series that matches it, in the order of their ids.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Resources;

use Carbure\Lib\ApiError;
use Carbure\Lib\ApiRoute;
use Carbure\Lib\Db;
use Carbure\Lib\Month;
use Carbure\Lib\RecurringInput;
use Carbure\Lib\RecurringSchedule;
use Carbure\Lib\Schema;
use Error;

final class Recurring {

    /** Months of transactions read for the saved series: the last one of a yearly series */
    private const HISTORY = 13;

    /** Months looked at by the detection of the suggestions, as GET /transaction/recurring */
    private const DETECTION = 6;

    /** Columns of a series written by the API, in the order of RecurringInput::validate() */
    private const COLUMNS = ['label', 'pattern', 'match_mode', 'direction', 'category', 'frequency', 'start_date', 'end_date', 'amount', 'status'];

    /**
     * Whether the migration 2027-01-01_recurring_series is applied.
     *
     * @return bool
     */
    public static function ready(): bool
    {
        return Schema::hasTable('recurring_series');
    }

    /**
     * The saved recurring series and the ones suggested by the detection.
     *
     * @return array{ready: bool, series: list<array<string, mixed>>, suggestions: list<array<string, mixed>>}
     *               ready: false until the migration is applied (nothing can be saved).
     *               series: id, label, pattern, match (label, contains), direction (debit,
     *               credit), category, frequency, start_date, end_date, amount (without its
     *               sign, null: variable), status (confirmed, ignored), last ({date, amount},
     *               null: none seen), next (next due date, null: none), late (due date missed,
     *               null: none). suggestions: as GET /transaction/recurring
     */
    #[ApiRoute('/recurring', method: 'GET')]
    public static function get(): array
    {
        $today = date('Y-m-d');
        [$first, $to] = Month::range();
        $rows = self::rows($first, $to, self::HISTORY);
        $all = self::all();
        [$matched, $others] = self::split($all, $rows);

        $series = [];
        foreach ($all as $saved) {
            $group = $matched[$saved['id']] ?? [];
            $last = end($group);
            $status = $saved['status'] === 'ignored' ? ['next' => null, 'late' => null]
                : RecurringSchedule::status($saved, array_column($group, 'date'), $today);
            $series[] = $saved + ['last' => $last ? ['date' => $last['date'], 'amount' => round((float)$last['amount'], 2)] : null] + $status;
        }
        return ['ready' => self::ready(), 'series' => $series,
            'suggestions' => Transaction::findRecurring(self::since($others, $first, self::DETECTION), $first)];
    }

    /**
     * Save a recurring series: a suggestion confirmed or ignored, or one added by hand.
     *
     * @param string                $label      Name shown (100 characters at most)
     * @param string                $pattern    Label of one of its transactions, or text contained by their labels
     * @param string                $direction  debit or credit
     * @param string                $start_date First due date (YYYY-MM-DD)
     * @param string|null           $match      label (the same label without its numbers, default) or contains
     * @param string|null           $frequency  monthly (default), quarterly, half_yearly, yearly or once
     * @param string|null           $end_date   Nothing expected after it (YYYY-MM-DD, optional)
     * @param int|float|string|null $amount     Amount expected, its sign ignored (empty: variable)
     * @param int|string|null       $category   Category shown until a transaction is received (optional)
     * @param string|null           $status     confirmed (default) or ignored
     * @return array<string, mixed> The series (see get(), without last, next and late)
     * @throws Error If a value is invalid (400) or the migration is pending (409)
     */
    #[ApiRoute('/recurring', method: 'POST', changes: ['transactions'])]
    public static function create(string $label, string $pattern, string $direction, string $start_date, ?string $match = 'label',
        ?string $frequency = 'monthly', ?string $end_date = null, int|float|string|null $amount = null,
        int|string|null $category = null, ?string $status = 'confirmed'): array
    {
        self::requireReady();
        $values = RecurringInput::validate($label, $pattern, $direction, $start_date, $match, $frequency, $end_date, $amount, $category, $status);
        $stmt = Db::execute("INSERT INTO recurring_series (" . implode(', ', self::COLUMNS) . ") VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            "ssssisssss", ...$values);
        return self::find((int)$stmt->insert_id);
    }

    /**
     * Change a saved recurring series.
     *
     * @param int                   $id         The id of the series
     * @param string                $label      Name shown (100 characters at most)
     * @param string                $pattern    Label of one of its transactions, or text contained by their labels
     * @param string                $direction  debit or credit
     * @param string                $start_date First due date (YYYY-MM-DD)
     * @param string|null           $match      label or contains
     * @param string|null           $frequency  monthly, quarterly, half_yearly, yearly or once
     * @param string|null           $end_date   Nothing expected after it (YYYY-MM-DD, empty: still running)
     * @param int|float|string|null $amount     Amount expected, its sign ignored (empty: variable)
     * @param int|string|null       $category   Category shown until a transaction is received (optional)
     * @param string|null           $status     confirmed or ignored
     * @return array<string, mixed> The series
     * @throws Error If it does not exist (404), a value is invalid (400) or the migration is pending (409)
     */
    #[ApiRoute('/recurring', method: 'PUT', changes: ['transactions'])]
    public static function update(int $id, string $label, string $pattern, string $direction, string $start_date, ?string $match = 'label',
        ?string $frequency = 'monthly', ?string $end_date = null, int|float|string|null $amount = null,
        int|string|null $category = null, ?string $status = 'confirmed'): array
    {
        self::requireReady();
        self::find($id);
        $values = RecurringInput::validate($label, $pattern, $direction, $start_date, $match, $frequency, $end_date, $amount, $category, $status);
        Db::execute("UPDATE recurring_series SET " . implode(' = ?, ', self::COLUMNS) . " = ? WHERE id = ?", "ssssisssssi", ...[...$values, $id]);
        return self::find($id);
    }

    /**
     * Delete a saved recurring series: the detection may suggest it again.
     *
     * @param int $id The id of the series
     * @return bool True once deleted
     * @throws Error If it does not exist (404) or the migration is pending (409)
     */
    #[ApiRoute('/recurring', method: 'DELETE', changes: ['transactions'])]
    public static function delete(int $id): bool
    {
        self::requireReady();
        self::find($id);
        Db::execute("DELETE FROM recurring_series WHERE id = ?", "i", $id);
        return true;
    }

    /**
     * Recurring series of a month: the saved ones that are received or due in it, and the
     * ones found by the detection in the other transactions.
     *
     * @param string $first  First day of the month (Y-m-d)
     * @param string $to     First day of the next month (Y-m-d)
     * @param int    $months Number of previous months looked at by the detection
     * @return list<array<string, mixed>> The series (see Transaction::recurring())
     */
    public static function month(string $first, string $to, int $months): array
    {
        $all = self::all();
        $rows = self::rows($first, $to, $all === [] ? $months : max($months, self::HISTORY));
        [$matched, $others] = self::split($all, $rows);

        $series = array_map(fn(array $found): array => $found + ['id' => null, 'frequency' => 'monthly', 'source' => 'detected'],
            Transaction::findRecurring(self::since($others, $first, $months), $first));
        foreach ($all as $saved) {
            $found = $saved['status'] === 'ignored' ? null : self::inMonth($saved, $matched[$saved['id']] ?? [], substr($first, 0, 7));
            if ($found !== null) {
                $series[] = $found;
            }
        }
        usort($series, fn($a, $b) => $a['day'] <=> $b['day'] ?: strcmp($a['label'], $b['label']));
        return $series;
    }

    /**
     * Transactions without those of the ignored series (the detection of the MCP tools).
     *
     * @param list<array<string, mixed>> $rows The transactions {label, amount}
     * @return list<array<string, mixed>> The others, in the same order
     */
    public static function withoutIgnored(array $rows): array
    {
        $ignored = array_values(array_filter(self::all(), fn(array $series): bool => $series['status'] === 'ignored'));
        return self::split($ignored, $rows)[1];
    }

    /**
     * A saved series in a month.
     *
     * @param array<string, mixed>       $saved The series
     * @param list<array<string, mixed>> $group Its transactions, oldest first
     * @param string                     $month The month (Y-m)
     * @return array<string, mixed>|null As Transaction::recurring(); null if nothing is received nor
     *                                   expected in the month
     */
    private static function inMonth(array $saved, array $group, string $month): ?array
    {
        $received = array_values(array_filter($group, fn(array $row): bool => str_starts_with($row['date'], $month)));
        $due = RecurringSchedule::due($saved, $month);
        if ($received === [] && ($due === null || RecurringSchedule::paid($due, array_column($group, 'date')))) {
            return null;
        }
        $last = end($group) ?: null;
        return [
            'label' => $saved['label'],
            'category' => (int)($received === [] ? $saved['category'] ?? $last['category'] ?? 0 : $last['category'] ?? 0),
            ...self::amounts($saved, $group, $received !== []),
            'day' => (int)substr((string)($due ?? $received[0]['date']), 8, 2),
            'months' => count(array_unique(array_map(fn(array $row): string => substr($row['date'], 0, 7), $group))),
            'last' => $last['date'] ?? null,
            'ids' => array_map(fn(array $row): int => (int)$row['id'], $received),
            'date' => $received[0]['date'] ?? null,
            'status' => $received === [] ? 'expected' : 'received',
            'id' => $saved['id'],
            'frequency' => $saved['frequency'],
            'source' => 'saved',
            'key' => self::keyOf($saved),
        ];
    }

    /**
     * Key of a saved series, as SpendingAnalysis::seriesKey() gives it to its transactions
     * (series_key of GET /transaction/search).
     *
     * @param array<string, mixed> $saved The series
     * @return string|null The key; null for a series found by a text contained in the label
     */
    private static function keyOf(array $saved): ?string
    {
        $key = $saved['match'] === 'contains' ? '' : RecurringInput::key($saved['pattern'], $saved['direction']);
        return $key === '' ? null : $key;
    }

    /**
     * Amounts of a saved series in a month: the one expected when nothing is received yet
     * (if the series has one), else those of its transactions.
     *
     * @param array<string, mixed>       $saved    The series
     * @param list<array<string, mixed>> $group    Its transactions, oldest first
     * @param bool                       $received Whether a transaction of the month is there
     * @return array{amount: float, average: float, variable: bool}
     */
    private static function amounts(array $saved, array $group, bool $received): array
    {
        if (!$received && $saved['amount'] !== null) {
            $planned = ($saved['direction'] === 'debit' ? -1 : 1) * $saved['amount'];
            return ['amount' => $planned, 'average' => $planned, 'variable' => false];
        }
        if ($group === []) {
            return ['amount' => 0.0, 'average' => 0.0, 'variable' => false];
        }
        $amounts = array_map(fn(array $row): float => (float)$row['amount'], $group);
        $average = array_sum($amounts) / count($amounts);
        return ['amount' => round((float)end($amounts), 2), 'average' => round($average, 2),
            'variable' => max($amounts) - min($amounts) > 0.1 * abs($average)];
    }

    /**
     * Transactions of each saved series, and the others.
     *
     * @param list<array<string, mixed>> $all  The saved series
     * @param list<array<string, mixed>> $rows The transactions {label, amount}
     * @return array{0: array<int, list<array<string, mixed>>>, 1: list<array<string, mixed>>} By id of series; the others
     */
    private static function split(array $all, array $rows): array
    {
        $keys = [];
        foreach ($all as $series) {
            $keys[$series['id']] = $series['match'] === 'contains' ? strtoupper($series['pattern'])
                : RecurringInput::key($series['pattern'], $series['direction']);
        }
        $matched = [];
        $others = [];
        foreach ($rows as $row) {
            $direction = (float)$row['amount'] < 0 ? 'debit' : 'credit';
            $label = strtoupper(stripslashes((string)$row['label']));
            $key = RecurringInput::key((string)$row['label'], $direction);
            foreach ($all as $series) {
                if ($series['direction'] === $direction
                    && ($series['match'] === 'contains' ? str_contains($label, $keys[$series['id']]) : $key !== '' && $key === $keys[$series['id']])) {
                    $matched[$series['id']][] = $row;
                    continue 2;
                }
            }
            $others[] = $row;
        }
        return [$matched, $others];
    }

    /**
     * Transactions of a month and of the ones before it, oldest first. A split transaction
     * counts once, with the amount of the bank.
     *
     * @param string $first  First day of the month (Y-m-d)
     * @param string $to     First day of the next month (Y-m-d)
     * @param int    $months Number of months before it
     * @return list<array<string, mixed>> [{id, date, type, label, category, amount}]
     */
    private static function rows(string $first, string $to, int $months): array
    {
        $sql = "SELECT t.id, t.date, t.type, t.label, t.category, " . Transaction::BANK_AMOUNT . " AS amount
                FROM bank_transaction t WHERE t.split_of IS NULL AND t.date >= ? AND t.date < ? ORDER BY t.date, t.id";
        return Db::select($sql, "ss", self::monthsBefore($first, $months), $to)->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * The transactions of a month and of some months before it.
     *
     * @param list<array<string, mixed>> $rows   The transactions {date}
     * @param string                     $first  First day of the month (Y-m-d)
     * @param int                        $months Number of months before it
     * @return list<array<string, mixed>> Those transactions
     */
    private static function since(array $rows, string $first, int $months): array
    {
        $from = self::monthsBefore($first, $months);
        return array_values(array_filter($rows, fn(array $row): bool => $row['date'] >= $from));
    }

    /**
     * First day of a month before another one.
     *
     * @param string $first  First day of the month (Y-m-d)
     * @param int    $months Number of months before it
     * @return string The date (Y-m-d)
     */
    private static function monthsBefore(string $first, int $months): string
    {
        return date('Y-m-d', Month::timestamp("$first -$months months"));
    }

    /**
     * The saved series, none before the migration.
     *
     * @return list<array<string, mixed>> In the order of their ids
     */
    private static function all(): array
    {
        return !self::ready() ? []
            : array_map(self::row(...), Db::select("SELECT * FROM recurring_series ORDER BY id")->fetch_all(MYSQLI_ASSOC));
    }

    /**
     * A saved series, by its id.
     *
     * @param int $id The id of the series
     * @return array<string, mixed> The series
     * @throws Error If it does not exist (404)
     */
    private static function find(int $id): array
    {
        $row = Db::queryOne("SELECT * FROM recurring_series WHERE id = ?", "i", $id);
        if ($row === null) {
            throw new ApiError("Recurring series not found", 404, 'recurring_not_found');
        }
        return self::row($row);
    }

    /**
     * A series as returned by the API.
     *
     * @param array<string, mixed> $row The row of the series
     * @return array<string, mixed> The series
     */
    private static function row(array $row): array
    {
        return ['id' => (int)$row['id'], 'label' => $row['label'], 'pattern' => $row['pattern'], 'match' => $row['match_mode'],
            'direction' => $row['direction'], 'category' => $row['category'] === null ? null : (int)$row['category'],
            'frequency' => $row['frequency'], 'start_date' => $row['start_date'], 'end_date' => $row['end_date'],
            'amount' => $row['amount'] === null ? null : (float)$row['amount'], 'status' => $row['status']];
    }

    /**
     * Refuse a write before the migration.
     *
     * @return void
     * @throws Error If it is pending (409)
     */
    private static function requireReady(): void
    {
        if (!self::ready()) {
            throw new ApiError("Apply the pending database migrations first", 409, 'migration_pending');
        }
    }
}
