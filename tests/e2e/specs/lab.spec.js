// Administration > Lab: the labels checked against ScamPrint (off by default), the
// flagged transaction in the list and in its detail. The referential is the copy of
// tests/fixtures/scamprint (CARBURE_SCAMPRINT_URL of playwright.config.js)
const { test, expect, tr, openTab } = require('../fixtures');

/** Today, YYYY-MM-DD: the manual transactions of the current month are listed */
function today() {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

/** A transaction whose label is reported in ScamPrint (entry cb-concicast, every channel) */
const REPORTED = 'CONCICAST MONTHLY';

test('an administrator turns the ScamPrint check on, then off', async ({ adminPage: page }) => {
    await openTab(page, tr('tabAdministration'));
    await page.getByRole('tab', { name: tr('tabLab'), exact: true }).click();
    const panel = page.locator('.lab-card');
    await expect(panel.getByRole('heading', { name: tr('labTitle') })).toBeVisible();
    const toggle = panel.getByRole('switch', { name: tr('labScamprintSwitch') });
    // Off by default, nothing downloaded
    await expect(toggle).not.toBeChecked();
    await expect(panel.locator('.lab-status')).toHaveCount(0);
    // A made-up flagged transaction shows the alert, even before the option is on
    const preview = panel.locator('.lab-preview');
    await expect(preview.getByRole('heading', { name: tr('labScamprintPreviewTitle') })).toBeVisible();
    await expect(preview.locator('.transaction-label')).toHaveText(tr('labScamprintPreviewLabel'));
    await expect(preview.locator('.scam-badge')).toHaveText(new RegExp(tr('scamBadge')));
    await expect(preview.locator('.scam-detail')).toContainText(tr('labScamprintPreviewAdvice'));
    await expect(preview.getByRole('link')).toHaveCount(0);

    // On: the referential is downloaded at once
    await panel.locator('label.toggle-switch').click();
    await expect(page.locator('.toast')).toHaveText(tr('labScamprintOnToast'));
    await expect(toggle).toBeChecked();
    await expect(panel.locator('.lab-scamprint-entries')).toHaveText('15');
    await expect(panel.locator('.lab-error')).toHaveCount(0);

    await panel.locator('label.toggle-switch').click();
    await expect(page.locator('.toast')).toHaveText(tr('labScamprintOffToast'));
    await expect(toggle).not.toBeChecked();
});

test('a transaction whose label is reported is flagged in the list and its detail', async ({ adminPage: page, api }) => {
    expect((await api.post('/api/transaction', { data: { account: 1, date: today(), label: REPORTED, amount: -49.9 } })).ok()).toBe(true);
    const row = () => page.locator('.transaction-item').filter({ hasText: REPORTED });

    // Option off: no badge
    await openTab(page, tr('tabTransactions'));
    await expect(row()).toBeVisible();
    await expect(row().locator('.scam-badge')).toHaveCount(0);

    expect((await api.put('/api/lab', { data: { scamprint: true } })).ok()).toBe(true);
    await page.reload();
    await expect(row().locator('.scam-badge')).toHaveText(new RegExp(tr('scamBadge')));
    // Only this one: the transactions of the seed are not reported
    await expect(page.locator('.scam-badge')).toHaveCount(1);

    await row().getByRole('button', { name: new RegExp(tr('transactionDetail')) }).click();
    const modal = page.getByRole('dialog', { name: tr('transactionDetail') });
    const section = modal.locator('.scam-detail');
    await expect(section.getByRole('heading', { name: tr('scamDetailTitle') })).toBeVisible();
    await expect(section).toContainText(tr('scamDetailIntro'));
    await expect(section.locator('.scam-detail-advice')).toContainText('0,01 €');
    await expect(section).toContainText(tr('scamConfidence_low'));
    // Public reports, where to report a fraud and the source, as links
    await expect(section.getByRole('link', { name: /copeps\.fr/ })).toBeVisible();
    await expect(section.getByRole('link', { name: 'Perceval' })).toHaveAttribute('href', /service-public\.fr/);
    await expect(section.getByRole('link', { name: 'ScamPrint' })).toHaveAttribute('rel', 'noopener noreferrer');
});

test('a transaction that looks like a known scam is to check, without being reported', async ({ adminPage: page, api }) => {
    // A direct debit of a creditor never seen, a few days after a transfer of a cent (#695)
    // The older expense gives enough history to tell that a creditor is new
    const old = new Date(Date.now() - 90 * 86400000).toISOString().slice(0, 10);
    for (const [date, label, amount] of [[old, 'PRLV SEPA EDF', -60], [today(), 'VIR INCONNU', 0.01], [today(), 'PRLV SEPA NOUVEAU SERVICE', -12]]) {
        expect((await api.post('/api/transaction', { data: { account: 1, date, label, amount } })).ok()).toBe(true);
    }
    expect((await api.put('/api/lab', { data: { scamprint: true } })).ok()).toBe(true);
    await page.reload();
    await openTab(page, tr('tabTransactions'));
    const row = page.locator('.transaction-item').filter({ hasText: 'PRLV SEPA NOUVEAU SERVICE' });
    await expect(row.locator('.scam-badge')).toHaveText(new RegExp(tr('suspicionBadgeAlert')));

    await row.getByRole('button', { name: new RegExp(tr('transactionDetail')) }).click();
    const section = page.getByRole('dialog', { name: tr('transactionDetail') }).locator('.scam-detail');
    await expect(section.getByRole('heading', { name: tr('suspicionDetailTitle') })).toBeVisible();
    await expect(section.locator('.suspicion-signals li')).toHaveText([tr('suspicionNewCreditor'), tr('suspicionMicroTransfer')]);
    await expect(section.getByRole('link', { name: 'Perceval' })).toBeVisible();
});

test('a member who is not an administrator sees the flag but not the Lab', async ({ userPage: page, api }) => {
    expect((await api.post('/api/transaction', { data: { account: 1, date: today(), label: REPORTED, amount: -49.9 } })).ok()).toBe(true);
    expect((await api.put('/api/lab', { data: { scamprint: true } })).ok()).toBe(true);
    await page.reload();
    await expect(page.locator('.transaction-item').filter({ hasText: REPORTED }).locator('.scam-badge')).toBeVisible();
    await expect(page.locator('.tabs').getByRole('button', { name: tr('tabAdministration'), exact: true })).toHaveCount(0);
});
