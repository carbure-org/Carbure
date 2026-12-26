<?php

/**
 * Device.php
 *
 * Device management
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Resources;

use Carbure\Lib\ApiError;
use Carbure\Lib\ApiRoute;
use Carbure\Lib\Config;
use Carbure\Lib\Db;
use Carbure\Lib\Jwt;
use Carbure\Lib\Logger;
use Carbure\Lib\PushRelay;
use Error;

final class Device {

    /** Platforms of the devices: ios (APNs, the only app before Android) or android (FCM) */
    const PLATFORMS = ['ios', 'android'];

    /** Optional details of a device sent by the mobile apps, and their maximum length */
    const DETAILS = ['model' => 100, 'os_version' => 50, 'app_version' => 20];

    /** Whether the column devices.platform exists (null: not checked yet) */
    private static ?bool $platformColumn = null;

    /** Whether the columns devices.model, os_version, app_version exist (null: not checked yet) */
    private static ?bool $detailsColumns = null;

    /** Whether devices.token may be NULL: a device without push token (null: not checked yet) */
    private static ?bool $nullableToken = null;

    /**
     * Get all devices of the authenticated user.
     *
     * @return list<array<string, mixed>> List of all devices for the user
     */
    #[ApiRoute('/device', method: 'GET')]
    public static function getMine(): array
    {
        return self::get(Jwt::getUserIdFromToken());
    }

    /**
     * Register the push token of the signed-in mobile app, received after its login or
     * changed since (FCM): the same device as the one sent at login (see register()).
     *
     * @param string|null $token       The push token (required)
     * @param string|null $name        The device name
     * @param string|null $platform    ios or android (empty: the one of the token)
     * @param string|null $model       The model (e.g. Google Pixel 8)
     * @param string|null $os_version  The version of the system (e.g. Android 15)
     * @param string|null $app_version The version of the app
     * @return array<string, mixed> The device registered
     * @throws Error If there is no token or the platform is not known (400)
     */
    #[ApiRoute('/device', method: 'POST', changes: [], self: true)]
    public static function registerMine(?string $token = null, ?string $name = '', ?string $platform = null, ?string $model = null,
        ?string $os_version = null, ?string $app_version = null): array
    {
        if (trim((string)$token) === '') {
            throw new Error("No push token", 400);
        }
        return (array)self::register(Jwt::getUserIdFromToken(), ['token' => $token, 'name' => (string)$name, 'platform' => $platform,
            'model' => $model, 'os_version' => $os_version, 'app_version' => $app_version]);
    }

    /**
     * Address of the API given to the mobile apps by the QR code of the devices
     * (https://carbure.org/app/?server=...): the setting public_url followed by /api/, the
     * portal may be opened through another address (local network); null without it (the
     * portal uses its own address).
     *
     * @return array{server: string|null}
     */
    #[ApiRoute('/device/link', method: 'GET')]
    public static function link(): array
    {
        return ['server' => Config::has('public_url') ? OAuth::baseUrl() . '/api/' : null];
    }

    /**
     * Delete a device of the authenticated user (e.g. an old phone).
     *
     * @param int $id The device id
     * @return bool True if deleted
     * @throws Error If the device does not exist or belongs to another user
     */
    #[ApiRoute('/device', method: 'DELETE', changes: [], self: true)]
    public static function delete(int $id): bool
    {
        if (!self::remove($id, Jwt::getUserIdFromToken())) {
            throw new ApiError("Device not found", 404, 'device_not_found');
        }

        return true;
    }

    /**
     * Remove a mobile app installation, released by the push service: another instance may
     * then notify it.
     *
     * @param int      $id     The device
     * @param int|null $userId Its user (null: any user)
     * @return bool True if removed
     */
    private static function remove(int $id, ?int $userId = null): bool
    {
        $device = Db::queryOne("SELECT token, user_id FROM devices WHERE id = ?", "i", $id);
        if ($device === null || ($userId !== null && (int)$device['user_id'] !== $userId)) {
            return false;
        }
        if (Db::execute("DELETE FROM devices WHERE id = ?", "i", $id)->affected_rows === 0) {
            return false;
        }
        PushRelay::release(self::pushTokens([$device]));
        return true;
    }

    /**
     * Push tokens of devices, those without a token left out.
     *
     * @param list<array<string, mixed>> $devices Rows of devices (token)
     * @return list<string> The tokens
     */
    public static function pushTokens(array $devices): array
    {
        $tokens = array_map(fn(array $device): string => (string)$device['token'], $devices);
        return array_values(array_filter($tokens, fn(string $token): bool => $token !== ''));
    }

    /**
     * Every device of the platform, for the administrators (Administration → Devices,
     * #576): the installations of the mobile apps and the web browsers of every user,
     * the last used first. The push tokens are not given: only whether there is one.
     *
     * @return list<array<string, mixed>> kind (mobile or browser), id, user_id, username,
     *               name (mobile: the name of the device; browser: its User-Agent),
     *               platform (ios, android; null for a browser), model, os_version,
     *               app_version, push (a push token is known), created_at (browser only),
     *               last_login
     */
    #[ApiRoute('/device/all', method: 'GET', admin: true)]
    public static function all(): array
    {
        $platform = self::hasPlatform() ? 'd.platform' : "'ios'";
        $details = self::hasDetails() ? 'd.model, d.os_version, d.app_version'
            : 'NULL AS model, NULL AS os_version, NULL AS app_version';
        $rows = Db::select("SELECT 'mobile' AS kind, d.id, d.user_id, u.username, d.name, $platform AS platform, $details,
                d.token IS NOT NULL AND d.token <> '' AS push, NULL AS created_at, d.lastLogin AS last_login
            FROM devices d JOIN users u ON u.id = d.user_id", "")->fetch_all(MYSQLI_ASSOC);
        foreach (Browser::all() as $browser) {
            $rows[] = ['kind' => 'browser', 'id' => $browser['id'], 'user_id' => $browser['user_id'],
                'username' => $browser['username'], 'name' => $browser['label'], 'platform' => null, 'model' => null,
                'os_version' => null, 'app_version' => null, 'push' => false, 'created_at' => $browser['created_at'],
                'last_login' => $browser['last_login']];
        }
        foreach ($rows as &$row) {
            $row['id'] = (int)$row['id'];
            $row['user_id'] = (int)$row['user_id'];
            $row['push'] = (bool)$row['push'];
        }
        unset($row);
        usort($rows, fn(array $a, array $b): int => strcmp((string)$b['last_login'], (string)$a['last_login'])
            ?: strcmp($a['kind'], $b['kind']) ?: $b['id'] <=> $a['id']);
        return $rows;
    }

    /**
     * Remove a device of any user (administrators): a mobile app installation (it no
     * longer receives the notifications) or a web browser (forgotten, listed again at its
     * next login). Its session is not closed: « sign out everywhere » of the user does.
     *
     * @param int    $id   The device
     * @param string $kind mobile or browser
     * @return bool True if removed
     * @throws Error If the kind is unknown (400) or the device does not exist (404)
     */
    #[ApiRoute('/device/all', method: 'DELETE', admin: true, changes: [])]
    public static function deleteAny(int $id, string $kind = 'mobile'): bool
    {
        $removed = match ($kind) {
            'mobile' => self::remove($id),
            'browser' => Browser::forget($id),
            default => throw new ApiError("Unknown kind of device", 400, 'device_kind_invalid'),
        };
        if (!$removed) {
            throw new ApiError("Device not found", 404, 'device_not_found');
        }
        Logger::info("Device $kind $id removed by an administrator");
        return true;
    }

    /**
     * Get all devices for a user.
     *
     * @param int $userId The user ID
     * @return list<array<string, mixed>> List of all devices for the user: id, user_id, name,
     *               token (null: the app sent none, no notification reaches it), platform (ios before the migration that adds it), lastLogin, model,
     *               os_version, app_version (null when unknown or before the migration that adds them)
     */
    public static function get(int $userId): array
    {
        $platform = self::hasPlatform() ? 'platform' : "'ios' AS platform";
        $details = self::hasDetails() ? 'model, os_version, app_version'
            : 'NULL AS model, NULL AS os_version, NULL AS app_version';
        $sql = "SELECT id, user_id, name, token, $platform, lastLogin, $details 
                FROM devices 
                WHERE user_id=? 
                ORDER BY lastLogin DESC";
        $stmt = Db::execute($sql, "i", $userId);
        $result = Db::result($stmt);

        $devices = array();
        if ($result->num_rows > 0) {
            while ($row = $result->fetch_assoc()) {
                $devices[] = $row;
            }
        }

        return $devices;
    }

    /**
     * Get a device by token.
     *
     * @param string $token The device token
     * @return array<string, mixed>|null The device data or null if not found
     */
    private static function getByToken(string $token): ?array
    {
        $sql = "SELECT id, user_id, name, token, lastLogin 
                FROM devices 
                WHERE token=?";
        $stmt = Db::execute($sql, "s", $token);
        $result = Db::result($stmt);

        if ($result->num_rows == 1) {
            return $result->fetch_assoc() ?: null;
        }

        return null;
    }

    /**
     * Register the device sent at login by a mobile app ('name', 'token' and, optional,
     * 'platform', 'model', 'os_version', 'app_version'). A device without a token (push not
     * available in the app: no Firebase in the build, token not received in time,
     * notifications refused) is still listed, without notification, and logged.
     *
     * @param int                       $userId The user ID
     * @param array<string, mixed>|null $device The device sent
     * @return array<string, mixed>|null The device registered, null without device (web
     *              portal) or without token before the migration that allows it
     * @throws Error If the platform is not known (400)
     */
    public static function register(int $userId, ?array $device): ?array
    {
        if ($device === null) {
            return null;
        }
        $token = is_scalar($device['token'] ?? null) ? trim((string)$device['token']) : '';
        $name = is_scalar($device['name'] ?? null) ? (string)$device['name'] : '';
        if ($token === '') {
            return self::registerWithoutToken($userId, $name, $device);
        }
        return self::createOrUpdate($userId, $name, $token, self::platformOf($token, $device['platform'] ?? null),
            self::details($device));
    }

    /**
     * Register a device whose app sent no push token: one row per user, name and platform
     * (no token to tell them apart), replaced by the device with its token once the app
     * sends one.
     *
     * @param int                  $userId The user ID
     * @param string               $name   The device name
     * @param array<string, mixed> $device The device sent (platform: ios when none, the
     *                                     first iOS apps sent none)
     * @return array<string, mixed>|null The device registered, null before the migration
     * @throws Error If the platform is not known (400)
     */
    private static function registerWithoutToken(int $userId, string $name, array $device): ?array
    {
        $platform = is_scalar($device['platform'] ?? null) && trim((string)$device['platform']) !== ''
            ? self::platformOf('', $device['platform']) : 'ios';
        Logger::warn("Mobile login of user $userId without a push token ($platform, \"$name\"): "
            . "no notification can reach this device");
        if (!self::hasNullableToken()) {
            return null;
        }
        $details = self::details($device);
        $known = Db::queryOne("SELECT id FROM devices WHERE user_id = ? AND token IS NULL AND name = ? AND platform = ?",
            "iss", $userId, $name, $platform);
        $deviceId = $known !== null ? (int)$known['id']
            : Db::execute("INSERT INTO devices (user_id, name, token, platform) VALUES (?, ?, NULL, ?)",
                "iss", $userId, $name, $platform)->insert_id;
        Db::execute("UPDATE devices SET lastLogin = NOW(), model = ?, os_version = ?, app_version = ? WHERE id = ?", "sssi",
            $details['model'], $details['os_version'], $details['app_version'], $deviceId);

        return ['id' => $deviceId, 'user_id' => $userId, 'name' => $name, 'token' => null, 'platform' => $platform] + $details;
    }

    /**
     * Platform of a device: the one sent (case and spaces ignored) or, when none is sent
     * (the first apps did not), the one of its push token: 64 hexadecimal characters for
     * APNs (ios), anything else (FCM tokens: long, with ':', '-', '_') for android.
     *
     * @param string $token    The push token of the device
     * @param mixed  $platform The platform sent (null or empty: none)
     * @return string ios or android
     * @throws Error If the platform sent is not known (400)
     */
    public static function platformOf(string $token, mixed $platform = null): string
    {
        $platform = is_scalar($platform) ? strtolower(trim((string)$platform)) : '';
        if ($platform === '') {
            return preg_match('/^[0-9a-f]{64}$/i', trim($token)) === 1 ? 'ios' : 'android';
        }
        if (!in_array($platform, self::PLATFORMS, true)) {
            throw new Error("Unknown device platform: $platform (" . implode(', ', self::PLATFORMS) . ")", 400);
        }
        return $platform;
    }

    /**
     * Optional details of a device sent by a mobile app: model (e.g. iPhone16,1, Google
     * Pixel 8), os_version (iOS 26.0, Android 15), app_version (1.2); trimmed, cut to their
     * maximum length, null when missing, empty or not a text.
     *
     * @param array<string, mixed> $device The device sent
     * @return array{model: ?string, os_version: ?string, app_version: ?string}
     */
    public static function details(array $device): array
    {
        $details = ['model' => null, 'os_version' => null, 'app_version' => null];
        foreach (self::DETAILS as $field => $length) {
            $value = is_scalar($device[$field] ?? null) ? trim((string)$device[$field]) : '';
            $details[$field] = $value === '' ? null : mb_substr($value, 0, $length);
        }
        return $details;
    }

    /**
     * Create a new device or update if it already exists.
     *
     * @param int    $userId   The user ID
     * @param string $name     The device name
     * @param string $token    The unique device token
     * @param string $platform ios or android; empty: the one of the token (see platformOf())
     * @param array<string, mixed> $details Optional model, os_version, app_version (see details()),
     *                                      ignored before the migration that adds them
     * @return array<string, mixed> The created or updated device data with id
     * @throws Error If the platform is not known (400)
     */
    public static function createOrUpdate(int $userId, string $name, string $token, string $platform = '', array $details = []): array
    {
        $platform = self::platformOf($token, $platform);
        $details = self::details($details);
        // Check if device with this token already exists
        $existingDevice = self::getByToken($token);

        if ($existingDevice) {
            // Update existing device (it may now belong to another user of the household)
            $sql = "UPDATE devices 
                    SET name=?, user_id=?, lastLogin=NOW() 
                    WHERE token=?";
            Db::execute($sql, "sis", $name, $userId, $token);
            
            $deviceId = $existingDevice['id'];
        } else {
            // Create new device
            $sql = "INSERT INTO devices (user_id, name, token, lastLogin) 
                    VALUES (?, ?, ?, NOW())";
            $stmt = Db::execute($sql, "iss", $userId, $name, $token);
            
            $deviceId = $stmt->insert_id;
        }
        if (self::hasPlatform()) {
            Db::execute("UPDATE devices SET platform=? WHERE token=?", "ss", $platform, $token);
        }
        if (self::hasDetails()) {
            Db::execute("UPDATE devices SET model=?, os_version=?, app_version=? WHERE token=?", "ssss",
                $details['model'], $details['os_version'], $details['app_version'], $token);
        }
        // The same device listed before without its token
        if (self::hasNullableToken()) {
            Db::execute("DELETE FROM devices WHERE user_id = ? AND token IS NULL AND name = ? AND platform = ?",
                "iss", $userId, $name, $platform);
        }

        return array(
            'id' => $deviceId,
            'user_id' => $userId,
            'name' => $name,
            'token' => $token,
            'platform' => $platform
        ) + $details;
    }

    /**
     * Whether the column devices.platform exists: the code runs before the migration
     * that adds it (2026-10-23_device_platform), every device being then an iOS one.
     *
     * @return bool
     */
    private static function hasPlatform(): bool
    {
        return self::$platformColumn ??= (int)(Db::queryOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devices' AND COLUMN_NAME = 'platform'", "")['n'] ?? 0) > 0;
    }

    /**
     * Whether the columns devices.model, os_version and app_version exist: the code runs
     * before the migration that adds them (2026-10-25_device_model), the details being then
     * ignored.
     *
     * @return bool
     */
    private static function hasDetails(): bool
    {
        return self::$detailsColumns ??= (int)(Db::queryOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devices' AND COLUMN_NAME = 'app_version'", "")['n'] ?? 0) > 0;
    }

    /**
     * Whether devices.token may be NULL: the code runs before the migration that allows it
     * (2026-10-28_device_without_token), a device without token being then not listed. A device
     * without token is told apart by its platform: it needs the column devices.platform too.
     *
     * @return bool
     */
    private static function hasNullableToken(): bool
    {
        return self::hasPlatform() && (self::$nullableToken ??= (int)(Db::queryOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'devices' AND COLUMN_NAME = 'token' AND IS_NULLABLE = 'YES'", "")['n'] ?? 0) > 0);
    }

    /**
     * Send push notification to all devices of a user, through the push service
     * (Carbure Push); the devices it reports unregistered (app removed, token expired)
     * are forgotten.
     *
     * @param int $userId The user ID
     * @param string $title Notification title
     * @param string $body Notification body
     * @param int $badge Badge number to display on the app icon (optional)
     * @param array<string, mixed> $data Optional custom data payload
     * @return array<string, array<string, mixed>> Results for each device (see PushRelay::sendToMultiple())
     */
    public static function sendNotification(int $userId, string $title, string $body, int $badge = 0, array $data = []): array
    {
        // The devices of the user that sent a push token
        $devices = array_filter(self::get($userId), fn(array $device) => $device['token'] !== null);

        if (empty($devices)) {
            Logger::info("No device with a push token for user $userId");
            return [];
        }
        
        // Tokens and their platform
        $deviceTokens = array_column($devices, 'platform', 'token');
        
        // Send notifications
        Logger::info("Sending push notification to " . count($deviceTokens) . " device(s) for user $userId");
        $results = PushRelay::sendToMultiple($deviceTokens, $title, $body, $badge, $data);
        foreach ($results as $token => $result) {
            if (($result['status'] ?? null) === 'unregistered') {
                Db::execute("DELETE FROM devices WHERE token=? AND user_id=?", "si", (string)$token, $userId);
                Logger::info("Device of user $userId removed: unregistered from the push notifications");
            }
        }
        return $results;
    }

    /**
     * Test sending a notification to the user's devices.
     *
     * @return array<string, array<string, mixed>> Results of the test notification
     */
    #[ApiRoute('/device/push', method: 'POST', changes: [], self: true)]
    public static function testNotification(): array
    {
        $userId = Jwt::getUserIdFromToken();
        return self::sendNotification($userId, "Test Notification", "This is a test notification from Carbure.");
    }
}
