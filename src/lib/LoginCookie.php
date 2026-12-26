<?php

/**
 * LoginCookie.php
 *
 * Cookies of the login routes (trusted browser, browser of a login, steps of a single
 * sign-on): HttpOnly (out of reach of the scripts of the portal), Secure over HTTPS, and
 * sent only to the login routes of the API.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Carbure\Resources\TrustedBrowser;

final class LoginCookie {

    /**
     * Send a cookie.
     *
     * @param string $name     The name
     * @param string $value    The value
     * @param int    $lifetime Its lifetime (seconds)
     * @param string|null    $path     Its path (TrustedBrowser::cookiePath() by default: the login routes)
     * @param 'Strict'|'Lax' $sameSite Strict, or Lax for a cookie that must come back with a
     *                                 navigation from another site (return of a single sign-on)
     * @return void
     */
    public static function send(string $name, string $value, int $lifetime, ?string $path = null, string $sameSite = 'Strict'): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie($name, $value, [
            'expires' => time() + $lifetime,
            'path' => $path ?? TrustedBrowser::cookiePath(),
            'secure' => TrustedBrowser::isHttps(),
            'httponly' => true,
            'samesite' => $sameSite,
        ]);
    }

    /**
     * Remove a cookie from the browser (same path and SameSite as when it was sent).
     *
     * @param string      $name     The name
     * @param string|null    $path     Its path (TrustedBrowser::cookiePath() by default)
     * @param 'Strict'|'Lax' $sameSite Strict or Lax
     * @return void
     */
    public static function clear(string $name, ?string $path = null, string $sameSite = 'Strict'): void
    {
        self::send($name, '', -86400, $path, $sameSite);
    }
}
