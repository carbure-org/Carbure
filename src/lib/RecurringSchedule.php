<?php

/**
 * RecurringSchedule.php
 *
 * Due dates of a saved recurring series (Carbure\Resources\Recurring): its first due date
 * (start_date) and its frequency give every other one, until its end_date. The day of the
 * first one is kept, or the last day of a shorter month. No database access here.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

final class RecurringSchedule {

    /** Months between two due dates (0: only one) */
    public const FREQUENCIES = ['monthly' => 1, 'quarterly' => 3, 'half_yearly' => 6, 'yearly' => 12, 'once' => 0];

    /** Days around a due date in which a transaction of another month is its payment */
    public const TOLERANCE = 10;

    /** Days after a due date without payment before it is late (weekend, bank holiday) */
    public const GRACE = 5;

    /**
     * Due date of a series in a month.
     *
     * @param array<string, mixed> $series The series (start_date, end_date, frequency)
     * @param string               $month  The month (Y-m)
     * @return string|null The date (Y-m-d), null if nothing is due in the month
     */
    public static function due(array $series, string $month): ?string
    {
        $start = (string)$series['start_date'];
        $step = self::FREQUENCIES[$series['frequency']];
        $gap = self::index($month) - self::index($start);
        if ($gap < 0 || ($step === 0 ? $gap !== 0 : $gap % $step !== 0)) {
            return null;
        }
        $last = (int)date('t', Month::timestamp("$month-01"));
        $date = sprintf('%s-%02d', $month, min((int)substr($start, 8, 2), $last));
        return $series['end_date'] !== null && $date > $series['end_date'] ? null : $date;
    }

    /**
     * Whether a due date is paid: by a transaction of its month, or of another one within
     * TOLERANCE days (due on the 1st, paid on the last day of the month before).
     *
     * @param string       $due   The due date (Y-m-d)
     * @param list<string> $dates Dates of the transactions of the series (Y-m-d)
     * @return bool
     */
    public static function paid(string $due, array $dates): bool
    {
        foreach ($dates as $date) {
            if (substr($date, 0, 7) === substr($due, 0, 7) || abs(self::days($due, $date)) <= self::TOLERANCE) {
                return true;
            }
        }
        return false;
    }

    /**
     * The due date not paid yet that comes next (today included), and the last one missed.
     *
     * @param array<string, mixed> $series The series (start_date, end_date, frequency)
     * @param list<string>         $dates  Dates of its transactions (Y-m-d)
     * @param string               $today  Today (Y-m-d)
     * @return array{next: string|null, late: string|null} late: the last due date past for
     *               more than GRACE days and not paid (null: up to date)
     */
    public static function status(array $series, array $dates, string $today): array
    {
        $late = null;
        // The last due date, at most one period ago (12 months)
        for ($i = 0; $i <= 12; $i++) {
            $due = self::due($series, self::shift($today, -$i));
            if ($due !== null && self::days($due, $today) > self::GRACE) {
                $late = self::paid($due, $dates) ? null : $due;
                break;
            }
        }
        // The next one, the first due date of a series that starts later included
        $from = max($today, (string)$series['start_date']);
        for ($i = 0; $i <= 13; $i++) {
            $due = self::due($series, self::shift($from, $i));
            if ($due !== null && $due >= $today && !self::paid($due, $dates)) {
                return ['next' => $due, 'late' => $late];
            }
        }
        return ['next' => null, 'late' => $late];
    }

    /**
     * Another month.
     *
     * @param string $date   A date of the month (Y-m-d)
     * @param int    $months The months added (negative: before)
     * @return string The month (Y-m)
     */
    private static function shift(string $date, int $months): string
    {
        $index = self::index($date) + $months;
        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    /**
     * Number of a month, one more each month.
     *
     * @param string $date A date or a month (Y-m...)
     * @return int
     */
    private static function index(string $date): int
    {
        return 12 * (int)substr($date, 0, 4) + (int)substr($date, 5, 2) - 1;
    }

    /**
     * Days from a date to another one.
     *
     * @param string $from The first date (Y-m-d)
     * @param string $to   The second date (Y-m-d)
     * @return int Negative when the second one is before
     */
    private static function days(string $from, string $to): int
    {
        return (int)round((Month::timestamp($to) - Month::timestamp($from)) / 86400);
    }
}
