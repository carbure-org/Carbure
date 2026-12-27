<?php

/**
 * PushRelay.php
 *
 * Client of Carbure Push, the external service that sends the push notifications of
 * the mobile apps: iOS (APNs) and Android (FCM); it holds the credentials of the
 * providers, the instances do not. The relay is always the official one
 * (https://api.carbure.org; the tests point CARBURE_PUSH_URL to their fake relay).
 * Setting push_api_key: the key of the instance, a secret never logged (shown to the
 * administrators only, GET /system/push). The instance gets its key itself:
 * register() solves the proof of work of the relay and returns a new key; rotate()
 * replaces a known key (the devices follow it). Without a key, no push is sent.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Error;

final class PushRelay {

    /** The relay of Carbure */
    public const URL = 'https://api.carbure.org';

    /** Environment variable that replaces the relay: tests only (their fake relay) */
    public const TEST_URL_VARIABLE = 'CARBURE_PUSH_URL';

    /** Device tokens per request (limit of the relay) */
    private const TOKENS_PER_REQUEST = 20;

    /** Seconds given to the release of a device: the user waits for its removal */
    private const RELEASE_TIMEOUT = 3;

    /** Highest proof-of-work difficulty solved (2^26 hashes: about a minute) */
    private const MAX_DIFFICULTY = 26;

    /** HTTP status of each result of the relay, in the results of sendToMultiple() */
    private const HTTP_CODES = ['sent' => 200, 'unregistered' => 410, 'invalid_token' => 400, 'forbidden' => 403, 'device_limit' => 403];

    /**
     * Whether the instance has an API key of the relay.
     *
     * @return bool
     */
    public static function isConfigured(): bool
    {
        return Config::has('push_api_key');
    }

    /**
     * URL of the relay, without a final slash: the relay of Carbure (in the tests, their
     * fake relay given by CARBURE_PUSH_URL).
     *
     * @return string
     */
    public static function url(): string
    {
        $test = getenv(self::TEST_URL_VARIABLE);
        return rtrim(is_string($test) && $test !== '' ? $test : self::URL, '/');
    }

    /**
     * API key of the instance.
     *
     * @return string '' if the instance is not registered
     */
    public static function apiKey(): string
    {
        return self::isConfigured() ? (string)Config::get('push_api_key') : '';
    }

    /**
     * Send a notification to devices of the mobile apps.
     *
     * @param array<string, string> $devices Platform (ios or android) by device token
     * @param string               $title   Title
     * @param string               $body    Text
     * @param int                  $badge   Badge of the app icon
     * @param array<string, mixed> $data    Custom data read by the app
     * @return array<string, array<string, mixed>> By token: success, http_code, status (sent,
     *               unregistered, invalid_token, forbidden, device_limit, error), response
     *               and, when not sent, error
     */
    public static function sendToMultiple(array $devices, string $title, string $body, int $badge = 0, array $data = []): array
    {
        $tokens = array_map('strval', array_keys($devices));
        if (!self::isConfigured()) {
            Logger::info("Push notification not sent: no API key of the push service (push_api_key)");
            return array_fill_keys($tokens, self::failure('error', 0, 'Push service not configured (push_api_key)'));
        }
        $message = ['title' => mb_substr($title, 0, 200), 'body' => mb_substr($body, 0, 2000), 'badge' => max(0, $badge)];
        if ($data) {
            $message['data'] = $data;
        }

        $results = [];
        foreach (array_chunk($tokens, self::TOKENS_PER_REQUEST) as $chunk) {
            $items = array_map(fn(string $token): array => ['token' => $token, 'platform' => $devices[$token]], $chunk);
            $results += self::pushChunk($chunk, $items, $message);
        }
        return $results;
    }

    /**
     * Register the instance on the relay: a new API key.
     *
     * @param string $name Name of the instance (e.g. the host of its public URL)
     * @return array<string, mixed> api_key, key_id, limits
     * @throws Error If the relay refuses or cannot be reached (502), or too many
     *               registrations (429)
     */
    public static function register(string $name): array
    {
        $challenge = self::request('GET', '/v1/register/challenge');
        self::expect($challenge, 200, 'challenge');
        $difficulty = (int)($challenge['data']['difficulty'] ?? 0);
        $text = (string)($challenge['data']['challenge'] ?? '');
        if ($text === '' || $difficulty > self::MAX_DIFFICULTY) {
            throw new ApiError("Unexpected challenge from the push service", 502, 'push_unexpected_answer');
        }

        $nonce = self::solve($text, $difficulty);
        $result = self::request('POST', '/v1/register', ['challenge' => $text, 'nonce' => $nonce, 'name' => mb_substr($name, 0, 100)]);
        self::expect($result, 201, 'registration');
        return self::newKey($result['data']);
    }

    /**
     * Release devices removed from the instance: the relay binds a device to the key that
     * notifies it, and refuses it to the key of another instance until then. Best effort: a
     * failure is logged, the relay releases the devices no longer notified by itself.
     *
     * @param list<string> $tokens The device tokens
     * @return void
     */
    public static function release(array $tokens): void
    {
        if (!self::isConfigured()) {
            return;
        }
        foreach ($tokens as $token) {
            try {
                $answer = self::request('DELETE', '/v1/devices/' . rawurlencode($token), null, self::apiKey(), self::RELEASE_TIMEOUT);
            } catch (Error) {
                // Unreachable (already logged): not tried for the other devices
                return;
            }
            // 404: not bound to this key (never notified, or already released)
            if (!in_array($answer['status'], [204, 404], true)) {
                Logger::warn("Push service did not release a device: HTTP {$answer['status']}");
            }
        }
    }

    /**
     * Replace the API key of the instance by a new one (the devices follow it).
     *
     * @return array<string, mixed>|null api_key, key_id; null if the relay no longer accepts
     *               the current key (revoked, or renewed by a request whose answer was lost)
     * @throws Error If there is no key (400), or the relay fails (502)
     */
    public static function rotate(): ?array
    {
        if (!self::isConfigured()) {
            throw new ApiError("No API key of the push service", 400, 'push_no_api_key');
        }
        $result = self::request('POST', '/v1/keys/rotate', null, (string)Config::get('push_api_key'));
        if ($result['status'] === 401) {
            return null;
        }
        self::expect($result, 201, 'key renewal');
        return self::newKey($result['data']);
    }

    /**
     * Status of the relay and of the key of the instance: the relay answers
     * (GET /v1/health), the key is accepted (GET /v1/keys/current) and its use.
     *
     * @return array{relay: array<string, mixed>, key: array<string, mixed>} relay: reachable,
     *               status (ok, error, unreachable), version, error; key: state (valid,
     *               invalid, none, unknown) and, when valid, key_id, devices, used_today,
     *               limits; error when invalid or unknown
     */
    public static function status(): array
    {
        return ['relay' => self::relayHealth(), 'key' => self::keyStatus()];
    }

    /**
     * Find the nonce of a proof-of-work challenge: SHA-256("<challenge>:<nonce>")
     * starts with <difficulty> zero bits.
     *
     * @param string $challenge  The challenge
     * @param int    $difficulty Leading zero bits
     * @return string The nonce
     */
    public static function solve(string $challenge, int $difficulty): string
    {
        $bytes = intdiv($difficulty, 8);
        $shift = 8 - $difficulty % 8;
        $zeros = str_repeat("\0", $bytes);
        for ($nonce = 0; ; $nonce++) {
            $hash = hash('sha256', "$challenge:$nonce", true);
            if (strncmp($hash, $zeros, $bytes) === 0 && ($shift === 8 || (ord($hash[$bytes]) >> $shift) === 0)) {
                return (string)$nonce;
            }
        }
    }

    /**
     * Health of the relay (GET /v1/health, without key).
     *
     * @return array<string, mixed> reachable, status (ok, error, unreachable), version, error
     */
    private static function relayHealth(): array
    {
        try {
            $answer = self::request('GET', '/v1/health');
        } catch (Error $e) {
            return ['reachable' => false, 'status' => 'unreachable', 'version' => '', 'error' => $e->getMessage()];
        }
        $ok = $answer['status'] === 200 && ($answer['data']['status'] ?? '') === 'ok';
        return ['reachable' => true, 'status' => $ok ? 'ok' : 'error', 'version' => (string)($answer['data']['version'] ?? ''),
            'error' => $ok ? null : (string)($answer['data']['error'] ?? "HTTP {$answer['status']}")];
    }

    /**
     * Status of the key of the instance (GET /v1/keys/current).
     *
     * @return array<string, mixed> state (valid, invalid, none, unknown), key_id, devices,
     *               used_today, limits when valid, error when invalid or unknown
     */
    private static function keyStatus(): array
    {
        if (!self::isConfigured()) {
            return ['state' => 'none'];
        }
        try {
            $answer = self::request('GET', '/v1/keys/current', null, self::apiKey());
        } catch (Error $e) {
            return ['state' => 'unknown', 'error' => $e->getMessage()];
        }
        $error = (string)($answer['data']['error'] ?? "HTTP {$answer['status']}");
        if ($answer['status'] !== 200) {
            return ['state' => $answer['status'] === 401 ? 'invalid' : 'unknown', 'error' => $error];
        }
        $data = $answer['data'];
        return ['state' => 'valid', 'key_id' => (string)($data['key_id'] ?? ''), 'devices' => (int)($data['devices'] ?? 0),
            'used_today' => (int)($data['used_today'] ?? 0), 'limits' => is_array($data['limits'] ?? null) ? $data['limits'] : null];
    }

    /**
     * Send a notification to at most TOKENS_PER_REQUEST devices.
     *
     * @param list<string>                    $tokens  The device tokens
     * @param list<array{token: string, platform: string}> $items The tokens and their platform, as sent
     * @param array<string, mixed>            $message title, body, badge, data
     * @return array<string, array<string, mixed>> By token
     */
    private static function pushChunk(array $tokens, array $items, array $message): array
    {
        try {
            $answer = self::request('POST', '/v1/push', ['tokens' => $items] + $message, (string)Config::get('push_api_key'));
        } catch (Error $e) {
            return array_fill_keys($tokens, self::failure('error', 0, $e->getMessage()));
        }
        if ($answer['status'] !== 200) {
            $error = (string)($answer['data']['error'] ?? "HTTP {$answer['status']}");
            Logger::warn("Push service refused the notification: HTTP {$answer['status']} - $error");
            return array_fill_keys($tokens, self::failure('error', $answer['status'], "Push service: $error"));
        }

        $results = [];
        foreach ($tokens as $token) {
            $results[$token] = self::result($answer['data']['results'][$token] ?? null);
        }
        return $results;
    }

    /**
     * Result of a device from the answer of the relay.
     *
     * @param mixed $result {status, reason?} of the relay
     * @return array<string, mixed>
     */
    private static function result(mixed $result): array
    {
        $status = is_array($result) && is_string($result['status'] ?? null) ? $result['status'] : 'error';
        if ($status === 'sent') {
            return ['success' => true, 'http_code' => 200, 'status' => 'sent', 'response' => ''];
        }
        $reason = is_array($result) ? (string)($result['reason'] ?? $status) : 'No result from the push service';
        Logger::warn("Push notification not sent: $status ($reason)");
        return self::failure($status, self::HTTP_CODES[$status] ?? 502, $reason);
    }

    /**
     * Result of a device whose notification was not sent.
     *
     * @param string $status   Result of the relay (error when it was not reached)
     * @param int    $httpCode HTTP status (0: no answer)
     * @param string $error    Why
     * @return array<string, mixed>
     */
    private static function failure(string $status, int $httpCode, string $error): array
    {
        return ['success' => false, 'http_code' => $httpCode, 'status' => $status, 'response' => '', 'error' => $error];
    }

    /**
     * The key of an answer of the relay.
     *
     * @param array<mixed> $data Answer of the relay
     * @return array<string, mixed> api_key, key_id, limits
     * @throws Error If it has no valid key (502)
     */
    private static function newKey(array $data): array
    {
        $key = (string)($data['api_key'] ?? '');
        if (!preg_match('/^cpk_[0-9a-f]{16}_[0-9a-f]{64}$/', $key)) {
            throw new ApiError("Unexpected answer of the push service", 502, 'push_unexpected_answer');
        }
        return ['api_key' => $key, 'key_id' => (string)($data['key_id'] ?? ''), 'limits' => $data['limits'] ?? null];
    }

    /**
     * Check the status of an answer of the relay.
     *
     * @param array{status: int, data: array<mixed>} $answer   The answer
     * @param int                                     $expected The status expected
     * @param string                                  $what     The request, for the message
     * @return void
     * @throws Error If the status is not the one expected: 429 for a rate limit, else 502
     */
    private static function expect(array $answer, int $expected, string $what): void
    {
        if ($answer['status'] !== $expected) {
            $error = (string)($answer['data']['error'] ?? "HTTP {$answer['status']}");
            throw $answer['status'] === 429
                ? new ApiError("Push service $what refused: $error", 429, 'push_rate_limited')
                : new ApiError("Push service $what refused: $error", 502, 'push_refused', ['cause' => $error]);
        }
    }

    /**
     * Send a request to the relay.
     *
     * @param non-empty-string  $method HTTP method
     * @param string            $path   Path (/v1/...)
     * @param array<mixed>|null $body   JSON body
     * @param string|null       $apiKey API key (Bearer)
     * @param int               $timeout Seconds before the request is given up
     * @return array{status: int, data: array<mixed>} HTTP status and JSON answer
     * @throws Error If the relay cannot be reached (502)
     */
    private static function request(string $method, string $path, ?array $body = null, ?string $apiKey = null, int $timeout = 30): array
    {
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($apiKey !== null) {
            $headers[] = "Authorization: Bearer $apiKey";
        }
        $curl = curl_init(self::url() . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ]);
        if ($body !== null) {
            // Data that is not valid UTF-8 (label of a bank) must not empty the request (the
            // title and the text are already made valid by mb_substr())
            curl_setopt($curl, CURLOPT_POSTFIELDS, (string)json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $response = curl_exec($curl);
        if (!is_string($response)) {
            $error = curl_error($curl);
            Logger::error("Push service unreachable: $error");
            throw new ApiError("Push service unreachable: $error", 502, 'push_unreachable', ['cause' => $error]);
        }
        $data = json_decode($response, true);
        return ['status' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE), 'data' => is_array($data) ? $data : []];
    }
}
