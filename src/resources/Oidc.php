<?php

/**
 * Oidc.php
 *
 * Single sign-on login through OpenID Connect (Authelia, Keycloak, any provider with
 * discovery): opt-in, disabled while the 3 settings (oidc_issuer, oidc_client_id,
 * oidc_client_secret) are not all set or the migration 2026-12-26_oidc_login is not
 * applied. Authorization code flow with PKCE, driven by Carbure\Lib\Oidc (protocol, no
 * database).
 *
 * The identity of the provider (issuer + subject of the id_token, the stable id the
 * provider gives) logs in only the user it is linked to (table user_oidc): a user links
 * it from his profile, after giving his password (and the code of his authenticator app
 * when his second factor is enabled), and is warned by email/push. No account creation,
 * never a match on a name or an email the provider lets users change. The Carbure second
 * factor is still asked after the provider unless the administrator trusts the one of
 * the provider (setting oidc_skip_mfa).
 *
 * Two short-lived signed tokens (Carbure\Lib\SignedToken), carried by cookies
 * (Carbure\Lib\LoginCookie) instead of the database: the state (10 minutes, SameSite=Lax:
 * the return from the provider is a cross-site navigation) and, once the provider
 * answered, a ticket (60 seconds, SameSite=Strict, works once) that the portal exchanges
 * for the session with a plain POST (no secret in the URL the browser was redirected to).
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Resources;

use Carbure\Lib\ApiError;
use Carbure\Lib\ApiRoute;
use Carbure\Lib\Base64Url;
use Carbure\Lib\Config;
use Carbure\Lib\Db;
use Carbure\Lib\Jwt;
use Carbure\Lib\LoginCookie;
use Carbure\Lib\Logger;
use Carbure\Lib\Oidc as OidcProtocol;
use Carbure\Lib\SignedToken;
use Error;
use Throwable;

final class Oidc {

    /** Cookie of the state of the authorization request (path: the login routes) */
    public const STATE_COOKIE = 'carbure_oidc_state';

    /** Cookie of the ticket given to the portal once the provider answered */
    public const TICKET_COOKIE = 'carbure_oidc_ticket';

    /** Purpose (SignedToken) of the state cookie */
    public const STATE_PURPOSE = 'oidc-state';

    /** Purpose (SignedToken) of the ticket cookie */
    public const TICKET_PURPOSE = 'oidc-ticket';

    /** Lifetime of the state (seconds): the user has 10 minutes to log in at the provider */
    private const STATE_LIFETIME = 600;

    /** Lifetime of the ticket (seconds): the portal exchanges it for the session at once */
    private const TICKET_LIFETIME = 60;

    /** Reason given to the portal (?reason=) for each HTTP code of a failure of the callback */
    private const REASONS = [404 => 'unknown_user', 409 => 'already_linked', 423 => 'locked'];

    /** Whether the table user_oidc exists (cached for the request) */
    private static ?bool $available = null;

    /**
     * Whether single sign-on is configured: the issuer, the client id and the client
     * secret are all set, and the migration 2026-12-26_oidc_login is applied.
     *
     * @return bool
     */
    public static function enabled(): bool
    {
        return Config::has('oidc_issuer') && Config::has('oidc_client_id') && Config::has('oidc_client_secret') && self::available();
    }

    /**
     * Whether the administrator trusts the second factor of the provider: the Carbure one
     * is then not asked after a single sign-on (setting oidc_skip_mfa, off by default).
     *
     * @return bool
     */
    public static function skipMfa(): bool
    {
        return Config::has('oidc_skip_mfa') && filter_var(Config::get('oidc_skip_mfa'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Authorization endpoint: sends the browser to the provider. The state of the
     * request (state, nonce, PKCE verifier) is kept in a signed cookie, read back by the
     * callback.
     *
     * @return string The URL redirected to (body ignored by the browser, kept for tests)
     * @throws ApiError If single sign-on is not configured (404)
     */
    #[ApiRoute('/user/login/oidc', method: 'GET', public: true, raw: true)]
    public static function login(): string
    {
        self::requireEnabled();
        $authorization = self::authorizationRequest();
        LoginCookie::send(self::STATE_COOKIE, $authorization['token'], self::STATE_LIFETIME, null, 'Lax');
        http_response_code(302);
        header('Location: ' . $authorization['url']);
        return $authorization['url'];
    }

    /**
     * Link the account of the provider to the authenticated user: once he confirmed his
     * password (and the code of his authenticator app when his second factor is
     * enabled), the portal sends the browser to the returned URL; the callback links the
     * identity the provider gives back and warns the user by email/push.
     *
     * @param string|null $password The password of the user
     * @param string|null $code     The code of his authenticator app (second factor enabled)
     * @return array{url: string} The URL of the provider to send the browser to
     * @throws Error If single sign-on is not configured (404), or the password or the code
     *               is missing or wrong (400, 403; 423 once the account gets locked)
     */
    #[ApiRoute('/user/login/oidc/link', method: 'POST', changes: [], self: true)]
    public static function link(?string $password = null, ?string $code = null): array
    {
        self::requireEnabled();
        $user = User::reauthenticate($password, $code);
        $authorization = self::authorizationRequest((int)$user['id']);
        LoginCookie::send(self::STATE_COOKIE, $authorization['token'], self::STATE_LIFETIME, null, 'Lax');
        return ['url' => $authorization['url']];
    }

    /**
     * Single sign-on of the authenticated user, for his profile.
     *
     * @return array{enabled: bool, linked: bool, linked_at: string|null} enabled (configured
     *               by the administrator), linked (an account of the provider is linked) and when
     */
    #[ApiRoute('/user/oidc', method: 'GET')]
    public static function status(): array
    {
        if (!self::enabled()) {
            return ['enabled' => false, 'linked' => false, 'linked_at' => null];
        }
        $row = Db::queryOne("SELECT linked_at FROM user_oidc WHERE user_id = ? AND issuer = ?", "is",
            Jwt::getUserIdFromToken(), self::issuer());
        return ['enabled' => true, 'linked' => $row !== null, 'linked_at' => $row === null ? null : (string)$row['linked_at']];
    }

    /**
     * Unlink the account of the provider from the authenticated user: the single sign-on
     * no longer logs him in.
     *
     * @return array{linked: bool} linked (false)
     */
    #[ApiRoute('/user/oidc', method: 'DELETE', changes: [], self: true)]
    public static function unlink(): array
    {
        $userId = Jwt::getUserIdFromToken();
        if (self::available()) {
            Db::execute("DELETE FROM user_oidc WHERE user_id = ?", "i", $userId);
            Logger::warn("Single sign-on account unlinked by user $userId");
        }
        return ['linked' => false];
    }

    /**
     * Return of the provider: checks the state against the cookie (constant time),
     * exchanges the code and validates the id_token. Then, for a link started from the
     * profile, links its identity to that user (?oidc=linked); for a login, finds the
     * user it is linked to and gives a ticket cookie that the portal exchanges for the
     * session (?oidc=ok). Every failure redirects to the portal with ?oidc=error (a login)
     * or ?oidc=link_error (a link) and &reason=<denied|unknown_user|already_linked|locked|
     * failed> (the real cause is logged, never the code, the tokens nor the secret).
     *
     * @param string|array<mixed>|null $code              The authorization code
     * @param string|array<mixed>|null $state             The state, given back by the provider
     * @param string|array<mixed>|null $error              The provider refused the request (access_denied...)
     * @param string|array<mixed>|null $error_description Why (not shown, only logged)
     * @param string|array<mixed>|null ...$other          Other parameters some providers add (iss, session_state...), ignored
     * @return string Empty body, 302 to the portal
     */
    #[ApiRoute('/user/login/oidc/callback', method: 'GET', public: true, raw: true)]
    public static function callback(string|array|null $code = null, string|array|null $state = null,
        string|array|null $error = null, string|array|null $error_description = null, string|array|null ...$other): string
    {
        $claims = self::readState();
        $failure = isset($claims['link']) ? 'link_error' : 'error';
        if ($error !== null) {
            Logger::warn("Single sign-on login refused by the provider: " . self::loggable($error) . " (" . self::loggable($error_description) . ")");
            return self::redirect($failure, 'denied');
        }
        if ($claims === null || !is_string($state) || !hash_equals((string)$claims['state'], $state)) {
            Logger::warn("Single sign-on login refused: invalid or missing state");
            return self::redirect($failure, 'failed');
        }

        try {
            $identity = self::authenticate(is_string($code) ? $code : null, $claims);
            return isset($claims['link']) ? self::linkIdentity((int)$claims['link'], $identity) : self::giveTicket($identity);
        } catch (Throwable $e) {
            Logger::warn("Single sign-on login failed: " . $e->getMessage());
            return self::redirect($failure, self::REASONS[$e->getCode()] ?? 'failed');
        }
    }

    /**
     * Second step asked by the portal once the provider redirected back (?oidc=ok): the
     * ticket cookie (works once) for the session, as User::openSession(); or, when the
     * Carbure second factor is asked (see skipMfa()), its challenge, answered with POST
     * /user/login/mfa as after a password.
     *
     * @return array<string, mixed> The session (exp, sub, iat, cookie: true), or the challenge of
     *               the second factor (mfa, mfa_token, exp...); with the username
     * @throws ApiError If the ticket is missing, expired or already used (401), or the account is locked (423)
     */
    #[ApiRoute('/user/login/oidc', method: 'POST', public: true, changes: [])]
    public static function session(): array
    {
        $token = (string)($_COOKIE[self::TICKET_COOKIE] ?? '');
        LoginCookie::clear(self::TICKET_COOKIE);
        $claims = $token === '' || !self::available() ? null : SignedToken::consume(self::TICKET_PURPOSE, $token);
        $user = isset($claims['sub']) ? Db::queryOne("SELECT * FROM users WHERE id = ?", "i", (int)$claims['sub']) : null;
        if (!$user) {
            throw new ApiError("Single sign-on login expired: log in again", 401, 'oidc_ticket_invalid');
        }
        User::checkNotLocked($user);
        $challenge = self::skipMfa() ? null : Mfa::loginStep($user, null, true);
        return $challenge === null ? User::openSession($user) : $challenge + ['username' => (string)$user['username']];
    }

    /**
     * New authorization request: random state, nonce and PKCE verifier, kept in a signed
     * token (not yet in a cookie: the route sets it, tests inject it directly into
     * $_COOKIE to simulate the browser).
     *
     * @param int|null $linkUserId The user who links the account of the provider (null: a login)
     * @return array{url: string, token: string} The URL of the provider, and the signed state token
     */
    public static function authorizationRequest(?int $linkUserId = null): array
    {
        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = Base64Url::encode(random_bytes(64));
        $challenge = Base64Url::encode(hash('sha256', $verifier, true));
        $claims = compact('state', 'nonce', 'verifier') + ($linkUserId === null ? [] : ['link' => $linkUserId]);
        $token = SignedToken::create(self::STATE_PURPOSE, $claims, self::STATE_LIFETIME)['token'];

        $url = OidcProtocol::authorizationUrl(self::issuer(), (string)Config::get('oidc_client_id'),
            self::redirectUri(), $state, $nonce, $challenge);
        return ['url' => $url, 'token' => $token];
    }

    /**
     * Redirection URI given to the provider: the callback route, built from the public
     * address of the instance (never from the request).
     *
     * @return string
     */
    public static function redirectUri(): string
    {
        return OAuth::baseUrl() . '/api/user/login/oidc/callback';
    }

    /**
     * Whether the table of the linked accounts exists (migration 2026-12-26_oidc_login).
     *
     * @return bool
     */
    private static function available(): bool
    {
        if (self::$available === null) {
            $row = Db::queryOne("SELECT COUNT(*) AS found FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_oidc'", "");
            self::$available = (int)($row['found'] ?? 0) > 0;
        }
        return self::$available;
    }

    /**
     * Refuse while single sign-on is not configured.
     *
     * @return void
     * @throws ApiError If it is not (404)
     */
    private static function requireEnabled(): void
    {
        if (!self::enabled()) {
            throw new ApiError("Single sign-on is not configured", 404, 'oidc_disabled');
        }
    }

    /**
     * The configured issuer, without its trailing slash (as the discovery compares it).
     *
     * @return string
     */
    private static function issuer(): string
    {
        return rtrim((string)Config::get('oidc_issuer'), '/');
    }

    /**
     * The state of the request kept by the cookie set at the authorization endpoint,
     * cleared once read (used once).
     *
     * @return array<string, mixed>|null state, nonce, verifier (and link); null if missing or invalid
     */
    private static function readState(): ?array
    {
        $token = (string)($_COOKIE[self::STATE_COOKIE] ?? '');
        LoginCookie::clear(self::STATE_COOKIE, null, 'Lax');
        return $token === '' ? null : SignedToken::read(self::STATE_PURPOSE, $token);
    }

    /**
     * Exchange the code and validate the id_token: the identity it carries.
     *
     * @param string|null           $code   The authorization code
     * @param array<string, mixed> $state  state, nonce, verifier of the authorization request
     * @return array{issuer: string, subject: string} The identity at the provider (iss, sub)
     * @throws Error If the code is missing (400), the provider refuses or cannot be
     *               reached (502), or the id_token is invalid or has no subject (502)
     */
    private static function authenticate(?string $code, array $state): array
    {
        if ($code === null) {
            throw new Error("No authorization code", 400);
        }
        $issuer = self::issuer();
        $clientId = (string)Config::get('oidc_client_id');
        $tokens = OidcProtocol::exchangeCode($issuer, $clientId, (string)Config::get('oidc_client_secret'),
            self::redirectUri(), $code, (string)$state['verifier']);
        $claims = OidcProtocol::idTokenClaims((string)$tokens['id_token']);
        if ($claims === null || !OidcProtocol::validClaims($claims, $issuer, $clientId, (string)$state['nonce'])) {
            throw new Error("Invalid id_token", 502);
        }
        $subject = $claims['sub'] ?? null;
        if (!is_string($subject) || $subject === '' || strlen($subject) > 255) {
            throw new Error("Invalid subject in the id_token", 502);
        }
        return ['issuer' => $issuer, 'subject' => $subject];
    }

    /**
     * Login: the ticket cookie of the user the identity is linked to.
     *
     * @param array{issuer: string, subject: string} $identity The identity at the provider
     * @return string Empty body, 302 to the portal (?oidc=ok)
     * @throws Error If no user is linked to it (404), or his account is locked (423)
     */
    private static function giveTicket(array $identity): string
    {
        $user = Db::queryOne("SELECT u.* FROM user_oidc o JOIN users u ON u.id = o.user_id WHERE o.issuer = ? AND o.subject = ?",
            "ss", $identity['issuer'], $identity['subject']);
        if ($user === null) {
            throw new Error("No user linked to this single sign-on account", 404);
        }
        User::checkNotLocked($user);
        $ticket = SignedToken::create(self::TICKET_PURPOSE, ['sub' => (int)$user['id']], self::TICKET_LIFETIME);
        LoginCookie::send(self::TICKET_COOKIE, $ticket['token'], self::TICKET_LIFETIME);
        return self::redirect('ok');
    }

    /**
     * Link: the identity to the user who started the link from his profile (replacing
     * the one he linked before), then warn him by email/push.
     *
     * @param int                                    $userId   The user
     * @param array{issuer: string, subject: string} $identity The identity at the provider
     * @return string Empty body, 302 to the portal (?oidc=linked)
     * @throws Error If the identity is linked to another user (409), or the user no longer exists (404)
     */
    private static function linkIdentity(int $userId, array $identity): string
    {
        $owner = Db::queryOne("SELECT user_id FROM user_oidc WHERE issuer = ? AND subject = ?", "ss", $identity['issuer'], $identity['subject']);
        if ($owner !== null && (int)$owner['user_id'] !== $userId) {
            throw new Error("Single sign-on account already linked to user {$owner['user_id']}", 409);
        }
        if (!Db::queryOne("SELECT id FROM users WHERE id = ?", "i", $userId)) {
            throw new Error("User $userId not found", 404);
        }
        Db::execute("DELETE FROM user_oidc WHERE user_id = ? AND issuer = ?", "is", $userId, $identity['issuer']);
        Db::execute("INSERT INTO user_oidc (issuer, subject, user_id, linked_at) VALUES (?, ?, ?, NOW())",
            "ssi", $identity['issuer'], $identity['subject'], $userId);
        Logger::warn("Single sign-on account linked by user $userId");
        Notification::security($userId, 'oidc_linked_body');
        return self::redirect('linked');
    }

    /**
     * A value given by the provider, safe to write in a log line (Logger::inline()).
     *
     * @param string|array<mixed>|null $value The value
     * @return string
     */
    private static function loggable(string|array|null $value): string
    {
        return is_string($value) ? Logger::inline($value) : 'unknown';
    }

    /**
     * Redirect the browser to the portal.
     *
     * @param string      $status ok, linked, error or link_error
     * @param string|null $reason The reason of a failure (denied, unknown_user, already_linked, locked, failed)
     * @return string The URL redirected to (body ignored by the browser, kept for tests)
     */
    private static function redirect(string $status, ?string $reason = null): string
    {
        $query = ['oidc' => $status];
        if ($reason !== null) {
            $query['reason'] = $reason;
        }
        $url = OAuth::baseUrl() . '/portal/?' . http_build_query($query);
        http_response_code(302);
        header("Location: $url");
        return $url;
    }
}
