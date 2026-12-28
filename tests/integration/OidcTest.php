<?php

use Carbure\Lib\Config;
use Carbure\Lib\Db;
use Carbure\Lib\SignedToken;
use Carbure\Lib\Totp;
use Carbure\Resources\Mfa;
use Carbure\Resources\Oidc;
use Carbure\Resources\System;

class OidcTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SERVER['HTTP_HOST'] = 'carbure.example.com';
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        FakeOidc::start();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HOST'], $_SERVER['HTTP_X_FORWARDED_PROTO'], $_SERVER['HTTP_AUTHORIZATION'],
            $_COOKIE[Oidc::STATE_COOKIE], $_COOKIE[Oidc::TICKET_COOKIE]);
        Config::set('oidc_issuer', '');
        Config::set('oidc_client_id', '');
        Config::set('oidc_client_secret', '');
        Config::set('oidc_skip_mfa', '');
        Config::set('mfa_required', '');
        FakeSmtpServer::unconfigure();
        parent::tearDown();
    }

    /**
     * Starts an authorization request as the route would (a login, or a link for a
     * user), injects the state cookie (setcookie() does not populate $_COOKIE in the
     * same request) and returns the state and nonce sent to the provider.
     */
    private function startAuthorization(?int $linkUserId = null): array
    {
        $authorization = Oidc::authorizationRequest($linkUserId);
        $_COOKIE[Oidc::STATE_COOKIE] = $authorization['token'];
        parse_str((string)parse_url($authorization['url'], PHP_URL_QUERY), $query);
        return $query;
    }

    private function queryOf(string $location): array
    {
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);
        return $query;
    }

    /**
     * The provider answers the authorization request with these claims: the URL the
     * callback redirects to, as a query array.
     */
    private function callbackWith(array $query, array $claims): array
    {
        $code = FakeOidc::codeFor($claims + ['nonce' => $query['nonce']]);
        return $this->queryOf(Oidc::callback($code, $query['state']));
    }

    /**
     * Link the identity <sub> of the fake provider to a user, as the profile does.
     */
    private function link(int $userId, string $subject): void
    {
        Db::execute("INSERT INTO user_oidc (issuer, subject, user_id, linked_at) VALUES (?, ?, ?, NOW())",
            "ssi", FakeOidc::url(), $subject, $userId);
    }

    private function linkedSubject(int $userId): ?string
    {
        $row = Db::queryOne("SELECT subject FROM user_oidc WHERE user_id = ?", "i", $userId);
        return $row === null ? null : (string)$row['subject'];
    }

    /**
     * A valid ticket cookie for the given user, as the callback would set it (built
     * directly with SignedToken::create(): LoginCookie::send() does not reach $_COOKIE
     * in the same process).
     */
    private function putTicket(int $userId, int $lifetime = 60): string
    {
        return $_COOKIE[Oidc::TICKET_COOKIE] = SignedToken::create(Oidc::TICKET_PURPOSE, ['sub' => $userId], $lifetime)['token'];
    }

    /**
     * Register an authenticator for a user, as the profile does; returns its secret.
     */
    private function enrollMfa(int $userId): string
    {
        $this->loginAs($userId);
        $secret = Mfa::setup()['secret'];
        Mfa::enable(Totp::code($secret, time()));
        Db::execute("UPDATE user_mfa SET last_step = NULL WHERE user_id = ?", "i", $userId);
        return $secret;
    }

    public function testDisabledByDefault()
    {
        Config::set('oidc_issuer', '');
        $this->assertFalse(Oidc::enabled());
        $this->assertNotContains('oidc', System::loginMethods());
        $this->expectExceptionCode(404);
        Oidc::login();
    }

    public function testHealthAdvertisesTheMethodOnceConfigured()
    {
        $this->assertContains('oidc', System::loginMethods());
        $this->assertContains('oidc', System::health()['login_methods']);
    }

    public function testPlainHttpIssuerOutsideTheLoopbackIsRefused()
    {
        Config::set('oidc_issuer', 'http://auth.example.com');
        $this->expectExceptionCode(502);
        Oidc::authorizationRequest();
    }

    public function testPlainHttpEndpointInTheDiscoveryIsRefused()
    {
        FakeOidc::mode('insecure_endpoint');
        $this->expectExceptionCode(502);
        Oidc::authorizationRequest();
    }

    public function testLoginOfTheLinkedUser()
    {
        $this->link(self::USER, 'subject-of-user');
        $location = $this->callbackWith($this->startAuthorization(), ['sub' => 'subject-of-user']);
        $this->assertSame(['oidc' => 'ok'], $location);
    }

    public function testANameOrAnEmailMatchingAUserIsNotEnough()
    {
        // The provider lets its users choose their name: never a key to a Carbure account
        $location = $this->callbackWith($this->startAuthorization(),
            ['sub' => 'attacker', 'preferred_username' => 'admin', 'email' => 'admin@example.com', 'email_verified' => true]);
        $this->assertSame(['oidc' => 'error', 'reason' => 'unknown_user'], $location);
    }

    public function testTheSameSubjectOfAnotherIssuerIsNotLinked()
    {
        Db::execute("INSERT INTO user_oidc (issuer, subject, user_id, linked_at) VALUES ('https://other.example.com', 'same', ?, NOW())",
            "i", self::USER);
        $location = $this->callbackWith($this->startAuthorization(), ['sub' => 'same']);
        $this->assertSame(['oidc' => 'error', 'reason' => 'unknown_user'], $location);
    }

    public function testIdTokenWithoutSubjectFails()
    {
        $query = $this->startAuthorization();
        $code = FakeOidc::codeFor(['nonce' => $query['nonce']]);
        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'], $this->queryOf(Oidc::callback($code, $query['state'])));
    }

    public function testLinkFromTheProfile()
    {
        FakeSmtpServer::start();
        $location = $this->callbackWith($this->startAuthorization(self::USER), ['sub' => 'subject-of-user']);
        $this->assertSame(['oidc' => 'linked'], $location);
        $this->assertSame('subject-of-user', $this->linkedSubject(self::USER));

        // The user is warned, whatever his notification preferences
        $messages = FakeSmtpServer::messages();
        $this->assertCount(1, $messages);
        $this->assertSame(['user@example.com'], $messages[0]['to']);
        $this->assertStringContainsString('single sign-on (SSO) account was linked', quoted_printable_decode($messages[0]["data"]));

        // The identity now logs him in
        $this->assertSame(['oidc' => 'ok'], $this->callbackWith($this->startAuthorization(), ['sub' => 'subject-of-user']));
    }

    public function testLinkAgainReplacesThePreviousIdentity()
    {
        $this->link(self::USER, 'old');
        $this->callbackWith($this->startAuthorization(self::USER), ['sub' => 'new']);
        $this->assertSame('new', $this->linkedSubject(self::USER));
    }

    public function testAnIdentityLinkedToAnotherUserIsNotTaken()
    {
        $this->link(self::ADMIN, 'subject-of-admin');
        $location = $this->callbackWith($this->startAuthorization(self::USER), ['sub' => 'subject-of-admin']);
        $this->assertSame(['oidc' => 'link_error', 'reason' => 'already_linked'], $location);
        $this->assertNull($this->linkedSubject(self::USER));
    }

    public function testLinkAsksThePassword()
    {
        $this->loginAs(self::USER);
        foreach ([[null, 400, 'password_required'], ['wrong', 403, 'current_password_invalid']] as [$password, $status, $code]) {
            try {
                Oidc::link($password);
                $this->fail('Link without the right password');
            } catch (\Carbure\Lib\ApiError $e) {
                $this->assertSame($status, $e->getCode());
                $this->assertSame($code, $e->getErrorCode());
            }
        }
        $this->assertStringStartsWith(FakeOidc::url() . '/authorize?', Oidc::link('userpass')['url']);
    }

    public function testLinkAsksTheCodeOfTheAuthenticatorWhenEnabled()
    {
        $secret = $this->enrollMfa(self::USER);
        try {
            Oidc::link('userpass');
            $this->fail('Link without the code');
        } catch (\Carbure\Lib\ApiError $e) {
            $this->assertSame('mfa_code_required', $e->getErrorCode());
        }
        try {
            Oidc::link('userpass', '000000');
            $this->fail('Link with a wrong code');
        } catch (\Carbure\Lib\ApiError $e) {
            $this->assertSame('mfa_code_invalid', $e->getErrorCode());
        }
        $this->assertArrayHasKey('url', Oidc::link('userpass', Totp::code($secret, time())));
    }

    public function testStatusAndUnlink()
    {
        $this->loginAs(self::USER);
        $this->assertSame(['enabled' => true, 'linked' => false, 'linked_at' => null], Oidc::status());
        $this->link(self::USER, 'subject-of-user');
        $this->assertTrue(Oidc::status()['linked']);

        $this->assertSame(['linked' => false], Oidc::unlink());
        $this->assertFalse(Oidc::status()['linked']);
        $this->assertSame(['oidc' => 'error', 'reason' => 'unknown_user'],
            $this->callbackWith($this->startAuthorization(), ['sub' => 'subject-of-user']));
    }

    public function testLinkDroppedWithTheUser()
    {
        $this->link(self::USER, 'subject-of-user');
        Db::execute("DELETE FROM users WHERE id = ?", "i", self::USER);
        $this->assertNull($this->linkedSubject(self::USER));
    }

    public function testWrongOrMissingState()
    {
        $query = $this->startAuthorization();
        $code = FakeOidc::codeFor(['sub' => 'subject-of-user', 'nonce' => $query['nonce']]);

        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'], $this->queryOf(Oidc::callback($code, 'not-the-state')));

        unset($_COOKIE[Oidc::STATE_COOKIE]);
        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'], $this->queryOf(Oidc::callback($code, $query['state'])));
    }

    public function testProviderRefused()
    {
        $query = $this->startAuthorization();
        $this->assertSame(['oidc' => 'error', 'reason' => 'denied'],
            $this->queryOf(Oidc::callback(null, $query['state'], 'access_denied', "forged\r\n[ERROR] line")));
    }

    public function testTokenEndpointError()
    {
        $query = $this->startAuthorization();
        FakeOidc::mode('token_error');
        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'],
            $this->queryOf(Oidc::callback('whatever', $query['state'])));
    }

    public function testTokenEndpointUnreachable()
    {
        $query = $this->startAuthorization();
        FakeOidc::mode('token_down');
        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'],
            $this->queryOf(Oidc::callback('whatever', $query['state'])));
    }

    public function testDiscoveryIssuerMismatch()
    {
        FakeOidc::mode('issuer_mismatch');
        $this->expectExceptionCode(502);
        Oidc::authorizationRequest();
    }

    public function testLockedAccount()
    {
        $this->link(self::USER, 'subject-of-user');
        Db::execute("UPDATE users SET locked_until = NOW() + INTERVAL 1 HOUR WHERE id = ?", "i", self::USER);
        $this->assertSame(['oidc' => 'error', 'reason' => 'locked'],
            $this->callbackWith($this->startAuthorization(), ['sub' => 'subject-of-user']));
    }

    public function testWrongNonceOrExpiredIdToken()
    {
        $this->link(self::USER, 'subject-of-user');
        $query = $this->startAuthorization();
        $code = FakeOidc::codeFor(['sub' => 'subject-of-user', 'nonce' => 'wrong-nonce']);
        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'], $this->queryOf(Oidc::callback($code, $query['state'])));

        $location = $this->callbackWith($this->startAuthorization(), ['sub' => 'subject-of-user', 'exp' => time() - 10]);
        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'], $location);
    }

    public function testSessionExchangesTheTicketForASession()
    {
        $this->putTicket(self::USER);
        $session = Oidc::session();
        $this->assertSame('user', $session['username']);
        $this->assertSame(self::USER, $session['sub']);
        $this->assertTrue($session['cookie']);
    }

    public function testTicketWorksOnce()
    {
        $ticket = $this->putTicket(self::USER);
        Oidc::session();
        // Replayed (stolen before the browser dropped it): refused
        $_COOKIE[Oidc::TICKET_COOKIE] = $ticket;
        $this->expectExceptionCode(401);
        Oidc::session();
    }

    public function testTicketMissing()
    {
        $this->expectExceptionCode(401);
        Oidc::session();
    }

    public function testTicketForADeletedUserIsRefused()
    {
        $this->putTicket(999999);
        $this->expectExceptionCode(401);
        Oidc::session();
    }

    public function testTicketCannotBeUsedAsAStateAndViceVersa()
    {
        // A valid, unused state token
        $state = Oidc::authorizationRequest();
        $ticket = SignedToken::create(Oidc::TICKET_PURPOSE, ['sub' => self::USER], 60)['token'];

        // The ticket is not accepted as the state cookie: wrong purpose, read() returns null
        $_COOKIE[Oidc::STATE_COOKIE] = $ticket;
        $this->assertSame(['oidc' => 'error', 'reason' => 'failed'], $this->queryOf(Oidc::callback('whatever', 'any-state')));

        // The state token is not accepted as the ticket cookie
        $_COOKIE[Oidc::TICKET_COOKIE] = $state['token'];
        $this->expectExceptionCode(401);
        Oidc::session();
    }

    public function testTheCarbureSecondFactorIsAskedAfterTheProvider()
    {
        $this->enrollMfa(self::USER);
        unset($_SERVER['HTTP_AUTHORIZATION']);
        $this->putTicket(self::USER);
        $challenge = Oidc::session();
        $this->assertSame('verify', $challenge['mfa']);
        $this->assertSame('user', $challenge['username']);
        $this->assertArrayNotHasKey('cookie', $challenge);
    }

    public function testMfaRequiredAsksToEnrollAfterTheProvider()
    {
        Config::set('mfa_required', '1');
        $this->putTicket(self::USER);
        $this->assertSame('enroll', Oidc::session()['mfa']);
    }

    public function testTheAdministratorCanTrustTheSecondFactorOfTheProvider()
    {
        Config::set('mfa_required', '1');
        Config::set('oidc_skip_mfa', 'true');
        $this->putTicket(self::USER);
        $session = Oidc::session();
        $this->assertTrue($session['cookie']);
        $this->assertArrayNotHasKey('mfa', $session);
    }
}
