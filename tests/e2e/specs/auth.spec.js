// Login screen, logout, expired session and the tabs of each role
const { test, expect, tr, asDemoInstance, sessionCookie } = require('../fixtures');

const ADMIN_TABS = ['tabRules', 'tabAccounts', 'tabAdministration'];
const USER_TABS = ['tabTransactions', 'tabBudget', 'tabInsights', 'tabTrends', 'tabTags'];

test('logs in and out from the login screen', async ({ page }) => {
    await page.goto('/portal/');
    // By its text: until Vue is mounted, the page still holds the templates of every screen
    await expect(page.getByText('Reprenez le contrôle de votre budget')).toBeVisible();
    // The API is found from the address of the portal: no field to type it
    await expect(page.locator('#apiUrl')).toHaveCount(0);

    await page.getByLabel(tr('username')).fill('admin');
    await page.getByLabel(tr('password')).fill('admin-password');
    await page.getByRole('button', { name: tr('loginButton') }).click();

    await expect(page.locator('.user-menu-name')).toHaveText('admin');
    await expect(page.locator('.transaction-item').first()).toBeVisible();

    await page.locator('.user-menu-toggle').click();
    await page.getByRole('menuitem', { name: tr('logout') }).click();
    await expect(page.getByRole('button', { name: tr('loginButton') })).toBeVisible();
    // The session is removed by the API (HttpOnly cookie), nothing kept by the page
    await expect.poll(() => sessionCookie(page)).toBeUndefined();
    expect(await page.evaluate(() => localStorage.getItem('authToken'))).toBeNull();
});

test('the session is an HttpOnly cookie that the scripts of the page cannot read', async ({ page }) => {
    await page.goto('/portal/');
    await page.getByLabel(tr('username')).fill('admin');
    await page.getByLabel(tr('password')).fill('admin-password');
    const login = page.waitForResponse(r => new URL(r.url()).pathname === '/api/user/login');
    await page.getByRole('button', { name: tr('loginButton') }).click();
    await expect(page.locator('.user-menu-name')).toHaveText('admin');

    // No token in the answer of the login nor in the storage of the page
    expect(await (await login).json()).not.toHaveProperty('token');
    expect(await page.evaluate(() => JSON.stringify({ ...localStorage }))).not.toMatch(/\w+\.\w+\.[\w-]+/);
    expect(await page.evaluate(() => document.cookie)).not.toContain('carbure_session');
    const cookie = (await page.context().cookies()).find(c => c.name === 'carbure_session');
    expect(cookie).toMatchObject({ httpOnly: true, sameSite: 'Strict', path: '/api' });

    // The requests of the portal carry no Authorization header
    const request = page.waitForRequest(r => new URL(r.url()).pathname === '/api/user/me');
    await page.reload();
    expect((await request).headers()['authorization']).toBeUndefined();
    await expect(page.locator('.user-menu-name')).toHaveText('admin');
});

test('a write with the session cookie from another site is refused', async ({ adminPage: page, playwright, baseURL }) => {
    const cookie = await sessionCookie(page);
    const forged = await playwright.request.newContext({ baseURL, extraHTTPHeaders: { Cookie: `carbure_session=${cookie}` } });
    try {
        // A read is allowed; a write must come from the portal itself
        expect((await forged.get('/api/user/me')).status()).toBe(200);
        expect((await forged.post('/api/category', { data: { name: 'Forged' }, headers: { Origin: 'https://evil.example' } })).status()).toBe(401);
        expect((await forged.post('/api/category', { data: { name: 'Forged' }, headers: { 'Sec-Fetch-Site': 'cross-site' } })).status()).toBe(401);
        // A GET that acts, from a site on the same domain (#560)
        expect((await forged.get('/api/user/me', { headers: { 'Sec-Fetch-Site': 'same-site' } })).status()).toBe(401);
        // Sign-out forged by another site (#566)
        expect((await forged.post('/api/user/logout', { headers: { 'Sec-Fetch-Site': 'cross-site' } })).status()).toBe(403);
        // A Basic header added by a reverse proxy does not hide the cookie (#566)
        expect((await forged.get('/api/user/me', { headers: { Authorization: 'Basic bmFzOnNlY3JldA==' } })).status()).toBe(200);
    } finally {
        await forged.dispose();
    }
});

