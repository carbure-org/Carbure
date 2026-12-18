<?php

/**
 * BalanceAlert.php
 *
 * Alerts of the users when the balance of a followed account goes below or above their
 * threshold (#653).
 *
 * - Set by each user in the Notifications section of his profile: an account
 *   (bankId = account_number@bank_name), a direction (below, above) and an amount, which
 *   can be negative (an overdraft). One alert per account and direction: a low and a high
 *   threshold on the same account.
 * - Checked at the end of each synchronization, on the balance that woob gave for each
 *   account (bank_account.balance, written by the synchronization): the manual accounts
 *   and the accounts whose bank gives no balance never alert.
 * - Sent with the kind "balance" of the notification preferences, off on every channel by
 *   default (opt-in).
 * - Once per crossing (balance_alert.triggered): not at every synchronization while the
 *   balance stays beyond the threshold; armed again when the balance comes back on the
 *   other side, or when the alert is changed.
 * - An alert on an account that is no longer followed is dropped with the account.
 * - Before the migrations 2026-12-18_balance_alert and 2026-12-18_bank_account_balance,
 *   no alert: GET answers none and PUT 409.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Resources;

use Carbure\Lib\ApiError;
use Carbure\Lib\ApiRoute;
use Carbure\Lib\Db;
use Carbure\Lib\Jwt;
use Carbure\Lib\Logger;
use Carbure\Lib\Messages;
use Error;
use Throwable;

final class BalanceAlert {

    /** Kind of notification of the alerts */
    const KIND = 'balance';

    /** Directions of an alert: the balance goes above or below the threshold */
    const DIRECTIONS = ['above', 'below'];

    /** Highest threshold accepted, in absolute value (decimal(15,2)) */
    const MAX_THRESHOLD = 9999999999999.99;

    /**
     * Whether the table balance_alert and the balance of the accounts exist, read once
     */
    private static ?bool $ready = null;

    /**
     * Whether the alerts can be read, saved and checked: the migrations
     * 2026-12-18_balance_alert and 2026-12-18_bank_account_balance are applied. Read once
     * per request.
     *
     * @return bool
     */
    public static function ready(): bool
    {
        return self::$ready ??= Db::queryOne("SELECT
            (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'balance_alert')
          + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_account'
                AND COLUMN_NAME = 'balance') AS found", "")['found'] == 2;
    }

    /**
     * Forget whether the migrations are applied (tests that drop or create the table).
     *
     * @return void
     */
    public static function reset(): void
    {
        self::$ready = null;
    }

    /**
     * The balance alerts of the authenticated user, on the followed accounts.
     *
     * @return list<array{account: string, direction: string, threshold: float, triggered: bool}>
     *               The alerts: account (bankId), direction, threshold, triggered (alerted,
     *               the balance still beyond the threshold)
     */
    #[ApiRoute('/bank/balance/alert', method: 'GET')]
    public static function get(): array
    {
        if (!self::ready()) {
            return [];
        }
        $rows = Db::select("SELECT a.account_number, a.bank_name, a.direction, a.threshold, a.triggered FROM balance_alert a
            WHERE a.user_id = ? AND EXISTS (SELECT 1 FROM bank_account b WHERE b.account_number = a.account_number AND b.bank_name = a.bank_name)
            ORDER BY a.bank_name, a.account_number, a.direction", "i", Jwt::getUserIdFromToken())->fetch_all(MYSQLI_ASSOC);
        return array_map(fn(array $row): array => self::alertOf($row), $rows);
    }

    /**
     * Set an alert of the authenticated user on the balance of a followed account, replacing
     * his previous one in that direction (armed again: alerted at the next synchronization
     * if the balance is already beyond the new threshold).
     *
     * @param string           $account   The account: bankId (account_number@bank_name)
     * @param string           $direction below or above
     * @param int|float|string $threshold An amount, negative for an overdraft
     * @return array{account: string, direction: string, threshold: float, triggered: bool} The alert
     * @throws Error If the account is not followed (404), the direction or the threshold is
     *               not valid (400), or the migrations are not applied yet (409)
     */
    #[ApiRoute('/bank/balance/alert', method: 'PUT', changes: [], self: true)]
    public static function set(string $account, string $direction, int|float|string $threshold): array
    {
        [$number, $bank] = self::followedAccount($account);
        if (!in_array($direction, self::DIRECTIONS, true)) {
            throw new ApiError("The direction must be above or below", 400, 'balance_alert_direction_invalid');
        }
        $amount = self::thresholdValue($threshold);
        if (!self::ready()) {
            throw new ApiError("The database must be updated first", 409, 'balance_migration_pending');
        }
        Db::execute("INSERT INTO balance_alert (user_id, account_number, bank_name, direction, threshold, triggered) VALUES (?, ?, ?, ?, ?, 0)
            ON DUPLICATE KEY UPDATE threshold = VALUES(threshold), triggered = 0",
            "isssd", Jwt::getUserIdFromToken(), $number, $bank, $direction, $amount);
        return ['account' => "$number@$bank", 'direction' => $direction, 'threshold' => $amount, 'triggered' => false];
    }

    /**
     * Remove an alert of the authenticated user on the balance of an account.
     *
     * @param string $account   The account: bankId (account_number@bank_name)
     * @param string $direction below or above
     * @return bool True if removed
     * @throws Error If the user has no such alert (404)
     */
    #[ApiRoute('/bank/balance/alert', method: 'DELETE', changes: [], self: true)]
    public static function delete(string $account, string $direction): bool
    {
        [$number, $bank] = self::splitAccount($account);
        $removed = self::ready() && Db::execute("DELETE FROM balance_alert WHERE user_id = ? AND account_number = ? AND bank_name = ? AND direction = ?",
            "isss", Jwt::getUserIdFromToken(), $number, $bank, $direction)->affected_rows > 0;
        if (!$removed) {
            throw new ApiError("No alert on the balance of this account", 404, 'balance_alert_not_found');
        }
        return true;
    }

    /**
     * Drop the alerts of an account no longer followed by the household.
     *
     * @param string $accountNumber The account identifier in woob
     * @param string $bankName      The woob backend name
     * @return void
     */
    public static function dropAlerts(string $accountNumber, string $bankName): void
    {
        if (self::ready() && Db::queryOne("SELECT 1 FROM bank_account WHERE account_number = ? AND bank_name = ?",
            "ss", $accountNumber, $bankName) === null) {
            Db::execute("DELETE FROM balance_alert WHERE account_number = ? AND bank_name = ?", "ss", $accountNumber, $bankName);
        }
    }

    /**
     * Check the balances of the accounts and alert the users whose threshold is crossed.
     * A failure is logged: it never fails a synchronization.
     *
     * @return int The number of alerts sent
     */
    public static function check(): int
    {
        try {
            return self::checkAll();
        } catch (Throwable $e) {
            Logger::error("Check of the balance alerts failed: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Check every alert against the balance of its account: alert once when it is crossed,
     * arm it again when the balance is back on the other side.
     *
     * @return int The number of alerts sent
     */
    public static function checkAll(): int
    {
        if (!self::ready()) {
            return 0;
        }
        $sent = 0;
        foreach (self::watched() as $alert) {
            $sent += self::update($alert) ? 1 : 0;
        }
        if ($sent > 0) {
            Logger::info("$sent balance alert(s) sent");
        }
        return $sent;
    }

    /**
     * Whether a balance crosses the threshold of an alert: strictly below or above it.
     *
     * @param float  $balance   The balance of the account
     * @param string $direction above or below
     * @param float  $threshold The threshold
     * @return bool
     */
    public static function crossed(float $balance, string $direction, float $threshold): bool
    {
        return $direction === 'above' ? $balance > $threshold : $balance < $threshold;
    }

    /**
     * Title and text of an alert, in the language of the user (Messages): "Solde bas :
     * Compte courant" / "Solde : 152,30 € (seuil : 200,00 €)".
     *
     * @param string $language  The language of the user
     * @param string $name      The name of the account
     * @param string $direction above or below
     * @param float  $balance   The balance
     * @param float  $threshold The threshold
     * @return array{0: string, 1: string} Title and text
     */
    public static function message(string $language, string $name, string $direction, float $balance, float $threshold): array
    {
        $title = Messages::t($language, 'balance_' . $direction . '_title', ['account' => $name]);
        $body = Messages::t($language, 'balance_body', [
            'balance' => Messages::amount($language, $balance),
            'threshold' => Messages::amount($language, $threshold),
        ]);
        return [$title, $body];
    }

    /**
     * The alerts on the accounts with a known balance, with the user, his language and the
     * name of the account (its label, else its number).
     *
     * @return list<array<string, mixed>> The rows
     */
    private static function watched(): array
    {
        return Db::select("SELECT a.user_id, a.account_number, a.bank_name, a.direction, a.threshold, a.triggered, u.language,
                b.balance, COALESCE(b.label, a.account_number) AS name
            FROM balance_alert a JOIN users u ON u.id = a.user_id
            JOIN (SELECT account_number, bank_name, MAX(label) AS label,
                    SUBSTRING_INDEX(GROUP_CONCAT(balance ORDER BY balance_at DESC), ',', 1) AS balance
                  FROM bank_account WHERE balance IS NOT NULL GROUP BY account_number, bank_name) b
              ON b.account_number = a.account_number AND b.bank_name = a.bank_name
            ORDER BY a.bank_name, a.account_number, a.user_id, a.direction", "")->fetch_all(MYSQLI_ASSOC);
    }

    /**
     * Update an alert with the balance of its account: alert the user when it is crossed
     * and he was not alerted yet, arm it again when it is not crossed.
     *
     * @param array<string, mixed> $alert The alert (row of watched())
     * @return bool Whether the user was alerted
     */
    private static function update(array $alert): bool
    {
        $balance = (float)$alert['balance'];
        $threshold = (float)$alert['threshold'];
        $direction = (string)$alert['direction'];
        $crossed = self::crossed($balance, $direction, $threshold);
        $userId = (int)$alert['user_id'];
        // Not alerted while the user receives no balance alert: alerted once he does
        if ($crossed === (bool)(int)$alert['triggered'] || ($crossed && !self::subscribed($userId))) {
            return false;
        }
        Db::execute("UPDATE balance_alert SET triggered = ? WHERE user_id = ? AND account_number = ? AND bank_name = ? AND direction = ?",
            "iisss", (int)$crossed, $userId, $alert['account_number'], $alert['bank_name'], $direction);
        if (!$crossed) {
            return false;
        }
        [$title, $body] = self::message((string)$alert['language'], (string)$alert['name'], $direction, $balance, $threshold);
        Notification::notify($userId, self::KIND, $title, $body, Transaction::countUnpointed());
        return true;
    }

    /**
     * Whether a user receives the balance alerts on at least one channel.
     *
     * @param int $userId The user
     * @return bool
     */
    private static function subscribed(int $userId): bool
    {
        $channels = Notification::preferences($userId)[self::KIND];
        return $channels['push'] || $channels['email'];
    }

    /**
     * An alert as answered by the API.
     *
     * @param array<string, mixed> $row A row of balance_alert
     * @return array{account: string, direction: string, threshold: float, triggered: bool}
     */
    private static function alertOf(array $row): array
    {
        return [
            'account' => $row['account_number'] . '@' . $row['bank_name'],
            'direction' => (string)$row['direction'],
            'threshold' => (float)$row['threshold'],
            'triggered' => (bool)(int)$row['triggered'],
        ];
    }

    /**
     * Account number and bank of a bankId (account_number@bank_name).
     *
     * @param string $account The bankId
     * @return array{0: string, 1: string}
     * @throws Error If it is not a bankId (400)
     */
    private static function splitAccount(string $account): array
    {
        $at = strrpos($account, '@');
        if ($at === false || $at === 0 || $at === strlen($account) - 1) {
            throw new ApiError("The account must be account_number@bank_name", 400, 'balance_alert_account_invalid');
        }
        return [substr($account, 0, $at), substr($account, $at + 1)];
    }

    /**
     * A followed account, not a manual one (it has no balance), sent by a user.
     *
     * @param string $account The bankId
     * @return array{0: string, 1: string} Its account number and bank
     * @throws Error If it is not a bankId (400), not followed (404) or a manual account (400)
     */
    private static function followedAccount(string $account): array
    {
        [$number, $bank] = self::splitAccount($account);
        if (Db::queryOne("SELECT 1 FROM bank_account WHERE account_number = ? AND bank_name = ?", "ss", $number, $bank) === null) {
            throw new ApiError("Account not found", 404, 'account_not_found');
        }
        if ($bank === Bank::MANUAL) {
            throw new ApiError("A manual account has no balance to watch", 400, 'balance_alert_manual');
        }
        return [$number, $bank];
    }

    /**
     * Stored value of a threshold sent by a user: an amount, negative for an overdraft,
     * rounded to the cent.
     *
     * @param int|float|string $threshold The threshold sent (a number or a numeric string)
     * @return float
     * @throws Error If it is not an amount (400)
     */
    public static function thresholdValue(int|float|string $threshold): float
    {
        $value = filter_var($threshold, FILTER_VALIDATE_FLOAT);
        if ($value === false || !is_finite($value) || abs($value) > self::MAX_THRESHOLD) {
            throw new ApiError("The threshold must be an amount", 400, 'balance_alert_threshold_invalid');
        }
        return round($value, 2);
    }
}
