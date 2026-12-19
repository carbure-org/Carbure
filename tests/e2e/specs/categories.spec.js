// Categories tab (administrators): tree by type, add, modify, delete
const { test, expect, tr, openTab } = require('../fixtures');

/** Row of a category, by its name */
const category = (page, name) => page.locator('.category-row').filter({ has: page.locator('.category-row-name', { hasText: new RegExp(`^${name}$`) }) });

/**
 * Categories returned by the API, by name
 * @param {import('@playwright/test').APIRequestContext} api
 */
async function apiCategories(api) {
    return Object.fromEntries((await (await api.get('/api/category')).json()).map(c => [c.name, c]));
}

test('lists the categories by type, with their sub-categories', async ({ adminPage: page }) => {
    await openTab(page, tr('tabCategories'));

    await expect(page.getByRole('heading', { name: tr('categoriesTitle') })).toBeVisible();
    const expenses = page.locator('section').filter({ has: page.getByRole('heading', { name: tr('categoryTypes_DEBIT') }) });
    await expect(expenses.locator('li.category-row.child')).toHaveCount(2);
    await expect(category(page, 'Supermarché')).toBeVisible();
    // The default category cannot be modified
    await expect(category(page, 'Non catégorisé')).toContainText(tr('categoryDefault'));
    await expect(category(page, 'Non catégorisé').getByRole('button')).toHaveCount(0);
});

test('adds a sub-category with its color and icon', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabCategories'));
    await page.getByRole('button', { name: tr('addCategory') }).click();

    const modal = page.getByRole('dialog', { name: tr('addCategory') });
    await modal.getByLabel(new RegExp(tr('categoryName'))).fill('Électricité');
    await modal.getByLabel(tr('categoryParent')).selectOption({ label: 'Logement' });
    await modal.getByRole('radio', { name: 'orange', exact: true }).click();
    const icon = modal.locator('.icon-picker [role="radio"]').nth(3);
    const iconName = await icon.getAttribute('aria-label');
    await icon.click();
    await modal.getByRole('button', { name: tr('save') }).click();

    // The rule LOYER gives Logement: to move to a sub-category (#608)
    await expect(page.locator('.toast')).toHaveText(tr('categoryAddedParentRules', { count: 1, name: 'Logement' }));
    await expect(category(page, 'Électricité')).toBeVisible();
    expect(await apiCategories(api)).toMatchObject({ 'Électricité': { parent_category: 4, type: 'DEBIT', color: 'orange', icon: iconName } });
});

test('adds a sub-category from the row of its parent, with the type of the parent', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabCategories'));
    // Only the top-level categories offer it: not their sub-categories
    await expect(category(page, 'Livret A').getByRole('button', { name: tr('addSubcategory', { name: 'Livret A' }) })).toHaveCount(0);
    await category(page, 'Épargne').getByRole('button', { name: tr('addSubcategory', { name: 'Épargne' }) }).click();

    const modal = page.getByRole('dialog', { name: tr('addCategory') });
    await expect(modal.getByLabel(tr('categoryParent'))).toHaveValue('6');
    // The color of the parent (purple), not the default blue (#593)
    await expect(modal.getByRole('radio', { name: 'purple', exact: true })).toHaveAttribute('aria-checked', 'true');
    await modal.getByLabel(new RegExp(tr('categoryName'))).fill('Livret jeune');
    await modal.getByRole('button', { name: tr('save') }).click();

    await expect(page.locator('.toast')).toHaveText(tr('categoryAdded'));
    await expect(category(page, 'Livret jeune')).toBeVisible();
    expect(await apiCategories(api)).toMatchObject({ 'Livret jeune': { parent_category: 6, type: 'HORS-BUDGET', color: 'purple' } });
});

