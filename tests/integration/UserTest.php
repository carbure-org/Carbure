<?php

use Carbure\Lib\ApiError;
use Carbure\Lib\Config;
use Carbure\Lib\Db;
use Carbure\Lib\Jwt;
use Carbure\Resources\Device;
use Carbure\Resources\User;

class UserTest extends DatabaseTestCase
{
    public function testLogin()
    {
        $token = User::login('admin', 'adminpass');

        $payload = Jwt::parseJwt($token['token']);
        $this->assertSame(self::ADMIN, $payload === false ? null : $payload->sub);
    }

    public function testLoginRecordsTheDate()
    {
        $this->loginAs(self::ADMIN);
        $this->assertNull(array_column(User::get(), 'last_login', 'username')['user']);
        User::login('user', 'userpass');
        $this->assertNotNull(array_column(User::get(), 'last_login', 'username')['user']);
    }

    public function testLockedAfterFiveFailures()
    {
        for ($i = 1; $i <= 5; $i++) {
            try {
                User::login('user', 'wrong');
                $this->fail('Accepted a wrong password');
            } catch (Error $e) {
                // The fifth failure locks the account and says so
                $this->assertSame($i < 5 ? 401 : 423, $e->getCode());
            }
        }

        // Locked: even the right password is refused
        try {
            User::login('user', 'userpass');
            $this->fail('Logged in while locked');
        } catch (ApiError $e) {
            $this->assertSame(423, $e->getCode());
            // The date of the end of the lock, for the translation of the portal
            $this->assertSame('account_locked_until', $e->getErrorCode());
            $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $e->getParams()['until']);
            $this->assertStringContainsString('until ' . $e->getParams()['until'], $e->getMessage());
        }
        $this->loginAs(self::ADMIN);
        $this->assertNotNull(array_column(User::get(), 'locked_until', 'username')['user']);

