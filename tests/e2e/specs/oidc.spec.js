// Single sign-on through OpenID Connect (src/lib/Oidc.php, src/resources/Oidc.php):
// opt-in, nothing shown until the administrator configures it. The identity of the
// provider (its stable sub) logs in only the user who linked it from his profile, after
// confirming his password; a name or an email given by the provider is never enough. The
// provider refusing the login or an unlinked identity both show a translated error on the
// login screen.
const { test, expect, tr, openPortal } = require('../fixtures');
const { startFakeOidc } = require('../fake-oidc');

let fakeOidc;

test.beforeAll(async () => {
    fakeOidc = await startFakeOidc();
});

test.afterAll(async () => {
    await fakeOidc.close();
});

test.beforeEach(() => {
    fakeOidc.reset();
});

/**
 * Enables single sign-on against the fake provider (Administration > Settings, as
 * mfa.spec.js enforces the second factor)
 * @param {import('@playwright/test').APIRequestContext} api - As the administrator
 */
async function enableOidc(api) {
    const values = { oidc_issuer: fakeOidc.url, oidc_client_id: 'e2e-client', oidc_client_secret: 'e2e-secret' };
    const response = await api.put('/api/system/config', { data: { values } });
    expect(response.ok(), await response.text()).toBeTruthy();
}

/**
 * The single sign-on block of the profile (My profile > Two-factor authentication)
 * @param {import('@playwright/test').Page} page - Portal of a logged-in user
 * @returns {Promise<import('@playwright/test').Locator>}
 */
async function openSsoBlock(page) {
    await page.locator('.user-menu-toggle').click();
    await page.getByRole('menuitem', { name: tr('myProfile') }).click();
    await page.getByRole('tab', { name: tr('mfaTitle'), exact: true }).click();
    const block = page.locator('.oidc-link');
    await expect(block.getByRole('heading', { name: tr('oidcTitle') })).toBeVisible();
    return block;
}

/**
 * Links the identity the fake provider gives next to the logged-in user, from his profile
 * @param {import('@playwright/test').Page} page - Portal of a logged-in user
 * @param {string} password - His password
 */
async function linkFromProfile(page, password) {
    const block = await openSsoBlock(page);
    await expect(block).toContainText(tr('oidcNotLinkedChip'));
    await block.getByLabel(tr('oidcPassword')).fill(password);
    await block.getByRole('button', { name: tr('oidcLink') }).click();
}

test('no SSO button while single sign-on is not configured', async ({ page }) => {
    await page.goto('/portal/');
    await expect(page.getByRole('link', { name: tr('oidcLoginButton') })).toHaveCount(0);
});

test('no single sign-on block in the profile while it is not configured', async ({ adminPage: page }) => {
    await page.locator('.user-menu-toggle').click();
    await page.getByRole('menuitem', { name: tr('myProfile') }).click();
    await page.getByRole('tab', { name: tr('mfaTitle'), exact: true }).click();
    await expect(page.locator('.profile-mfa')).toBeVisible();
    await expect(page.locator('.oidc-link')).toHaveCount(0);
});

test('an identity linked to no account does not log in, even with the name of a user', async ({ page, api }) => {
    await enableOidc(api);
    await page.goto('/portal/');
    fakeOidc.setUser({ sub: 'attacker', preferred_username: 'admin', email: 'admin@example.com', email_verified: true });
    await page.getByRole('link', { name: tr('oidcLoginButton') }).click();

    await expect(page.getByRole('alert')).toContainText(tr('oidcErrorUnknownUser'));
    expect(new URL(page.url()).search).toBe('');
    await expect(page.getByLabel(tr('username'))).toBeVisible();
});

test('a user links his account from his profile, then the SSO button logs him in', async ({ adminPage: page, api }) => {
    await enableOidc(api);
    await page.reload();
    await linkFromProfile(page, 'admin-password');

    // Back from the provider: linked
    await expect(page.locator('.toast')).toHaveText(tr('oidcLinked'));
    expect(new URL(page.url()).search).toBe('');
    const block = await openSsoBlock(page);
    await expect(block).toContainText(tr('oidcLinkedChip'));

    // Logged out, the SSO button logs him in
    await page.locator('.user-menu-toggle').click();
    await page.getByRole('menuitem', { name: tr('logout') }).click();
    await page.getByRole('link', { name: tr('oidcLoginButton') }).click();
    await expect(page.locator('.user-menu-name')).toHaveText('admin');
    expect(new URL(page.url()).search).toBe('');
});

test('the link asks the password of the user', async ({ adminPage: page, api }) => {
    await enableOidc(api);
    await page.reload();
    await linkFromProfile(page, 'wrong-password');

    const block = page.locator('.oidc-link');
    await expect(block.getByRole('alert')).toHaveText(tr('apiErrors.current_password_invalid'));
    await expect(block).toContainText(tr('oidcNotLinkedChip'));
});

test('an identity already linked to another user is not taken', async ({ adminPage: page, browser, baseURL, api }) => {
    await enableOidc(api);
    // Marie links the identity first, in her own browser
    const marie = await browser.newContext({ baseURL });
    const userPage = await marie.newPage();
    await openPortal(userPage, 'marie');
    fakeOidc.setUser({ sub: 'shared-sub' });
    await linkFromProfile(userPage, 'marie-password');
    await expect(userPage.locator('.toast')).toHaveText(tr('oidcLinked'));
    await marie.close();

    await page.reload();
    fakeOidc.setUser({ sub: 'shared-sub' });
    await linkFromProfile(page, 'admin-password');
    await expect(page.locator('.toast')).toHaveText(tr('oidcErrorAlreadyLinked'));
});

test('a user unlinks his account', async ({ adminPage: page, api }) => {
    await enableOidc(api);
    await page.reload();
    await linkFromProfile(page, 'admin-password');
    await expect(page.locator('.toast')).toHaveText(tr('oidcLinked'));

    const block = await openSsoBlock(page);
    await block.getByRole('button', { name: tr('oidcUnlink') }).click();
    await page.getByRole('dialog').getByRole('button', { name: tr('oidcUnlink') }).click();
    await expect(block).toContainText(tr('oidcNotLinkedChip'));
});

test('the provider refusing the login shows the translated error', async ({ page, api }) => {
    await enableOidc(api);
    await page.goto('/portal/');
    fakeOidc.deny();
    await page.getByRole('link', { name: tr('oidcLoginButton') }).click();

    await expect(page.getByRole('alert')).toContainText(tr('oidcErrorDenied'));
});