test('a demonstration instance shows its public account on the login screen', async ({ page }) => {
    // A regular instance: no notice
    await page.goto('/portal/');
    await expect(page.getByRole('button', { name: tr('loginButton') })).toBeVisible();
    await expect(page.locator('.login-demo')).toHaveCount(0);

    // The Docker image carbure:demo (GET /api/health: demo)
    await asDemoInstance(page);
    await page.reload();
    const notice = page.locator('.login-demo');
    await expect(notice).toContainText(tr('loginDemoTitle'));
    await expect(notice.locator('.login-demo-value')).toHaveText(['demo', 'carbure']);
    await expect(notice).toContainText(tr('loginDemoUsername'));
    await expect(notice).toContainText(tr('loginDemoWarning'));

});

test('refuses a wrong password', async ({ page }) => {
    await page.goto('/portal/');

    await page.getByLabel(tr('username')).fill('admin');
    await page.getByLabel(tr('password')).fill('wrong-password');
    await page.getByRole('button', { name: tr('loginButton') }).click();

    await expect(page.getByRole('alert')).toContainText(tr('invalidCredentials'));
    await expect(page.locator('.user-menu-name')).toHaveCount(0);
});

test('tells at once that the account is locked after 5 failed logins', async ({ page }) => {
    await page.goto('/portal/');
    await page.getByLabel(tr('username')).fill('marie');
    await page.getByLabel(tr('password')).fill('wrong-password');
    for (let i = 1; i < 5; i++) {
        await page.getByRole('button', { name: tr('loginButton') }).click();
        await expect(page.getByRole('alert')).toContainText(tr('invalidCredentials'));
    }
    // The fifth failure locks the account: the login screen says so, not "wrong password"
    await page.getByRole('button', { name: tr('loginButton') }).click();
    await expect(page.getByRole('alert')).toContainText(tr('accountLocked'));

    // Even the right password is refused, with the same message
    await page.getByLabel(tr('password')).fill('marie-password');
    await page.getByRole('button', { name: tr('loginButton') }).click();
    await expect(page.getByRole('alert')).toContainText(tr('accountLocked'));
    await expect(page.locator('.user-menu-name')).toHaveCount(0);
});

test('tells to wait when nginx limits the logins of this address (429)', async ({ page }) => {
    // The rate limit of the Docker image (nginx, 30 logins per minute per client): not in
    // the server of the tests, its answer is simulated
    await page.route('**/api/user/login', route => route.fulfill({
        status: 429,
        contentType: 'application/json',
        headers: { 'Retry-After': '60' },
        body: JSON.stringify({ error: 'Too many login attempts, try again in a minute', code: 429 })
    }));
    await page.goto('/portal/');
    await page.getByLabel(tr('username')).fill('admin');
    await page.getByLabel(tr('password')).fill('admin-password');
    await page.getByRole('button', { name: tr('loginButton') }).click();

    // Not "wrong password": the credentials were never checked
    await expect(page.getByRole('alert')).toContainText(tr('tooManyLogins'));
    await expect(page.locator('.user-menu-name')).toHaveCount(0);

    // A minute later, the same form logs in
    await page.unroute('**/api/user/login');
    await page.getByRole('button', { name: tr('loginButton') }).click();
    await expect(page.locator('.user-menu-name')).toHaveText('admin');
});

test('goes back to the login screen when the session has expired', async ({ page, baseURL }) => {
    await page.context().addCookies([{ name: 'carbure_session', value: 'expired.token.value', url: `${baseURL}/api/` }]);
    await page.addInitScript(() => {
        if (!sessionStorage.getItem('e2e-init')) {
            sessionStorage.setItem('e2e-init', '1');
            localStorage.setItem('username', 'admin');
            // Left by an older version of the login screen: ignored and removed
            localStorage.setItem('apiUrl', 'https://elsewhere.invalid');
        }
    });
    await page.goto('/portal/');

    await expect(page.getByRole('alert')).toContainText(tr('sessionExpired'));
    await expect(page.getByRole('button', { name: tr('loginButton') })).toBeVisible();
    expect(await page.evaluate(() => localStorage.getItem('apiUrl'))).toBeNull();
});