test('a new category follows the color of the parent chosen, until a color is picked', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabCategories'));
    await page.getByRole('button', { name: tr('addCategory') }).click();
    const modal = page.getByRole('dialog', { name: tr('addCategory') });
    const checked = color => expect(modal.getByRole('radio', { name: color, exact: true })).toHaveAttribute('aria-checked', 'true');
    await checked('blue');

    const parent = modal.getByLabel(tr('categoryParent'));
    await parent.selectOption({ label: 'Alimentation' });
    await checked('green');
    await parent.selectOption({ label: 'Épargne' });
    await checked('purple');
    await parent.selectOption({ value: '0' });
    await checked('blue');

    // Picked by hand: kept when the parent changes
    await modal.getByRole('radio', { name: 'pink', exact: true }).click();
    await parent.selectOption({ label: 'Alimentation' });
    await checked('pink');
    await modal.getByLabel(new RegExp(tr('categoryName'))).fill('Bio');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('categoryAdded'));
    expect(await apiCategories(api)).toMatchObject({ Bio: { parent_category: 1, color: 'pink' } });
});

test('a sub-category added under a category given by rules asks to move them, and the rules say so (#608)', async ({ adminPage: page }) => {
    await openTab(page, tr('tabCategories'));
    await page.getByRole('button', { name: tr('addCategory') }).click();
    const modal = page.getByRole('dialog', { name: tr('addCategory') });
    // The rule LOYER gives Logement
    await modal.getByLabel(tr('categoryParent')).selectOption({ label: 'Logement' });
    await modal.getByLabel(new RegExp(tr('categoryName'))).fill('Charges');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('categoryAddedParentRules', { count: 1, name: 'Logement' }));

    await openTab(page, tr('tabRules'));
    // In the tree: a warning on its chip, said to the screen readers
    const loyer = page.locator('.rule-chip').filter({ hasText: 'LOYER' });
    await expect(loyer.locator('.rule-chip-warning')).toBeVisible();
    await expect(loyer).toHaveAccessibleName(new RegExp(tr('ruleOnParent')));
    await expect(page.locator('.rule-chip').filter({ hasText: 'SALAIRE' }).locator('.rule-chip-warning')).toHaveCount(0);
    // By priority: said in its row
    await page.getByRole('button', { name: tr('rulesViewPriority'), exact: true }).click();
    const row = page.locator('.rule-row').filter({ hasText: 'LOYER' });
    await expect(row.locator('.rule-state-parent')).toContainText(tr('ruleOnParent'));
    await expect(page.locator('.rule-row').filter({ hasText: 'SALAIRE' }).locator('.rule-state-parent')).toHaveCount(0);

    // Its category picker offers the sub-categories only
    await row.locator('.rule-open').click();
    const edit = page.getByRole('dialog', { name: tr('editRule') });
    await edit.locator('.category-picker-button').click();
    await edit.locator('.category-picker-search input').fill('Logement');
    await expect(edit.locator('.category-picker-option')).toHaveCount(1);
    await expect(edit.locator('.category-picker-option')).toContainText('Charges');
});

test('modifies a category',async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabCategories'));
    await category(page, 'Restaurant').getByRole('button', { name: tr('editCategory') }).click();

    const modal = page.getByRole('dialog', { name: tr('editCategory') });
    await expect(modal.getByLabel(new RegExp(tr('categoryName')))).toHaveValue('Restaurant');
    await modal.getByLabel(new RegExp(tr('categoryName'))).fill('Restaurants');
    await modal.getByRole('button', { name: tr('save') }).click();

    await expect(page.locator('.toast')).toHaveText(tr('categoryUpdated'));
    await expect(category(page, 'Restaurants')).toBeVisible();
    expect((await apiCategories(api)).Restaurants.parent_category).toBe(1);
});

test('deletes a category, its transactions become uncategorized', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabCategories'));
    await category(page, 'Livret A').getByRole('button', { name: tr('deleteCategory') }).click();

    await expect(page.locator('.toast')).toHaveText(tr('categoryDeleted'));
    await expect(category(page, 'Livret A')).toHaveCount(0);
    const transactions = await (await api.get('/api/transaction/search?query=LIVRET')).json();
    expect(Number(transactions[0].category)).toBe(0);
});

test('refuses to delete a category that has sub-categories', async ({ adminPage: page }) => {
    await openTab(page, tr('tabCategories'));
    await category(page, 'Alimentation').getByRole('button', { name: tr('deleteCategory') }).click();

    await expect(page.locator('.toast')).toBeVisible();
    await expect(category(page, 'Alimentation')).toBeVisible();
});
