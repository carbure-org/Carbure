<?php

use Carbure\Lib\RecurringSchedule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Due dates of the saved recurring series (RecurringSchedule).
 */
class RecurringScheduleTest extends TestCase
{
    private function series($start, $frequency, $end = null)
    {
        return ['start_date' => $start, 'frequency' => $frequency, 'end_date' => $end];
    }

    public static function dueDates()
    {
        return [
            'monthly' => ['2026-01-15', 'monthly', null, '2026-03', '2026-03-15'],
            'last day of a shorter month' => ['2026-01-31', 'monthly', null, '2026-02', '2026-02-28'],
            'before the start' => ['2026-01-15', 'monthly', null, '2025-12', null],
            'quarterly, due' => ['2025-11-05', 'quarterly', null, '2026-02', '2026-02-05'],
            'quarterly, not due' => ['2025-11-05', 'quarterly', null, '2026-01', null],
            'half-yearly' => ['2025-11-05', 'half_yearly', null, '2026-05', '2026-05-05'],
            'yearly, due' => ['2024-02-29', 'yearly', null, '2026-02', '2026-02-28'],
            'yearly, not due' => ['2024-02-29', 'yearly', null, '2026-03', null],
            'once' => ['2026-06-10', 'once', null, '2026-06', '2026-06-10'],
            'once, later' => ['2026-06-10', 'once', null, '2026-07', null],
            'last one' => ['2026-01-15', 'monthly', '2026-03-15', '2026-03', '2026-03-15'],
            'ended' => ['2026-01-15', 'monthly', '2026-03-14', '2026-03', null],
        ];
    }

    #[DataProvider('dueDates')]
    public function testDue($start, $frequency, $end, $month, $expected)
    {
        $this->assertSame($expected, RecurringSchedule::due($this->series($start, $frequency, $end), $month));
    }

    public function testPaidInItsMonthOrCloseToTheDueDate()
    {
        $this->assertTrue(RecurringSchedule::paid('2026-03-05', ['2026-03-28']));
        $this->assertTrue(RecurringSchedule::paid('2026-03-01', ['2026-02-27']));
        $this->assertFalse(RecurringSchedule::paid('2026-03-15', ['2026-02-15', '2026-04-15']));
        $this->assertFalse(RecurringSchedule::paid('2026-03-15', []));
    }

    public function testStatus()
    {
        $monthly = $this->series('2026-01-15', 'monthly');
        // Paid this month: the next month
        $this->assertSame(['next' => '2026-04-15', 'late' => null], RecurringSchedule::status($monthly, ['2026-02-15', '2026-03-14'], '2026-03-20'));
        // Due today, or a few days ago: not late yet
        $this->assertSame(['next' => '2026-03-15', 'late' => null], RecurringSchedule::status($monthly, ['2026-02-15'], '2026-03-15'));
        $this->assertSame(['next' => '2026-04-15', 'late' => null], RecurringSchedule::status($monthly, ['2026-02-15'], '2026-03-20'));
        $this->assertSame(['next' => '2026-04-15', 'late' => '2026-03-15'], RecurringSchedule::status($monthly, ['2026-02-15'], '2026-03-21'));
        // A yearly one, and a payment planned far ahead
        $this->assertSame(['next' => '2027-02-10', 'late' => null],
            RecurringSchedule::status($this->series('2025-02-10', 'yearly'), ['2026-02-11'], '2026-03-21'));
        $this->assertSame(['next' => '2029-06-10', 'late' => null],
            RecurringSchedule::status($this->series('2029-06-10', 'once'), [], '2026-03-21'));
        // Ended
        $this->assertSame(['next' => null, 'late' => null],
            RecurringSchedule::status($this->series('2026-01-15', 'monthly', '2026-02-28'), ['2026-01-15', '2026-02-15'], '2026-03-21'));
    }
}
