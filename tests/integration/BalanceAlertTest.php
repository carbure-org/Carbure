<?php

use Carbure\Lib\ApiError;
use Carbure\Lib\Db;
use Carbure\Lib\Mailer;
use Carbure\Resources\BalanceAlert;
use Carbure\Resources\Bank;
use Carbure\Resources\Notification;
use Carbure\Resources\Transaction;

/**
 * Alerts when the balance of a followed account goes below or above the threshold of a
 * user (data set: the account 111@bnp, followed by the admin and the user)
 */
class BalanceAlertTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FakeSmtpServer::start();
        BalanceAlert::reset();
        $this->loginAs(self::ADMIN);
    }

    protected function tearDown(): void
    {
        FakeSmtpServer::unconfigure();
        BalanceAlert::reset();
        parent::tearDown();
    }

    public function testSetReadAndDeleteAnAlert()
    {
        $this->assertSame([], BalanceAlert::get());
        $this->assertSame(['account' => '111@bnp', 'direction' => 'below', 'threshold' => 200.5, 'triggered' => false],
            BalanceAlert::set('111@bnp', 'below', '200.5'));
        // A low and a high threshold on the same account; an overdraft is a negative amount
        BalanceAlert::set('111@bnp', 'above', 5000);
        BalanceAlert::set('111@bnp', 'below', '-100');
        $this->assertSame([
            ['account' => '111@bnp', 'direction' => 'above', 'threshold' => 5000.0, 'triggered' => false],
            ['account' => '111@bnp', 'direction' => 'below', 'threshold' => -100.0, 'triggered' => false],
        ], BalanceAlert::get());

        // Each user has his own
        $this->loginAs(self::USER);
        $this->assertSame([], BalanceAlert::get());

        $this->loginAs(self::ADMIN);
        $this->assertTrue(BalanceAlert::delete('111@bnp', 'above'));
        $this->assertSame(['below'], array_column(BalanceAlert::get(), 'direction'));
        $this->assertApiError(404, 'balance_alert_not_found', fn() => BalanceAlert::delete('111@bnp', 'above'));
    }

    /**
     * @dataProvider refusedAlerts
     */
    public function testRefusedAlerts($account, $direction, $threshold, $status, $code)
    {
        Db::query("INSERT INTO bank_account (bank_name, account_number, user_id) VALUES ('manual', 'cash', 1)");
        $this->assertApiError($status, $code, fn() => BalanceAlert::set($account, $direction, $threshold));
    }

    public static function refusedAlerts()
    {
        return [
            'not followed' => ['999@bnp', 'below', 10, 404, 'account_not_found'],
            'not a bankId' => ['111', 'below', 10, 400, 'balance_alert_account_invalid'],
            'no bank' => ['111@', 'below', 10, 400, 'balance_alert_account_invalid'],
            'manual account' => ['cash@manual', 'below', 10, 400, 'balance_alert_manual'],
            'direction' => ['111@bnp', 'under', 10, 400, 'balance_alert_direction_invalid'],
            'not a number' => ['111@bnp', 'below', 'lots', 400, 'balance_alert_threshold_invalid'],
            'too large' => ['111@bnp', 'below', '-1e14', 400, 'balance_alert_threshold_invalid'],
        ];
    }

    public function testOffByDefault()
    {
        BalanceAlert::set('111@bnp', 'below', 200);
        $this->balance('111', 'bnp', 50);

        $this->assertSame(0, BalanceAlert::check());
        $this->assertSame([], FakePushRelay::requests());
        $this->assertSame([], FakeSmtpServer::messages());
        $this->assertFalse(Notification::preferences(self::ADMIN)['balance']['push']);
        $this->assertFalse(Notification::preferences(self::ADMIN)['balance']['email']);
    }

    public function testAlertOncePerCrossingAndArmedAgainWhenTheBalanceComesBack()
    {
        $this->subscribe(self::ADMIN, true, false);
        BalanceAlert::set('111@bnp', 'below', 200);

        // No balance known yet, then 200 € is not below 200 €
        $this->assertSame(0, BalanceAlert::check());
        $this->balance('111', 'bnp', 200);
        $this->assertSame(0, BalanceAlert::check());

        $this->balance('111', 'bnp', 152.3);
        $this->assertSame(1, BalanceAlert::check());
        $requests = FakePushRelay::requests();
        $this->assertCount(1, $requests);
        $this->assertSame('Solde bas : 111', $requests[0]['payload']['aps']['alert']['title']);
        $this->assertSame('Solde : 152,30 € (seuil : 200,00 €)', $requests[0]['payload']['aps']['alert']['body']);
        $this->assertSame(Transaction::countUnpointed(), $requests[0]['payload']['aps']['badge']);
        $this->assertTrue(BalanceAlert::get()[0]['triggered']);

        // Not again while the balance stays low
        FakePushRelay::start();
        $this->balance('111', 'bnp', 20);
        $this->assertSame(0, BalanceAlert::check());
        $this->assertSame([], FakePushRelay::requests());

        // Back above the threshold: armed again, alerted at the next crossing
        $this->balance('111', 'bnp', 900);
        $this->assertSame(0, BalanceAlert::check());
        $this->assertFalse(BalanceAlert::get()[0]['triggered']);
        $this->balance('111', 'bnp', 100);
        $this->assertSame(1, BalanceAlert::check());

        // A changed alert is armed again
        BalanceAlert::set('111@bnp', 'below', 150);
        $this->assertSame(1, BalanceAlert::check());
    }

    public function testAlertAboveByEmailInTheLanguageOfTheUserWithTheNameOfTheAccount()
    {
        Db::query("UPDATE bank_account SET label = 'Livret A' WHERE account_number = '111'");
        $this->subscribe(self::USER, false, true);
        $this->loginAs(self::USER);
        BalanceAlert::set('111@bnp', 'above', 10000);
        $this->balance('111', 'bnp', 12500);

        $this->assertSame(1, BalanceAlert::check());
        $this->assertSame([], FakePushRelay::requests());
        $messages = FakeSmtpServer::messages();
        $this->assertCount(1, $messages);
        $this->assertSame(['user@example.com'], $messages[0]['to']);
        $this->assertStringContainsString('Subject: ' . Mailer::encodeHeader('[Carbure] High balance: Livret A'), $messages[0]['data']);
        $this->assertStringContainsString('Balance: 12,500.00 € (threshold: 10,000.00 €)', quoted_printable_decode($messages[0]['data']));
    }

    public function testNotAlertedWhileUnsubscribedThenAlertedOnceSubscribed()
    {
        BalanceAlert::set('111@bnp', 'below', 200);
        $this->balance('111', 'bnp', 50);
        $this->assertSame(0, BalanceAlert::check());
        $this->assertFalse(BalanceAlert::get()[0]['triggered']);

        $this->subscribe(self::ADMIN, true, false);
        $this->assertSame(1, BalanceAlert::check());
    }

    public function testEachUserAlertedOnTheSameAccount()
    {
        $this->subscribe(self::ADMIN, true, false);
        $this->subscribe(self::USER, false, true);
        BalanceAlert::set('111@bnp', 'below', 0);
        $this->loginAs(self::USER);
        BalanceAlert::set('111@bnp', 'below', 0);
        $this->balance('111', 'bnp', -42);

        $this->assertSame(2, BalanceAlert::check());
        $this->assertSame(['Solde bas : 111'], array_map(fn($request) => $request['payload']['aps']['alert']['title'], FakePushRelay::requests()));
        $this->assertSame(['user@example.com'], array_merge(...array_column(FakeSmtpServer::messages(), 'to')));
    }

    public function testAlertsDroppedWhenTheAccountIsNoLongerFollowed()
    {
        BalanceAlert::set('111@bnp', 'below', 200);
        $ids = array_column(Db::select("SELECT id FROM bank_account WHERE account_number = '111'", "")->fetch_all(MYSQLI_ASSOC), 'id');

        // Still followed through the other row
        Bank::delete((int)$ids[0]);
        $this->assertSame(1, $this->alerts());
        Bank::delete((int)$ids[1]);
        $this->assertSame(0, $this->alerts());
        $this->assertSame([], BalanceAlert::get());
    }

    public function testAlertsDeletedWithTheUser()
    {
        $this->loginAs(self::USER);
        BalanceAlert::set('111@bnp', 'below', 10);
        Db::execute("DELETE FROM users WHERE id = ?", "i", self::USER);
        $this->assertSame(0, $this->alerts());
    }

    public function testBeforeTheMigrationNoAlert()
    {
        Db::query("DROP TABLE balance_alert");
        BalanceAlert::reset();
        try {
            $this->assertSame([], BalanceAlert::get());
            $this->assertSame(0, BalanceAlert::check());
            $this->assertApiError(404, 'balance_alert_not_found', fn() => BalanceAlert::delete('111@bnp', 'below'));
            $this->assertApiError(409, 'balance_migration_pending', fn() => BalanceAlert::set('111@bnp', 'below', 10));
            // An account is still unfollowed
            $this->assertTrue(Bank::delete((int)Db::queryOne("SELECT MIN(id) AS id FROM bank_account", "")['id']));
        } finally {
            Db::query(implode("\n", array_filter(explode("\n", file_get_contents(__DIR__ . '/../../sql/migrations/2026-12-18_balance_alert.sql')),
                fn($line) => !str_starts_with($line, '--'))));
            BalanceAlert::reset();
        }
    }

    /**
     * The call fails with this status and stable code
     */
    private function assertApiError($status, $code, callable $call)
    {
        try {
            $call();
            $this->fail("Expected $code");
        } catch (ApiError $e) {
            $this->assertSame([$status, $code], [$e->getCode(), $e->getErrorCode()]);
        }
    }

    /**
     * Turn the balance alerts on for a user
     */
    private function subscribe($userId, $push, $email)
    {
        Db::execute("INSERT INTO user_notification (user_id, kind, push, email) VALUES (?, 'balance', ?, ?)", "iii", $userId, (int)$push, (int)$email);
    }

    /**
     * The balance read by a synchronization of an account
     */
    private function balance($number, $bank, $amount)
    {
        Db::execute("UPDATE bank_account SET balance = ?, balance_at = NOW() WHERE account_number = ? AND bank_name = ?", "dss", $amount, $number, $bank);
    }

    /**
     * Number of alerts set
     */
    private function alerts()
    {
        return (int)Db::queryOne("SELECT COUNT(*) AS n FROM balance_alert", "")['n'];
    }
}
