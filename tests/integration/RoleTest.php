<?php

use Carbure\Lib\ApiError;
use Carbure\Lib\ApiResolver;
use Carbure\Lib\ApiRoute;
use Carbure\Lib\Config;
use Carbure\Lib\Db;
use Carbure\Lib\File;
use Carbure\Lib\Installer;
use Carbure\Lib\Schema;
use Carbure\Resources\Transaction;
use Carbure\Resources\User;

/**
 * Roles of the users (#539): administrator, member, and the read-only member (viewer),
 * refused by Webservice on every route that writes household data
 */
class RoleTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        Schema::forget();
        parent::tearDown();
    }

    /** Make the reference user a read-only member and sign in as him */
    private function asViewer()
    {
        Db::execute("UPDATE users SET role = 'viewer' WHERE id = ?", "i", self::USER);
        $this->loginAs(self::USER);
    }

    /**
     * Every route of the API, from the attributes of the resources.
     *
     * @return array<string, ApiRoute> "METHOD /path" => its attribute
     */
    private function routes()
    {
        $routes = [];
        foreach (glob(__DIR__ . '/../../src/resources/*.php') as $file) {
            $class = new ReflectionClass(ApiResolver::RESOURCES_NAMESPACE . basename($file, '.php'));
            foreach ($class->getMethods() as $method) {
                foreach ($method->getAttributes(ApiRoute::class) as $attribute) {
                    $route = $attribute->newInstance();
                    $routes[$route->method . ' ' . $route->path] = $route;
                }
            }
        }
        ksort($routes);
        return $routes;
    }

    public function testNoRouteThatWritesHouseholdDataIsOpenToAReadOnlyMember()
    {
        $this->asViewer();
        $refused = 0;
        foreach ($this->routes() as $name => $route) {
            // Public routes authenticate by themselves (login, OAuth, MCP: read-only tools)
            if ($route->public || !$route->writesHouseholdData()) {
                continue;
            }
            try {
                $this->callRoute($route->method, $route->path);
                $this->fail("$name accepted a read-only member");
            } catch (Error $e) {
                // Before the method is called: no parameter was even read
                $this->assertSame(403, $e->getCode(), $name);
                $this->assertContains($e->getMessage(), ['Forbidden - Read-only account', 'Forbidden - Administrator only'], $name);
                $refused++;
            }
        }
        // Every write of the household: transactions, budgets, tags, import, admin routes...
        $this->assertGreaterThan(50, $refused);
    }

    public function testAReadOnlyMemberIsToldSo()
    {
        $this->asViewer();
        try {
            $this->callRoute('PUT', '/transaction/pointed', ['id' => 1, 'pointed' => 1]);
            $this->fail('Accepted');
        } catch (ApiError $e) {
            $this->assertSame([403, 'read_only'], [$e->getCode(), $e->getErrorCode()]);
        }
    }

    public function testAReadOnlyMemberReadsTheHouseholdData()
    {
        $this->asViewer();
        foreach (['/user/me', '/bank', '/budget', '/tag', '/token'] as $path) {
            $this->assertNotSame('', $this->callRoute('GET', $path), $path);
        }
        $this->assertSame('viewer', json_decode($this->callRoute('GET', '/user/me'), true)['role']);
    }

    public function testAReadOnlyMemberStillManagesTheirOwnAccount()
    {
        $this->asViewer();
        $updated = json_decode($this->callRoute('PUT', '/user', ['id' => self::USER, 'firstname' => 'Viewer']), true);
        $this->assertSame(['Viewer', 'viewer', 0], [$updated['firstname'], $updated['role'], (int)$updated['is_admin']]);
        $token = json_decode($this->callRoute('POST', '/token', ['name' => 'agent']), true);
        $this->assertStringStartsWith('cbt_', $token['token']);
    }

    public function testAReadOnlyMemberCannotChangeTheirRole()
    {
        $this->asViewer();
        foreach ([['role' => 'member'], ['is_admin' => 'true']] as $change) {
            try {
                $this->callRoute('PUT', '/user', ['id' => self::USER] + $change);
                $this->fail('Accepted');
            } catch (Error $e) {
                $this->assertSame(403, $e->getCode());
            }
        }
    }

    public function testAReadOnlyMemberCannotStartASynchronization()
    {
        $this->asViewer();
        try {
            $this->callRoute('GET', '/bank/sync');
            $this->fail('Accepted');
        } catch (Error $e) {
            $this->assertSame([403, 'Forbidden - Read-only account'], [$e->getCode(), $e->getMessage()]);
        }
    }

    public function testAMemberWrites()
    {
        $this->loginAs(self::USER);
        $id = (int)Db::queryOne("SELECT id FROM bank_transaction LIMIT 1", "")['id'];
        $this->callRoute('PUT', '/transaction/pointed', ['id' => $id, 'pointed' => 1]);
        $this->assertEquals(1, Db::queryOne("SELECT pointed FROM bank_transaction WHERE id = ?", "i", $id)['pointed']);
    }

    public function testAnAdministratorSetsTheRoles()
    {
        $this->loginAs(self::ADMIN);
        $created = User::create('compta', 'password123', 'compta@example.org', role: 'viewer');
        $this->assertSame(['viewer', 0], [$created['role'], $created['is_admin']]);
        $this->assertSame('viewer', array_column(User::get(), 'role', 'username')['compta']);

        // Member, then administrator: is_admin follows the role
        $this->assertSame('member', User::update($created['id'], role: 'member')['role']);
        $updated = User::update($created['id'], role: 'admin');
        $this->assertSame(['admin', 1], [$updated['role'], (int)$updated['is_admin']]);
        // The role wins over the flag of the older clients
        $updated = User::update($created['id'], is_admin: true, role: 'viewer');
        $this->assertSame(['viewer', 0], [$updated['role'], (int)$updated['is_admin']]);
    }

    public function testTheFlagOfTheOlderClientsKeepsAReadOnlyMember()
    {
        // The portal of an older version sends is_admin with every change of a user
        Db::execute("UPDATE users SET role = 'viewer' WHERE id = ?", "i", self::USER);
        $this->loginAs(self::ADMIN);
        $this->assertSame('viewer', User::update(self::USER, firstname: 'Ugo', is_admin: false)['role']);
        $this->assertSame('admin', User::update(self::USER, is_admin: true)['role']);
        $this->assertSame('member', User::update(self::USER, is_admin: false)['role']);
        $this->assertSame('admin', User::me()['role']);
    }

    public function testAnUnknownRoleIsRefused()
    {
        $this->loginAs(self::ADMIN);
        $this->expectExceptionCode(400);
        User::update(self::USER, role: 'owner');
    }

    public function testTheLastAdministratorKeepsTheRole()
    {
        $this->loginAs(self::ADMIN);
        $this->expectExceptionCode(409);
        User::update(self::ADMIN, role: 'viewer');
    }

    public function testBeforeTheMigrationNobodyIsReadOnly()
    {
        // Schema before 2026-11-28_user_role: the administrators have the flag is_admin
        Db::query("ALTER TABLE users ADD COLUMN is_admin tinyint(1) NOT NULL DEFAULT 0 AFTER email");
        Db::query("UPDATE users SET is_admin = 1 WHERE role = 'admin'");
        Db::query("ALTER TABLE users DROP COLUMN role");
        Schema::forget();
        try {
            $this->loginAs(self::ADMIN);
            $this->assertSame(['admin', 'member', 'member'], array_column(User::get(), 'role'));
            // The flag still works, the read-only role waits for the migration
            $this->assertSame('admin', User::update(self::USER, is_admin: true)['role']);
            $this->assertSame('member', User::create('paul', 'password123', 'paul@example.org')['role']);
            try {
                User::update(self::USER, role: 'viewer');
                $this->fail('Accepted');
            } catch (Error $e) {
                $this->assertSame(409, $e->getCode());
            }
            $this->loginAs(self::LEGACY);
            User::requireWriter();
            $this->assertSame([1, 1], array_map(fn($row) => (int)$row['is_admin'],
                Db::select("SELECT is_admin FROM users WHERE id IN (?, ?)", "ii", self::ADMIN, self::USER)->fetch_all(MYSQLI_ASSOC)));
        } finally {
            Db::query("ALTER TABLE users ADD COLUMN role varchar(10) NOT NULL DEFAULT 'member' AFTER email");
            Db::query("UPDATE users SET role = 'admin' WHERE is_admin = 1");
            Db::query("ALTER TABLE users DROP COLUMN is_admin");
            Schema::forget();
        }
    }

    public function testTheFlagStillMakesAnAdministratorUntilItsDrop()
    {
        // Installed before #634: the administrator has is_admin = 1 alone, role left to
        // member, until 2026-12-18_user_drop_is_admin is applied. He keeps his menu and the
        // banner that applies the migration (GET /user/me, admin routes)
        Db::query("ALTER TABLE users ADD COLUMN is_admin tinyint(1) NOT NULL DEFAULT 0 AFTER email");
        Db::query("UPDATE users SET is_admin = 1, role = 'member' WHERE id = " . self::ADMIN);
        Schema::forget();
        $port = Config::has('db_port') ? (int)Config::get('db_port') : 3306;
        $db = new mysqli(Config::get('db_hostname'), Config::get('db_username'), Config::get('db_password'), Config::get('db_name'), $port);
        try {
            $this->assertTrue(Installer::hasAdmin($db));
            $this->loginAs(self::ADMIN);
            $me = User::me();
            $this->assertSame(['admin', 1], [$me['role'], (int)$me['is_admin']]);
            $this->assertTrue(User::isAdmin());
            User::requireAdmin();

            // A role written now keeps both columns equal: a demoted administrator is no
            // longer one through his flag, a new one has both
            $this->assertSame('admin', User::create('paul', 'password123', 'paul@example.org', role: 'admin')['role']);
            User::update(self::ADMIN, role: 'member');
            $this->assertSame(['admin' => ['member', '0'], 'paul' => ['admin', '1']], array_map(fn($row) => [$row['role'], (string)$row['is_admin']],
                array_column(Db::select("SELECT username, role, is_admin FROM users WHERE username IN ('admin', 'paul')")->fetch_all(MYSQLI_ASSOC), null, 'username')));
        } finally {
            $db->close();
            Db::query("DELETE FROM users WHERE username = 'paul'");
            Db::query("UPDATE users SET role = 'admin' WHERE id = " . self::ADMIN);
            Db::query("ALTER TABLE users DROP COLUMN is_admin");
        }
    }

    public function testTheDropOfTheFlagKeepsTheAdministrators()
    {
        // #632: an administrator by the flag alone (written by an older version) stays one
        Db::query("ALTER TABLE users ADD COLUMN is_admin tinyint(1) NOT NULL DEFAULT 0 AFTER email");
        Db::query("UPDATE users SET is_admin = 1 WHERE id IN (" . self::ADMIN . ", " . self::USER . ")");
        $port = Config::has('db_port') ? (int)Config::get('db_port') : 3306;
        $db = new mysqli(Config::get('db_hostname'), Config::get('db_username'), Config::get('db_password'), Config::get('db_name'), $port);
        try {
            Installer::runScript($db, File::read(__DIR__ . '/../../sql/migrations/2026-12-18_user_drop_is_admin.sql'));
        } finally {
            $db->close();
        }
        $this->assertNull(Db::queryOne("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_admin'", ""));
        $this->loginAs(self::ADMIN);
        $this->assertSame(['admin' => ['admin', '1'], 'legacy' => ['member', '0'], 'user' => ['admin', '1']],
            array_map(fn($user) => [$user['role'], (string)$user['is_admin']], array_column(User::get(), null, 'username')));
    }
}