test('the token kept by an older version is removed: one more login', async ({ page, request }) => {
    const token = (await (await request.post('/api/user/login', { data: { username: 'admin', password: 'admin-password' } })).json()).token;
    await page.addInitScript(token => {
        if (!sessionStorage.getItem('e2e-init')) {
            sessionStorage.setItem('e2e-init', '1');
            localStorage.setItem('authToken', token);
            localStorage.setItem('username', 'admin');
        }
    }, token);
    await page.goto('/portal/');

    await expect(page.getByRole('button', { name: tr('loginButton') })).toBeVisible();
    expect(await page.evaluate(() => localStorage.getItem('authToken'))).toBeNull();
});

test('shows every tab to an administrator', async ({ adminPage: page }) => {
    for (const key of [...USER_TABS, ...ADMIN_TABS]) {
        await expect(page.locator('.tabs').getByRole('button', { name: tr(key), exact: true })).toBeVisible();
    }
});

test('groups the users, the devices, the categories, the logs, the settings, the sync, the AI agent, the backup and the purge under Administration', async ({ adminPage: page }) => {
    const tabs = page.locator('.tabs');
    for (const key of ['tabUsers', 'tabDevices', 'tabCategories', 'tabLogs', 'tabSettings', 'tabSync', 'tabPush', 'tabAgents', 'tabBackup']) {
        await expect(tabs.getByRole('button', { name: tr(key), exact: true })).toHaveCount(0);
    }

    await tabs.getByRole('button', { name: tr('tabAdministration'), exact: true }).click();
    const sections = page.getByRole('tablist', { name: tr('tabAdministration') });
    await expect(sections.getByRole('tab')).toHaveText([tr('tabUsers'), tr('tabDevices'), tr('tabCategories'), tr('tabSync'), tr('tabPush'), tr('tabAgents'), tr('tabLogs'), tr('tabBackup'), tr('tabPurge'), tr('tabLab'), tr('tabSettings')].map(label => new RegExp(`${label}$`)));
    await expect(sections.getByRole('tab', { name: tr('tabUsers') })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('heading', { name: tr('usersTitle') })).toBeVisible();

    await sections.getByRole('tab', { name: tr('tabAgents') }).click();
    await expect(page.getByRole('heading', { name: tr('apiTokensTitle') })).toBeVisible();
    await expect(tabs.locator('.tab-button.active')).toHaveAccessibleName(tr('tabAdministration'));

    // Back to the last section opened
    await tabs.getByRole('button', { name: tr('tabTransactions'), exact: true }).click();
    await expect(sections).toHaveCount(0);
    await tabs.getByRole('button', { name: tr('tabAdministration'), exact: true }).click();
    await expect(sections.getByRole('tab', { name: tr('tabAgents') })).toHaveAttribute('aria-selected', 'true');
});

test('a user opens the AI agent tab from the user menu', async ({ userPage: page }) => {
    await page.locator('.user-menu-toggle').click();
    await page.getByRole('menuitem', { name: tr('tabAgents') }).click();

    await expect(page.getByRole('heading', { name: tr('apiTokensTitle') })).toBeVisible();
    await expect(page.getByRole('tablist', { name: tr('tabAdministration') })).toHaveCount(0);
});

test('hides the administration tabs from a user', async ({ userPage: page }) => {
    for (const key of USER_TABS) {
        await expect(page.locator('.tabs').getByRole('button', { name: tr(key), exact: true })).toBeVisible();
    }
    for (const key of ADMIN_TABS) {
        await expect(page.locator('.tabs').getByRole('button', { name: tr(key), exact: true })).toHaveCount(0);
    }
});

test('the logo brings back the transactions of the current month', async ({ adminPage: page }) => {
    await page.locator('.tabs').getByRole('button', { name: tr('tabTrends'), exact: true }).click();
    await page.locator('#month').selectOption({ index: 0 });

    await page.locator('.app-home').click();

    await expect(page.locator('.tabs .tab-button.active')).toHaveAccessibleName(tr('tabTransactions'));
    await expect(page.locator('#month')).toHaveValue(String(new Date().getMonth() + 1));
});
