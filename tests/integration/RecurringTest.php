<?php

use Carbure\Lib\Db;
use Carbure\Lib\Schema;
use Carbure\Resources\Category;
use Carbure\Resources\Recurring;
use Carbure\Resources\Transaction;

/**
 * Recurring series saved by the household (Recurring, #408), merged with the detection.
 */
class RecurringTest extends DatabaseTestCase
{
    private const MONTH = 10;
    private const YEAR = 2026;

    protected function setUp(): void
    {
        parent::setUp();
        Db::query("DELETE FROM bank_transaction");
        $this->loginAs(self::USER);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Schema::class, 'known'))->setValue(null, []);
        parent::tearDown();
    }

    private function transaction($date, $label, $amount, $category = 0)
    {
        return (int)Db::execute("INSERT INTO bank_transaction (uuid, date, rdate, type, label, category, amount, user) VALUES (?, ?, ?, 2, ?, ?, ?, 2)",
            "ssssis", md5("$date$label$amount"), $date, $date, $label, $category, $amount)->insert_id;
    }

    private function month($month = self::MONTH, $year = self::YEAR)
    {
        return array_column(Transaction::recurring($month, $year), null, 'label');
    }

    private function edf()
    {
        foreach (['2026-07-05', '2026-08-05', '2026-09-05'] as $date) {
            $this->transaction($date, 'PRLV SEPA EDF 123', -60, 3);
        }
    }

    public function testDetectedSeriesKeepTheirFormat()
    {
        $this->edf();
        $series = $this->month()['PRLV SEPA EDF 123'];
        $this->assertSame([5, 'expected', null, 'monthly', 'detected', -60.0],
            [$series['day'], $series['status'], $series['id'], $series['frequency'], $series['source'], $series['amount']]);
    }

    public function testAnIgnoredSeriesIsNoMoreFoundUntilDeleted()
    {
        $this->edf();
        $saved = json_decode($this->callRoute('POST', '/recurring', ['label' => 'EDF', 'pattern' => 'PRLV SEPA EDF 999', 'direction' => 'debit',
            'start_date' => '2026-09-05', 'status' => 'ignored']), true);
        $this->assertSame([], $this->month());
        $this->assertSame([], Recurring::withoutIgnored([['label' => 'PRLV SEPA EDF 7', 'amount' => '-1.00']]));
        $this->assertCount(1, Recurring::withoutIgnored([['label' => 'PRLV SEPA EDF 7', 'amount' => '1.00']]));

        $this->callRoute('DELETE', '/recurring', ['id' => $saved['id']]);
        $this->assertCount(1, $this->month());
    }

    public function testAConfirmedSeriesFollowsItsOwnSettings()
    {
        $this->edf();
        $saved = Recurring::create('Électricité', 'PRLV SEPA EDF 1', 'debit', '2026-09-20', amount: '-65,5', category: 3);
        $this->assertSame(65.5, $saved['amount']);

        $expected = $this->month()['Électricité'];
        $this->assertSame([20, 'expected', -65.5, -65.5, false, $saved['id'], 'saved', [], 3],
            [$expected['day'], $expected['status'], $expected['amount'], $expected['average'], $expected['variable'], $expected['id'],
                $expected['source'], $expected['ids'], $expected['category']]);

        // Received: its real amount
        $id = $this->transaction('2026-10-02', 'PRLV SEPA EDF 555', -70, 3);
        $received = $this->month()['Électricité'];
        $this->assertSame(['received', -70.0, [$id], '2026-10-02'], [$received['status'], $received['amount'], $received['ids'], $received['date']]);
        $this->assertCount(1, $this->month());
    }

    public function testEverySeriesGivesTheKeyOfItsTransactions()
    {
        // The series_key of GET /transaction/search (#736): detected, saved on a label; none for a text
        $this->edf();
        $this->assertSame('-PRLV SEPA EDF', $this->month()['PRLV SEPA EDF 123']['key']);
        $this->assertSame($this->month()['PRLV SEPA EDF 123']['key'], Transaction::search('EDF')[0]['series_key']);

        Recurring::create('Électricité', 'prlv sepa edf 1', 'debit', '2026-09-05');
        $this->assertSame('-PRLV SEPA EDF', $this->month()['Électricité']['key']);

        Recurring::create('Ravalement', 'SYNDIC', 'debit', '2026-10-25', 'contains', 'once', amount: 1200);
        $this->assertNull($this->month()['Ravalement']['key']);
    }

    public function testAQuarterlySeriesAddedByHandIsExpectedInItsMonthsOnly()
    {
        $this->transaction('2026-07-10', "CB L\\'EAU DU LAC", -90, 3);
        Recurring::create('Eau', "l'eau du", 'debit', '2026-07-10', 'contains', 'quarterly');

        $this->assertSame(['received'], array_column($this->month(7), 'status'));
        $this->assertSame([], $this->month(8));
        $october = $this->month(10)['Eau'];
        $this->assertSame(['expected', -90.0, 'quarterly'], [$october['status'], $october['amount'], $october['frequency']]);
    }

    public function testAPaymentPlannedOnceWithoutAnyTransaction()
    {
        Recurring::create('Ravalement', 'SYNDIC', 'debit', '2026-10-25', 'contains', 'once', amount: 1200);
        $planned = $this->month()['Ravalement'];
        $this->assertSame([25, 'expected', -1200.0, null, 0], [$planned['day'], $planned['status'], $planned['amount'], $planned['last'], $planned['category']]);
        $this->assertSame([], $this->month(11));
    }

    public function testADueDatePaidAtTheEndOfTheMonthBeforeIsNotExpected()
    {
        $this->transaction('2026-09-30', 'VIR LOYER', -800);
        Recurring::create('Loyer', 'VIR LOYER', 'debit', '2026-09-01');
        $this->assertSame([], $this->month());
    }

    public function testListWithSuggestionsAndDueDates()
    {
        $days = fn($months) => date('Y-m-', strtotime(date('Y-m-01') . " -$months months")) . '01';
        foreach ([3, 2, 1] as $months) {
            $this->transaction($days($months), 'PRLV SEPA EDF', -60);
            $this->transaction($days($months), 'PRLV SEPA FREE', -30);
        }
        $saved = Recurring::create('Internet', 'PRLV SEPA FREE', 'debit', $days(3));
        $list = json_decode($this->callRoute('GET', '/recurring'), true);

        $this->assertTrue($list['ready']);
        $this->assertSame(['PRLV SEPA EDF'], array_column($list['suggestions'], 'label'));
        $this->assertSame([$saved['id']], array_column($list['series'], 'id'));
        $this->assertEquals(['date' => $days(1), 'amount' => -30], $list['series'][0]['last']);
        $this->assertArrayHasKey('late', $list['series'][0]);

        $updated = Recurring::update($saved['id'], 'Internet', 'PRLV SEPA FREE', 'debit', $days(3), end_date: $days(1));
        $this->assertSame($days(1), $updated['end_date']);
        $this->assertNull(Recurring::get()['series'][0]['next']);
    }

    public function testInvalidValues()
    {
        foreach ([
            'recurring_label_invalid' => [' ', 'EDF', 'debit', '2026-01-01'],
            'recurring_pattern_invalid' => ['EDF', '1234', 'debit', '2026-01-01'],
            'recurring_option_invalid' => ['EDF', 'EDF', 'debit', '2026-01-01', 'label', 'weekly'],
            'recurring_date_invalid' => ['EDF', 'EDF', 'debit', '2026-02-30'],
            'recurring_period_invalid' => ['EDF', 'EDF', 'debit', '2026-02-10', 'label', 'monthly', '2026-02-09'],
            'recurring_amount_invalid' => ['EDF', 'EDF', 'debit', '2026-02-10', 'label', 'monthly', null, 'x'],
            'recurring_category_invalid' => ['EDF', 'EDF', 'debit', '2026-02-10', 'label', 'monthly', null, null, 99],
        ] as $code => $values) {
            try {
                Recurring::create(...$values);
                $this->fail($code);
            } catch (Carbure\Lib\ApiError $e) {
                $this->assertSame([400, $code], [$e->getCode(), $e->getErrorCode()]);
            }
        }
        $this->expectExceptionCode(404);
        Recurring::delete(99);
    }

    public function testACategoryDeletedLeavesTheSeries()
    {
        $id = Recurring::create('EDF', 'EDF', 'debit', '2026-01-01', category: 3)['id'];
        $this->loginAs(self::ADMIN);
        Category::delete(3);
        $this->assertNull(Db::queryOne("SELECT category FROM recurring_series WHERE id = ?", "i", $id)['category']);
    }

    public function testBeforeTheMigrationOnlyTheDetection()
    {
        $this->edf();
        (new ReflectionProperty(Schema::class, 'known'))->setValue(null, ['recurring_series' => false]);
        $this->assertCount(1, $this->month());
        $this->assertFalse(Recurring::get()['ready']);
        $this->expectExceptionCode(409);
        Recurring::create('EDF', 'EDF', 'debit', '2026-01-01');
    }
}
