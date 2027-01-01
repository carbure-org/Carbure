// Recurring tab (#408): suggestions of the detection, series saved, ignored, added by hand
const { test, expect, tr, openTab } = require('../fixtures');

/** Card of a series, by its name, in a list of the tab */
const card = (page, list, name) => page.locator(`.recurring-${list} .recurring-item`).filter({ hasText: name });

const RENT = 'PRLV LOYER AGENCE';

test('confirms a suggestion with its settings, then deletes it', async ({ userPage: page }) => {
    await openTab(page, tr('tabRecurring'));
    await card(page, 'suggestions', RENT).getByRole('button', { name: tr('recurringConfirmOf', { name: RENT }) }).click();
    const modal = page.getByRole('dialog', { name: tr('recurringNew') });
    await expect(modal.getByLabel(tr('recurringPattern'))).toHaveValue(RENT);
    await modal.getByLabel(tr('tagName')).fill('Loyer');
    await modal.getByLabel(tr('recurringFrequency')).selectOption('quarterly');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(modal).toHaveCount(0);

    await expect(card(page, 'saved', 'Loyer')).toContainText(tr('recurringFrequency_quarterly'));
    await expect(card(page, 'suggestions', RENT)).toHaveCount(0);

    // Its transactions carry its frequency in the list
    await openTab(page, tr('tabTransactions'));
    await expect(page.locator('.transaction-item').filter({ hasText: RENT }).locator('.recurring-badge')).toContainText(tr('recurringFrequency_quarterly'));

    await openTab(page, tr('tabRecurring'));
    await card(page, 'saved', 'Loyer').getByRole('button', { name: tr('recurringDeleteOf', { name: 'Loyer' }) }).click();
    await expect(card(page, 'suggestions', RENT)).toBeVisible();
});

test('ignores a suggestion, then stops ignoring it', async ({ userPage: page }) => {
    await openTab(page, tr('tabRecurring'));
    await card(page, 'suggestions', RENT).getByRole('button', { name: tr('recurringIgnoreOf', { name: RENT }) }).click();
    await expect(card(page, 'ignored', RENT)).toBeVisible();
    await openTab(page, tr('tabTransactions'));
    const rent = page.locator('.transaction-item').filter({ hasText: RENT });
    await expect(rent).toBeVisible();
    await expect(rent.locator('.recurring-badge')).toHaveCount(0);

    await openTab(page, tr('tabRecurring'));
    await card(page, 'ignored', RENT).getByRole('button', { name: tr('recurringRestoreOf', { name: RENT }) }).click();
    await expect(card(page, 'suggestions', RENT)).toBeVisible();
});

test('adds a payment planned once, and a series from a transaction', async ({ userPage: page }) => {
    await openTab(page, tr('tabRecurring'));
    await page.getByRole('button', { name: tr('recurringNew') }).click();
    const modal = page.getByRole('dialog', { name: tr('recurringNew') });
    await modal.getByLabel(tr('tagName')).fill('Ravalement');
    await modal.getByLabel(tr('recurringPattern')).fill('syndic');
    await modal.getByLabel(tr('recurringFrequency')).selectOption('once');
    await modal.locator('#recurring-amount').fill('1200');
    await modal.getByLabel(tr('recurringDue')).fill('2099-06-15');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(card(page, 'saved', 'Ravalement')).toContainText('15 juin 2099');

    await openTab(page, tr('tabTransactions'));
    await page.locator('.transaction-item').filter({ hasText: 'CB RESTAURANT LE PETIT ZINC' }).getByRole('button', { name: new RegExp(tr('transactionDetail')) }).click();
    await page.getByRole('button', { name: tr('recurringMark') }).click();
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(modal).toHaveCount(0);
    await expect(page.locator('.transaction-item').filter({ hasText: 'CB RESTAURANT LE PETIT ZINC' }).locator('.recurring-badge')).toBeVisible();
});

test('a read-only member only reads the series', async ({ viewerPage: page }) => {
    await openTab(page, tr('tabRecurring'));
    await expect(card(page, 'suggestions', RENT)).toBeVisible();
    await expect(page.locator('.recurring-card button')).toHaveCount(0);
});