        // A user cannot unlock, an administrator can
        $this->loginAs(self::USER);
        $this->assertAdminOnly(['POST /user/unlock']);
        $this->loginAs(self::ADMIN);
        $this->assertTrue(User::unlock(self::USER));
        $this->assertArrayHasKey('token', User::login('user', 'userpass'));
    }

    public function testSuccessResetsTheFailures()
    {
        foreach ([1, 2, 3, 4] as $i) {
            try {
                User::login('user', 'wrong');
            } catch (Error $e) {
                // Expected
            }
        }
        User::login('user', 'userpass');
        // 4 more failures do not lock: the counter was reset
        foreach ([1, 2, 3, 4] as $i) {
            try {
                User::login('user', 'wrong');
            } catch (Error $e) {
                $this->assertSame(401, $e->getCode());
            }
        }
        $this->assertArrayHasKey('token', User::login('user', 'userpass'));
    }

    public function testExpiredLock()
    {
        Db::query("UPDATE users SET locked_until = NOW() - INTERVAL 1 MINUTE WHERE id = 2");
        $this->assertArrayHasKey('token', User::login('user', 'userpass'));
    }

    public function testLoginRegistersTheDevice()
    {
        User::login('user', 'userpass', ['name' => 'iPad', 'token' => str_repeat('b', 64)]);
        User::login('user', 'userpass', ['name' => 'iPad Pro', 'token' => str_repeat('b', 64)]);

        $this->loginAs(self::USER);
        $devices = Device::getMine();
        $this->assertCount(1, $devices);
        $this->assertSame('iPad Pro', $devices[0]['name']);
    }

    public function testLoginWithWrongPassword()
    {
        $this->expectException(Error::class);
        $this->expectExceptionCode(401);
        User::login('admin', 'wrong');
    }

    public function testLoginWithUnknownUser()
    {
        $this->expectException(Error::class);
        $this->expectExceptionCode(401);
        User::login('nobody', 'adminpass');
    }

    public function testLegacyPasswordIsUpgraded()
    {
        User::login('legacy', 'legacypass');

        $hash = Db::queryOne("SELECT password FROM users WHERE id=3", "")['password'];
        $this->assertTrue(password_verify('legacypass', $hash));

        // Still works with the new hash, wrong password still rejected
        User::login('legacy', 'legacypass');
        $this->expectException(Error::class);
        User::login('legacy', 'wrong');
    }

    public function testLegacyPasswordWrong()
    {
        $this->expectException(Error::class);
        User::login('legacy', 'wrong');
    }

    public function testOutdatedHashIsRehashed()
    {
        Db::execute("UPDATE users SET password=? WHERE id=2", "s", password_hash('userpass', PASSWORD_BCRYPT, ['cost' => 4]));

        User::login('user', 'userpass');

        $hash = Db::queryOne("SELECT password FROM users WHERE id=2", "")['password'];
        $this->assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT));
    }

    public function testMe()
    {
        $this->loginAs(self::USER);
        $me = User::me();

        $this->assertSame('user', $me['username']);
        $this->assertSame('en', $me['language']);
        $this->assertArrayNotHasKey('password', $me);
    }

    public function testMeDeletedUser()
    {
        // The session of a user who no longer exists is closed
        $this->loginAs(99);
        $this->expectException(Error::class);
        $this->expectExceptionCode(401);
        User::me();
    }

    public function testAdminListsAllUsers()
    {
        $this->loginAs(self::ADMIN);
        $this->assertCount(3, User::get());
    }

    public function testUserOnlySeesHimself()
    {
        $this->loginAs(self::USER);
        $users = User::get();

        $this->assertCount(1, $users);
        $this->assertSame('user', $users[0]['username']);
    }

    public function testCreate()
    {
        $this->loginAs(self::ADMIN);
        $user = User::create('new', 'newpassword', 'new@example.com', 'New');

        $this->assertSame('new', $user['username']);
        $this->assertSame($user['id'], User::login('new', 'newpassword')['sub']);
    }

    public function testCreateDuplicateUsername()
    {
        $this->loginAs(self::ADMIN);
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Username already exists');
        User::create('user', 'x', 'other@example.com');
    }

    public function testCreateDuplicateEmail()
    {
        $this->loginAs(self::ADMIN);
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Email already exists');
        User::create('other', 'x', 'user@example.com');
    }

    public function testCreateRequiresAdmin()
    {
        $this->loginAs(self::USER);
        $this->assertAdminOnly(['POST /user']);
    }

    public function testDelete()
    {
        $this->loginAs(self::ADMIN);
        $this->assertTrue(User::delete(self::LEGACY));
        $this->assertCount(2, User::get());
    }

    public function testDeleteRequiresAdmin()
    {
        $this->loginAs(self::USER);
        $this->assertAdminOnly(['DELETE /user']);

        // Refused before the method is called: the user is still there
        try {
            $this->callRoute('DELETE', '/user', ['id' => self::LEGACY]);
            $this->fail('Deleted by a user');
        } catch (Error $e) {
            $this->assertSame(403, $e->getCode());
        }
        $this->loginAs(self::ADMIN);
        $this->assertCount(3, User::get());
    }

    public function testDeleteSelf()
    {
        $this->loginAs(self::ADMIN);
        $this->expectException(Error::class);
        $this->expectExceptionCode(400);
        User::delete(self::ADMIN);
    }

    public function testDeleteUnknown()
    {
        $this->loginAs(self::ADMIN);
        $this->expectException(Error::class);
        $this->expectExceptionCode(404);
        User::delete(99);
    }

    public function testDeleteOwnerOfTransactions()
    {
        Db::query("UPDATE bank_transaction SET user=3 WHERE uuid='u1'");
        $this->loginAs(self::ADMIN);

        $this->expectException(Error::class);
        $this->expectExceptionCode(409);
        User::delete(self::LEGACY);
    }

    public function testUpdateOwnProfile()
    {
        $this->loginAs(self::USER);
        $user = User::update(self::USER, 'ugo@example.com', 'Hugo', 'Utilisateur', 'newpassword', 'fr', current_password: 'userpass');

        $this->assertSame('ugo@example.com', $user['email']);
        $this->assertSame('Hugo', $user['firstname']);
        $this->assertSame('fr', $user['language']);
        User::login('user', 'newpassword');
    }

    public function testOwnPasswordOrEmailNeedsTheCurrentPassword()
    {
        $this->loginAs(self::USER);
        $email = User::me()['email'];

        // Missing: neither the password nor the email is changed
        foreach ([['password' => 'newpassword'], ['email' => 'other@example.com']] as $change) {
            try {
                User::update(self::USER, ...$change);
                $this->fail('The current password is required');
            } catch (ApiError $e) {
                $this->assertSame(400, $e->getCode());
                $this->assertSame('current_password_required', $e->getErrorCode());
            }
        }
        $this->assertSame($email, User::me()['email']);

        // Wrong: refused, and counted as a failed login
        try {
            User::update(self::USER, password: 'newpassword', current_password: 'wrong');
            $this->fail('The current password is wrong');
        } catch (ApiError $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame('current_password_invalid', $e->getErrorCode());
        }
        $this->assertSame(1, (int)Db::queryOne("SELECT failed_logins FROM users WHERE id = ?", "i", self::USER)['failed_logins']);
        User::login('user', 'userpass');

        // The other fields, and the same email sent again by the portal, do not need it
        $this->assertSame('Ugo', User::update(self::USER, $email, 'Ugo', password: '')['firstname']);

        // Given: the email is changed
        $this->assertSame('other@example.com', User::update(self::USER, 'other@example.com', current_password: 'userpass')['email']);
    }

    public function testTooManyWrongCurrentPasswordsLockTheAccount()
    {
        $this->loginAs(self::USER);
        for ($i = 1; $i < User::MAX_FAILED_LOGINS; $i++) {
            try {
                User::update(self::USER, password: 'newpassword', current_password: 'wrong');
            } catch (ApiError $e) {
                $this->assertSame('current_password_invalid', $e->getErrorCode());
            }
        }
        try {
            User::update(self::USER, password: 'newpassword', current_password: 'wrong');
            $this->fail('The account is locked');
        } catch (ApiError $e) {
            $this->assertSame(423, $e->getCode());
        }
        // Locked: even the right password is refused
        $this->expectExceptionCode(423);
        User::update(self::USER, password: 'newpassword', current_password: 'userpass');
    }

    public function testAnAdministratorChangesAnotherUserWithoutAnyCurrentPassword()
    {
        $this->loginAs(self::ADMIN);
        $user = User::update(self::USER, 'reset@example.com', password: 'reset-by-admin');

        $this->assertSame('reset@example.com', $user['email']);
        User::login('user', 'reset-by-admin');
    }

    public function testAPasswordHasEightCharactersAtLeast()
    {
        $this->loginAs(self::ADMIN);
        foreach ([fn() => User::create('short', '1234567', 'short@example.com'), fn() => User::update(self::USER, password: '1234567')] as $call) {
            try {
                $call();
                $this->fail('The password is too short');
            } catch (ApiError $e) {
                $this->assertSame(400, $e->getCode());
                $this->assertSame('password_too_short', $e->getErrorCode());
                $this->assertSame(['min' => 8], $e->getParams());
            }
        }
        $this->assertNull(Db::queryOne("SELECT id FROM users WHERE username = 'short'", ""));
        User::create('short', '12345678', 'short@example.com');
    }

    public function testTheme()
    {
        $this->loginAs(self::USER);
        // The system preference by default, returned with the profile
        $this->assertSame('system', User::me()['theme']);

        $this->assertSame('dark', User::update(self::USER, theme: 'dark')['theme']);
        $this->assertSame('dark', User::me()['theme']);
        // Another field updated alone keeps the theme
        $this->assertSame('dark', User::update(self::USER, firstname: 'Hugo')['theme']);

        try {
            User::update(self::USER, theme: 'pink');
            $this->fail('Accepted an unknown theme');
        } catch (Error $e) {
            $this->assertSame(400, $e->getCode());
        }
        $this->assertSame('dark', User::me()['theme']);
    }

    public function testThemeBeforeItsMigration()
    {
        // Instance updated without its migrations applied yet: no column users.theme
        Db::query("ALTER TABLE users DROP COLUMN theme");
        $this->resetThemeColumnCache();
        try {
            $this->loginAs(self::USER);
            // The profile still loads (and with it the banner of the migrations)
            $this->assertSame('system', User::me()['theme']);
            $this->assertSame('system', User::get()[0]['theme']);
            $this->assertSame('Hugo', User::update(self::USER, firstname: 'Hugo')['firstname']);

            try {
                User::update(self::USER, theme: 'dark');
                $this->fail('Saved a theme without its column');
            } catch (Error $e) {
                $this->assertSame(409, $e->getCode());
            }
        } finally {
            Db::query("ALTER TABLE users ADD COLUMN `theme` varchar(10) NOT NULL DEFAULT 'system' AFTER `language`");
            $this->resetThemeColumnCache();
        }
        $this->assertSame('system', User::me()['theme']);
    }

    /**
     * Forgets whether the column of the theme exists (checked once per request)
     */
    private function resetThemeColumnCache(): void
    {
        (new ReflectionProperty(User::class, 'themeColumn'))->setValue(null, null);
    }

    public function testAlertThreshold()
    {
        $this->loginAs(self::USER);

        $this->assertEquals(150.5, User::update(self::USER, null, null, null, null, null, '150.5')['alert_threshold']);
        $this->assertNull(User::update(self::USER, null, null, null, null, null, '')['alert_threshold']);
        $this->assertNull(User::update(self::USER, null, null, null, null, null, 0)['alert_threshold']);

        $this->expectException(Error::class);
        $this->expectExceptionCode(400);
        User::update(self::USER, null, null, null, null, null, '-5');
    }

    public function testUpdateNothing()
    {
        $this->loginAs(self::USER);
        $user = User::update(self::USER);

        $this->assertSame('user@example.com', $user['email']);
    }

    public function testUpdateLanguage()
    {
        $this->loginAs(self::USER);
        foreach (['es', 'it', 'de', 'pt', 'fr', 'en'] as $language) {
            $this->assertSame($language, User::update(self::USER, language: $language)['language']);
        }
    }

    public function testUpdateInvalidLanguage()
    {
        $this->loginAs(self::USER);
        $this->expectException(Error::class);
        $this->expectExceptionCode(400);
        User::update(self::USER, null, null, null, null, 'nl');
    }

    public function testUpdateDuplicateEmail()
    {
        $this->loginAs(self::USER);
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Email already exists');
        User::update(self::USER, 'admin@example.com');
    }

    public function testRoles()
    {
        $this->loginAs(self::ADMIN);
        $created = User::create('admin2', 'password123', 'admin2@example.org', null, null, true);
        $this->assertSame(1, $created['is_admin']);

        // Demote then promote a user
        User::update($created['id'], null, null, null, null, null, null, false);
        $this->assertSame('member', Db::queryOne("SELECT role FROM users WHERE id = ?", "i", $created['id'])['role']);
        User::update(self::USER, null, null, null, null, null, null, true);
        $this->assertSame('admin', Db::queryOne("SELECT role FROM users WHERE id = ?", "i", self::USER)['role']);
    }

    public function testLastAdministratorKeepsTheRole()
    {
        $this->loginAs(self::ADMIN);
        $this->expectException(Error::class);
        $this->expectExceptionCode(409);
        User::update(self::ADMIN, null, null, null, null, null, null, false);
    }

    public function testUserCannotChangeHisRole()
    {
        $this->loginAs(self::USER);
        $this->expectException(Error::class);
        $this->expectExceptionCode(403);
        User::update(self::USER, null, null, null, null, null, null, true);
    }

    public function testUpdateOtherUserRequiresAdmin()
    {
        $this->loginAs(self::USER);
        $this->expectException(Error::class);
        $this->expectExceptionCode(403);
        User::update(self::ADMIN, 'hacked@example.com');
    }

    public function testAdminUpdatesOtherUser()
    {
        $this->loginAs(self::ADMIN);
        $this->assertSame('Leg', User::update(self::LEGACY, null, 'Leg')['firstname']);
    }

    public function testUpdateUnknown()
    {
        $this->loginAs(self::ADMIN);
        $this->expectException(Error::class);
        User::update(99, 'x@example.com');
    }

    public function testCreateWritesTheRoleWithTheUser()
    {
        // #568: one statement, the role never left to its default
        $this->loginAs(self::ADMIN);
        $created = User::create('paul', 'password123', 'paul@example.org', role: 'viewer');
        $this->assertSame(['viewer', 0], [$created['role'], $created['is_admin']]);
        $this->assertSame('viewer', Db::queryOne("SELECT role FROM users WHERE id = ?", "i", $created['id'])['role']);
    }

    /**
     * A second connection to the database: another request, at the same time.
     */
    private function otherRequest(): mysqli
    {
        $port = Config::has('db_port') ? (int)Config::get('db_port') : 3306;
        return new mysqli(Config::get('db_hostname'), Config::get('db_username'), Config::get('db_password'), Config::get('db_name'), $port);
    }

    /**
     * Run a change of the administrator while the user, administrator too, is demoted or
     * deleted by another request not committed yet: the change waits for it (here until a
     * lock wait timeout of 1 s) instead of counting the user as an administrator, then is
     * refused once it is committed.
     *
     * @param string   $other  The statement of the other request
     * @param callable $change The change of this request
     * @param array    $error  [HTTP status, error code] of the refusal
     */
    private function assertRefusedAfter(string $other, callable $change, array $error): void
    {
        Db::execute("UPDATE users SET role = 'admin' WHERE id = ?", "i", self::USER);
        $concurrent = $this->otherRequest();
        $concurrent->begin_transaction();
        $concurrent->query($other);
        Db::query("SET SESSION innodb_lock_wait_timeout = 1");
        try {
            try {
                $change();
                $this->fail('Not held by the change of the other request');
            } catch (Throwable $e) {
                $this->assertNotInstanceOf(ApiError::class, $e);
            }
            $concurrent->commit();
            try {
                $change();
                $this->fail('No administrator left');
            } catch (ApiError $e) {
                $this->assertSame($error, [$e->getCode(), $e->getErrorCode()]);
            }
            $this->assertSame('admin', Db::queryOne("SELECT role FROM users WHERE id = ?", "i", self::ADMIN)['role']);
        } finally {
            Db::query("SET SESSION innodb_lock_wait_timeout = DEFAULT");
            $concurrent->close();
        }
    }

    public function testTwoAdministratorsDemotedAtTheSameTimeKeepOne()
    {
        // #568: the administrator gives up his role while another request demotes the user
        $this->loginAs(self::ADMIN);
        $this->assertRefusedAfter("UPDATE users SET role = 'member' WHERE id = " . self::USER,
            fn() => User::update(self::ADMIN, role: 'member'), [409, 'admin_required']);
    }

    public function testTwoAdministratorsDeletingEachOtherKeepOne()
    {
        // The administrator owns no transaction: only the last administrator check refuses
        Db::execute("UPDATE bank_transaction SET user = ?", "i", self::LEGACY);
        $this->loginAs(self::USER);
        $this->assertRefusedAfter("DELETE FROM users WHERE id = " . self::USER, fn() => User::delete(self::ADMIN), [409, 'admin_required']);
        $this->assertNotNull(Db::queryOne("SELECT id FROM users WHERE id = ?", "i", self::ADMIN));
    }
}
