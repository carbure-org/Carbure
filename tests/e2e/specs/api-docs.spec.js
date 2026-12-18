// The documentation of the API (Swagger UI of /swagger/), opened on its own: authorized
// with the session cookie of the portal, in the theme of the system
const { test, expect } = require('../fixtures');

/**
 * Opens Swagger UI, in the browser context of the page (its session cookie included)
 * @param {import('@playwright/test').Page} page
 */
async function openSwagger(page) {
    await page.goto('/swagger/');
    await expect(page.locator('.swagger-ui .opblock').first()).toBeVisible({ timeout: 15_000 });
}

/**
 * Shows the operations of one tag: past a number of operations, Swagger UI only draws
 * the ones in view (virtual list), its filter brings them in
 * @param {import('@playwright/test').Page} page - Swagger UI
 * @param {string} tag - Tag of the operations (short class name of the resource)
 */
async function filterTag(page, tag) {
    await page.locator('.operation-filter-input').fill(tag);
}

test('the documentation of the API lists the operations described by swagger.php', async ({ page }) => {
    await openSwagger(page);
    await filterTag(page, 'Category');
    await expect(page.locator('.opblock-summary-path[data-path="/api/category"]').first()).toBeVisible({ timeout: 15_000 });
});

test('"Try it out" calls the API with the session cookie of the portal, never a token', async ({ adminPage: page }) => {
    await openSwagger(page);

    await filterTag(page, 'Category');
    const operation = page.locator('.opblock-get').filter({ has: page.locator('.opblock-summary-path[data-path="/api/category"]') });
    await operation.locator('.opblock-summary').click();
    const response = page.waitForResponse(r => new URL(r.url()).pathname === '/api/category');
    await operation.getByRole('button', { name: 'Execute' }).click();
    const received = await response;
    const sent = received.request();
    // The HttpOnly cookie, sent by the browser: no token known by the page
    expect(sent.headers()['authorization']).toBeUndefined();
    expect(sent.headers()['cookie'] ?? (await sent.allHeaders())['cookie']).toContain('carbure_session=');
    expect(new URL(sent.url()).search).toBe('');
    expect(received.status()).toBe(200);
    // The answer is shown below the operation
    await expect(operation.locator('.live-responses-table')).toContainText('200');
});

test('Swagger UI opened on its own follows the system theme', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark' });
    await openSwagger(page);
    await expect(page.locator('html')).toHaveClass(/dark-mode/);
    await page.emulateMedia({ colorScheme: 'light' });
    await expect(page.locator('html')).not.toHaveClass(/dark-mode/);
});
