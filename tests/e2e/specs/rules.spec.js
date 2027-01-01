// Rules tab (administrators): categorization rules with conditions (/rule), in their order
const { test, expect, tr, openTab, pickCategory, currentMonth, euros } = require('../fixtures');
const { contrastProblems } = require('../a11y');

/** Button opening a rule, by its summary and its category */
const rule = (page, label, category) => page.getByRole('button', { name: tr('ruleEditOf', { rule: label, category }), exact: true });

/** Row of a rule in the list, by its summary and its category */
const row = (page, label, category) => page.locator('.rule-row').filter({ has: rule(page, label, category) });

/** Group of the fields of a condition of the editor (1 for the first one) */
const condition = (modal, number) => modal.getByRole('group', { name: tr('ruleConditionNumber', { number }), exact: true });

/** Summaries of the rules of the list, in their order */
const summaries = page => page.locator('.rule-row .rule-conditions');

/** Shows the rules by priority: in their order of application, with the arrows moving them */
async function byPriority(page) {
    const button = page.getByRole('button', { name: tr('rulesViewPriority'), exact: true });
    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'true');
}

/** Click the button applying the rules, named by its visible text and described by its mode */
async function applyRules(page, help) {
    const button = page.getByRole('button', { name: tr('applyRules'), exact: true });
    await expect(button).toHaveAccessibleDescription(tr(help));
    await button.click();
}

/** Transactions of the current month, by label: their category */
async function categories(api) {
    const { month, year } = currentMonth();
    const transactions = await (await api.get(`/api/transaction?month=${month}&year=${year}`)).json();
    return label => Number(transactions.find(t => t.label === label).category);
}

test('lists the rules in the tree of the categories, folded and unfolded, each with its place (#610, #656)', async ({ adminPage: page }) => {
    await openTab(page, tr('tabRules'));

    await expect(page.getByRole('button', { name: tr('rulesViewCategory'), exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByText(tr('ruleOrderByCategory'))).toBeVisible();
    // Expenses, income, off-budget; every category, each parent followed by its sub-categories, sorted by name
    await expect(page.locator('.rules-tree-group h4')).toHaveText([new RegExp(tr('categoryTypes_DEBIT')), new RegExp(tr('categoryTypes_CREDIT')), new RegExp(tr('categoryTypes_HORS-BUDGET'))]);
    await expect(page.locator('.rules-tree-row .category-row-name')).toHaveText(['Alimentation', 'Restaurant', 'Supermarché', 'Logement', 'Salaire', 'Épargne', 'Livret A']);
    // A parent counts the rules of its sub-categories; a category without rule says so
    const food = page.getByRole('button', { name: /^Alimentation/ });
    await expect(food).toContainText(tr('rulesCount', { count: 2 }));
    await expect(page.getByRole('button', { name: /^Livret A/ })).toContainText(tr('noRules'));
    // The rules as chips, their number being their order of application; no arrow here
    await expect(page.locator('.rule-chip:not(.rule-chip-add) .rule-conditions')).toHaveText(['RESTAURANT', 'SUPERMARCHE', 'LOYER', 'SALAIRE']);
    await expect(page.locator('.rule-chip-position')).toHaveText(['2', '1', '3', '4']);
    await expect(page.locator('.rule-move')).toHaveCount(0);
    await expect(rule(page, 'LOYER', 'Logement')).toHaveClass(/rule-chip-notify/);

    // Folded: its rules and sub-categories hidden, kept by the browser
    await expect(food).toHaveAttribute('aria-expanded', 'true');
    await food.click();
    await expect(food).toHaveAttribute('aria-expanded', 'false');
    await expect(rule(page, 'SUPERMARCHE', 'Supermarché')).toBeHidden();
    await expect(page.getByRole('button', { name: /^Supermarché/ })).toBeHidden();
    await page.reload();
    await openTab(page, tr('tabRules'));
    await expect(rule(page, 'SUPERMARCHE', 'Supermarché')).toBeHidden();
    await page.getByRole('button', { name: tr('rulesUnfoldAll') }).click();
    await expect(rule(page, 'SUPERMARCHE', 'Supermarché')).toBeVisible();
    await page.getByRole('button', { name: tr('rulesFoldAll') }).click();
    await expect(page.locator('.rule-chip:visible')).toHaveCount(0);
    // Filtered: everything unfolded, only the categories of the rules found
    await page.getByRole('searchbox', { name: tr('ruleFilterPlaceholder') }).fill('super');
    await expect(page.locator('.rules-tree-row .category-row-name')).toHaveText(['Alimentation', 'Supermarché']);
    await expect(rule(page, 'SUPERMARCHE', 'Supermarché')).toBeVisible();
    await page.getByRole('searchbox', { name: tr('ruleFilterPlaceholder') }).fill('');
    await page.getByRole('button', { name: tr('rulesUnfoldAll') }).click();
    expect(await contrastProblems(page, tr('tabRules'))).toEqual([]);

    // The choice of the view is kept by the browser
    await byPriority(page);
    await page.reload();
    await openTab(page, tr('tabRules'));
    await expect(page.getByRole('button', { name: tr('rulesViewPriority'), exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('.rules-tree-row')).toHaveCount(0);
});

test('adds a rule from a category of the tree, that category already chosen (#656)', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabRules'));
    // A parent with sub-categories takes no rule: no button for it
    await expect(page.getByRole('button', { name: tr('ruleAddIn', { category: 'Alimentation' }) })).toHaveCount(0);
    await page.getByRole('button', { name: tr('ruleAddIn', { category: 'Livret A' }) }).click();

    const modal = page.getByRole('dialog', { name: tr('addRuleTitle') });
    await expect(modal).toContainText('Livret A');
    await condition(modal, 1).getByLabel(tr('ruleConditionValue')).fill('VIR LIVRET');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(modal).toHaveCount(0);
    await expect(rule(page, 'VIR LIVRET', 'Livret A')).toBeVisible();
    const saved = (await (await api.get('/api/rule')).json()).at(-1);
    expect(saved.category_name).toBe('Livret A');
});

test('lists the rules in their order, the simple ones by their keyword, with a filter', async ({ adminPage: page }) => {
    await openTab(page, tr('tabRules'));
    await byPriority(page);

    await expect(page.getByRole('heading', { name: tr('rulesCount', { count: 4 }) })).toBeVisible();
    await expect(summaries(page)).toHaveText(['SUPERMARCHE', 'RESTAURANT', 'LOYER', 'SALAIRE']);
    await expect(page.locator('.rule-row .rule-position')).toHaveText(['1', '2', '3', '4']);
    await expect(page.getByText(tr('ruleOrderHelp'))).toBeVisible();
    // LOYER notifies the household: bell and light red background
    await expect(row(page, 'LOYER', 'Logement').locator('.rule-notify')).toBeVisible();
    await expect(row(page, 'LOYER', 'Logement')).toHaveClass(/rule-row-notify/);
    // Every rule enabled; the first one cannot go up, the last one cannot go down
    await expect(page.getByRole('switch', { name: tr('ruleEnabledOf', { rule: 'LOYER' }) })).toBeChecked();
    await expect(page.getByRole('button', { name: tr('ruleMoveUpOf', { rule: 'SUPERMARCHE' }) })).toBeDisabled();
    await expect(page.getByRole('button', { name: tr('ruleMoveDownOf', { rule: 'SALAIRE' }) })).toBeDisabled();

    // Filtered: the order is not changed from a part of the list
    await page.getByRole('searchbox', { name: tr('ruleFilterPlaceholder') }).fill('super');
    await expect(page.locator('.rule-row')).toHaveCount(1);
    await expect(rule(page, 'SUPERMARCHE', 'Supermarché')).toBeVisible();
    await expect(page.getByText(tr('ruleOrderFiltered'))).toBeVisible();
    await expect(page.locator('.rule-move')).toHaveCount(0);
    // By its category too
    await page.getByRole('searchbox', { name: tr('ruleFilterPlaceholder') }).fill('logement');
    await expect(summaries(page)).toHaveText(['LOYER']);
});

test('adds a simple rule, previewed, then applied at once to the existing transactions', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabRules'));
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();

    const modal = page.getByRole('dialog', { name: tr('addRuleTitle') });
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreviewIncomplete'));
    // One condition: no "all / at least one" choice, nothing to remove
    await expect(modal.getByRole('group', { name: tr('ruleMatch') })).toHaveCount(0);
    await expect(modal.getByRole('button', { name: tr('ruleConditionRemove', { number: 1 }) })).toHaveCount(0);
    await expect(condition(modal, 1).getByLabel(tr('ruleConditionValue'))).toBeFocused();
    await condition(modal, 1).getByLabel(tr('ruleConditionValue')).fill('boulangerie');
    await pickCategory(modal, 'Supermarché');
    // Counted once the typing stops, announced politely
    await expect(modal.locator('.rule-count')).toHaveAttribute('aria-live', 'polite');
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreview', { count: 1, categorized: 0 }));
    await expect(modal.locator('.rule-samples li')).toHaveCount(1);
    await expect(modal.locator('.rule-samples')).toContainText('CB BOULANGERIE PAUL');
    await modal.getByRole('button', { name: tr('save') }).click();

    await expect(page.locator('.toast')).toHaveText(tr('ruleSavedApplied', { count: 1 }));
    // Added after the others
    await byPriority(page);
    await expect(summaries(page)).toHaveText(['SUPERMARCHE', 'RESTAURANT', 'LOYER', 'SALAIRE', 'BOULANGERIE']);
    expect((await categories(api))('CB BOULANGERIE PAUL')).toBe(2);
});

test('refuses a rule whose condition has no value', async ({ adminPage: page }) => {
    await openTab(page, tr('tabRules'));
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();

    await page.getByRole('dialog').getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('ruleRequired'));
    await expect(page.getByRole('dialog')).toBeVisible();
});

test('refuses an invalid amount, with a message readable above the modal', async ({ adminPage: page }) => {
    await openTab(page, tr('tabRules'));
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();

    const modal = page.getByRole('dialog', { name: tr('addRuleTitle') });
    await condition(modal, 1).getByLabel(tr('ruleConditionField')).selectOption('amount');
    await condition(modal, 1).getByLabel(tr('ruleConditionAmount', { currency: '€' })).fill('dix');
    await pickCategory(modal, 'Supermarché');
    // No count for an amount that is not one
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreviewIncomplete'));
    await modal.getByRole('button', { name: tr('save') }).click();

    const toast = page.locator('.toast');
    // In the language of the portal (French), not the English message of the API (#366)
    await expect(toast).toHaveText(tr('apiErrors.rule_amount_invalid'));
    await expect(modal).toBeVisible();
    // In front of the modal and its blurred background (#364), not only in the page
    // (elementFromPoint skips it otherwise: a message does not catch the clicks)
    const inFront = await toast.evaluate(element => {
        const box = element.getBoundingClientRect();
        element.style.pointerEvents = 'auto';
        const found = element.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2));
        element.style.pointerEvents = '';
        return found;
    });
    expect(inFront).toBe(true);
});

test('modifies a rule, showing the transactions it matches', async ({ adminPage: page }) => {
    await openTab(page, tr('tabRules'));
    await byPriority(page);
    await rule(page, 'LOYER', 'Logement').click();

    const modal = page.getByRole('dialog', { name: tr('editRule') });
    await expect(condition(modal, 1).getByLabel(tr('ruleConditionValue'))).toHaveValue('LOYER');
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreview', { count: 3, categorized: 3 }));
    await expect(modal.getByLabel(tr('ruleNotifyLabel'))).toBeChecked();
    await expect(modal.getByLabel(tr('ruleEnabledLabel'))).toBeChecked();
    await expect(modal.getByLabel(tr('ruleEnabledLabel'))).toHaveAccessibleDescription(tr('ruleEnabledHelp'));
    // Its options as switches (#671)
    await expect(modal.getByRole('switch', { name: tr('ruleEnabledLabel') })).toBeChecked();
    await expect(modal.getByRole('switch', { name: tr('ruleNotifyLabel') })).toBeChecked();
    // Push or email, as the user chose: the option does not say push only
    await expect(modal.getByLabel('Envoyer une notification', { exact: true })).toBeVisible();

    await modal.getByLabel(tr('ruleNotifyLabel')).uncheck();
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(modal).toHaveCount(0);
    await expect(row(page, 'LOYER', 'Logement').locator('.rule-notify')).toHaveCount(0);
    await expect(row(page, 'LOYER', 'Logement')).not.toHaveClass(/rule-row-notify/);
});

test('a rule with several conditions, all of them or at least one, shown by its summary', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabRules'));
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();
    const modal = page.getByRole('dialog', { name: tr('addRuleTitle') });

    // Label starts with CB, amount < 50, debit
    await condition(modal, 1).getByLabel(tr('ruleConditionOperator')).selectOption('starts_with');
    await condition(modal, 1).getByLabel(tr('ruleConditionValue')).fill('cb');
    await modal.getByRole('button', { name: tr('ruleConditionAdd') }).click();
    await expect(condition(modal, 2).getByLabel(tr('ruleConditionField'))).toBeFocused();
    await condition(modal, 2).getByLabel(tr('ruleConditionField')).selectOption('amount');
    await condition(modal, 2).getByLabel(tr('ruleConditionOperator')).selectOption('<');
    await condition(modal, 2).getByLabel(tr('ruleConditionAmount', { currency: '€' })).fill('50');
    await modal.getByRole('button', { name: tr('ruleConditionAdd') }).click();
    await condition(modal, 3).getByLabel(tr('ruleConditionField')).selectOption('direction');
    // A direction has no comparison, its value is debit or credit
    await expect(condition(modal, 3).getByLabel(tr('ruleConditionOperator'))).toHaveCount(0);
    await expect(condition(modal, 3).getByLabel(tr('ruleConditionDirection'))).toHaveValue('debit');
    await pickCategory(modal, 'Supermarché');

    // Every condition: the bakery and the restaurant (whatever the other rules)
    const match = modal.getByRole('group', { name: tr('ruleMatch') });
    await expect(match.getByLabel(tr('ruleMatch_all'))).toBeChecked();
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreview', { count: 2, categorized: 0 }));
    // At least one: every expense
    // The conditions joined by "and", then "or" (#671)
    await expect(modal.locator('.rule-condition-joiner')).toHaveText([tr('ruleJoinerAll'), tr('ruleJoinerAll')]);
    await match.getByLabel(tr('ruleMatch_any')).check();
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreview', { count: 8, categorized: 2 }));
    await expect(modal.locator('.rule-condition-joiner')).toHaveText([tr('ruleJoinerAny'), tr('ruleJoinerAny')]);
    await match.getByLabel(tr('ruleMatch_all')).check();
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreview', { count: 2, categorized: 0 }));
    expect(await contrastProblems(page, tr('addRuleTitle'))).toEqual([]);

    await modal.getByRole('button', { name: tr('save') }).click();
    // Only the bakery: the restaurant stays with the RESTAURANT rule, placed before
    await expect(page.locator('.toast')).toHaveText(tr('ruleSavedApplied', { count: 1 }));
    const summary = `Libellé commence par « CB » et montant < ${euros(50)} et débit`;
    await expect(rule(page, summary, 'Supermarché')).toBeVisible();
    const category = await categories(api);
    expect([category('CB BOULANGERIE PAUL'), category('CB RESTAURANT LE PETIT ZINC')]).toEqual([2, 3]);

    // Opened again: its conditions; one removed, the focus on the condition at its place
    await rule(page, summary, 'Supermarché').click();
    const edit = page.getByRole('dialog', { name: tr('editRule') });
    await expect(condition(edit, 2).getByLabel(tr('ruleConditionAmount', { currency: '€' }))).toHaveValue('50.00');
    await expect(condition(edit, 2).getByLabel(tr('ruleConditionOperator'))).toHaveValue('<');
    await edit.getByRole('button', { name: tr('ruleConditionRemove', { number: 2 }) }).click();
    await expect(edit.locator('fieldset.rule-condition')).toHaveCount(2);
    await expect(condition(edit, 2).getByLabel(tr('ruleConditionField'))).toBeFocused();
    await expect(condition(edit, 2).getByLabel(tr('ruleConditionField'))).toHaveValue('direction');
    await edit.getByRole('button', { name: tr('save') }).click();
    await expect(rule(page, 'Libellé commence par « CB » et débit', 'Supermarché')).toBeVisible();

    const saved = (await (await api.get('/api/rule')).json()).at(-1);
    expect([saved.match, saved.conditions]).toEqual(['all', [
        { field: 'label', operator: 'starts_with', value: 'CB' }, { field: 'direction', operator: '=', value: 'debit' }
    ]]);
});

test('changes the order of the rules with the keyboard, saved for the household', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabRules'));
    await byPriority(page);
    const up = page.getByRole('button', { name: tr('ruleMoveUpOf', { rule: 'SALAIRE' }) });
    await expect(up).toHaveAccessibleDescription(tr('ruleOrderHelp'));
    const announcement = page.locator('.tab-panel [aria-live="polite"]').filter({ hasText: /\S/ });

    // SALAIRE up by one place: the focus stays on its button, its place announced
    await up.focus();
    await page.keyboard.press('Enter');
    await expect(announcement).toHaveText(tr('ruleMoved', { rule: 'SALAIRE', position: 3, count: 4 }));
    await expect(summaries(page)).toHaveText(['SUPERMARCHE', 'RESTAURANT', 'SALAIRE', 'LOYER']);
    await expect(up).toBeFocused();
    await page.keyboard.press('Space');
    await expect(announcement).toHaveText(tr('ruleMoved', { rule: 'SALAIRE', position: 2, count: 4 }));
    await page.keyboard.press('Enter');
    await expect(announcement).toHaveText(tr('ruleMoved', { rule: 'SALAIRE', position: 1, count: 4 }));
    await expect(summaries(page)).toHaveText(['SALAIRE', 'SUPERMARCHE', 'RESTAURANT', 'LOYER']);
    // At the top, its "up" button disabled: the focus goes to its "down" button
    await expect(up).toBeDisabled();
    await expect(page.getByRole('button', { name: tr('ruleMoveDownOf', { rule: 'SALAIRE' }) })).toBeFocused();

    // LOYER down... it is the last one; RESTAURANT down instead
    await page.getByRole('button', { name: tr('ruleMoveDownOf', { rule: 'RESTAURANT' }) }).click();
    await expect(summaries(page)).toHaveText(['SALAIRE', 'SUPERMARCHE', 'LOYER', 'RESTAURANT']);

    // Saved: the API and a new load of the tab give the same order
    await expect.poll(async () => (await (await api.get('/api/rule')).json()).map(r => r.conditions[0].value))
        .toEqual(['SALAIRE', 'SUPERMARCHE', 'LOYER', 'RESTAURANT']);
    await page.reload();
    await openTab(page, tr('tabRules'));
    await expect(summaries(page)).toHaveText(['SALAIRE', 'SUPERMARCHE', 'LOYER', 'RESTAURANT']);
});

test('drags a rule by its handle to another place, saved for the household (#694)', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabRules'));
    await byPriority(page);
    await row(page, 'SALAIRE', 'Salaire').scrollIntoViewIfNeeded();
    const handle = await row(page, 'SALAIRE', 'Salaire').locator('.rule-drag').boundingBox();
    const target = await page.locator('.rule-row').first().boundingBox();
    await page.mouse.move(handle.x + handle.width / 2, handle.y + handle.height / 2);
    await page.mouse.down();
    await page.mouse.move(handle.x + handle.width / 2, target.y + 4, { steps: 12 });
    await expect(page.locator('.rule-row-dragging')).toHaveCount(1);
    expect(await contrastProblems(page, tr('ruleDrag'))).toEqual([]);
    await page.mouse.up();
    await expect(page.locator('.rule-row-dragging')).toHaveCount(0);
    await expect(summaries(page)).toHaveText(['SALAIRE', 'SUPERMARCHE', 'RESTAURANT', 'LOYER']);
    await expect.poll(async () => (await (await api.get('/api/rule')).json()).map(r => r.conditions[0].value))
        .toEqual(['SALAIRE', 'SUPERMARCHE', 'RESTAURANT', 'LOYER']);
    // No handle while the list is filtered: the order of a part of the rules means nothing
    await page.getByPlaceholder(tr('ruleFilterPlaceholder')).fill('SAL');
    await expect(page.locator('.rule-drag')).toHaveCount(0);
});

test('a rule on the account and the day of the month (#694)', async ({ adminPage: page, api }) => {
    const [account] = await (await api.get('/api/bank')).json();
    await openTab(page, tr('tabRules'));
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();
    const modal = page.getByRole('dialog', { name: tr('addRuleTitle') });
    await condition(modal, 1).getByLabel(tr('ruleConditionField')).selectOption('account');
    await condition(modal, 1).getByLabel(tr('ruleConditionAccount')).selectOption(account.bankId);
    await modal.getByRole('button', { name: tr('ruleConditionAdd') }).click();
    await condition(modal, 2).getByLabel(tr('ruleConditionField')).selectOption('day');
    await condition(modal, 2).getByLabel(tr('ruleConditionOperator')).selectOption('<=');
    await condition(modal, 2).getByLabel(tr('ruleConditionDay')).selectOption('31');
    await expect(modal.locator('.rule-count')).toBeVisible();
    expect(await contrastProblems(page, tr('addRuleTitle'))).toEqual([]);
    await pickCategory(modal, 'Supermarché');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(page.getByRole('button', { name: new RegExp(`${tr('ruleSummaryDay', { operator: '≤', day: 31 })}`) })).toBeVisible();
    const saved = (await (await api.get('/api/rule')).json()).at(-1);
    expect(saved.conditions).toEqual([{ field: 'account', operator: '=', value: account.bankId }, { field: 'day', operator: '<=', value: 31 }]);
});

test('disables a rule and enables it again from the list, with the keyboard', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabRules'));
    await byPriority(page);
    const toggle = page.getByRole('switch', { name: tr('ruleEnabledOf', { rule: 'LOYER' }) });

    await toggle.focus();
    await page.keyboard.press('Space');
    await expect(page.locator('.toast')).toHaveText(tr('ruleDisabledToast'));
    await expect(toggle).not.toBeChecked();
    await expect(row(page, 'LOYER', 'Logement')).toHaveClass(/rule-row-disabled/);
    await expect(row(page, 'LOYER', 'Logement').locator('.rule-state')).toHaveText(tr('ruleStateDisabled'));
    expect(Number((await (await api.get('/api/rule')).json()).find(r => r.conditions[0].value === 'LOYER').enabled)).toBe(0);
    expect(await contrastProblems(page, `${tr('tabRules')} (${tr('ruleStateDisabled')})`)).toEqual([]);

    // Enabled again: applied at once (the rents kept their category meanwhile)
    await toggle.focus();
    await page.keyboard.press('Space');
    await expect(page.locator('.toast')).toHaveText(tr('ruleEnabledApplied', { count: 0 }));
    await expect(toggle).toBeChecked();
    await expect(row(page, 'LOYER', 'Logement')).not.toHaveClass(/rule-row-disabled/);
});

test('deletes a rule', async ({ adminPage: page }) => {
    await openTab(page, tr('tabRules'));
    await rule(page, 'SALAIRE', 'Salaire').click();

    await page.getByRole('dialog').getByRole('button', { name: tr('deleteRule') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('ruleDeleted'));
    await expect(rule(page, 'SALAIRE', 'Salaire')).toHaveCount(0);
    await expect(page.getByRole('heading', { name: tr('rulesCount', { count: 3 }), exact: true })).toBeVisible();
});

test('applies all the rules to the whole history', async ({ adminPage: page }) => {
    await openTab(page, tr('tabRules'));
    await applyRules(page, 'applyRulesHelp');

    await expect(page.locator('.toast')).toHaveText(tr('rulesApplied', { count: 0 }));
});

test('a category chosen by hand is never overwritten by the rules (#341)', async ({ adminPage: page, api }) => {
    // Uncategorized, put by hand in Restaurant
    const transaction = page.locator('.transaction-item').filter({ hasText: 'CB BOULANGERIE PAUL' });
    await pickCategory(transaction, 'Restaurant');
    await expect(transaction.locator('.category-chip')).toHaveText('Restaurant');

    // A rule that matches it then leaves it there, as the resynchronization does
    const created = await (await api.post('/api/category/keyword', { data: { keyword: 'BOULANGERIE', category: 1 } })).json();
    expect(created.applied).toBe(0);
    await openTab(page, tr('tabRules'));
    await applyRules(page, 'applyRulesHelp');
    await expect(page.locator('.toast')).toHaveText(tr('rulesApplied', { count: 0 }));

    const { month, year } = currentMonth();
    const transactions = await (await api.get(`/api/transaction?month=${month}&year=${year}`)).json();
    const bakery = transactions.find(t => t.label === 'CB BOULANGERIE PAUL');
    expect([Number(bakery.category), bakery.category_source]).toEqual([3, 'manual']);
});

test('keeps the existing categories: the rules only categorize the uncategorized transactions', async ({ adminPage: page, api }) => {
    await openTab(page, tr('tabRules'));
    const toggle = page.getByRole('switch', { name: tr('rulesKeepCategorized') });
    await expect(toggle).not.toBeChecked();
    await expect(page.getByText(tr('rulesKeepCategorizedOffHelp'))).toBeVisible();

    await page.locator('.rules-switch-row label.toggle-switch').click();
    await expect(page.locator('.toast')).toHaveText(tr('rulesKeepCategorizedOn'));
    await expect(toggle).toBeChecked();
    await expect(page.getByText(tr('rulesKeepCategorizedOnHelp'))).toBeVisible();

    // "CB" is in every card label: only "CB BOULANGERIE PAUL", uncategorized, takes the rule
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();
    const modal = page.getByRole('dialog', { name: tr('addRuleTitle') });
    await expect(modal.getByText(tr('ruleAppliesToUncategorized'))).toBeVisible();
    await condition(modal, 1).getByLabel(tr('ruleConditionValue')).fill('CB');
    await pickCategory(modal, 'Supermarché');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('ruleSavedApplied', { count: 1 }));

    const category = await categories(api);
    expect([category('CB BOULANGERIE PAUL'), category('CB SUPERMARCHE CASINO'), category('CB RESTAURANT LE PETIT ZINC')]).toEqual([2, 2, 3]);

    await applyRules(page, 'applyRulesHelpUncategorized');
    await expect(page.locator('.toast')).toHaveText(tr('rulesAppliedUncategorized', { count: 0 }));

    // Kept after a reload
    await page.reload();
    await openTab(page, tr('tabRules'));
    await expect(page.getByRole('switch', { name: tr('rulesKeepCategorized') })).toBeChecked();
});

test('a refused change of the switch shows it again as it was', async ({ adminPage: page }) => {
    await page.route('**/api/category/keyword/settings', route => (route.request().method() === 'PUT'
        ? route.fulfill({ status: 403, json: { error: 'Forbidden - Administrator only' } })
        : route.continue()));
    await openTab(page, tr('tabRules'));
    const toggle = page.getByRole('switch', { name: tr('rulesKeepCategorized') });
    await expect(toggle).not.toBeChecked();

    await page.locator('.rules-switch-row label.toggle-switch').click();
    // An answer without error_code (older server): its English message, as is (#366)
    await expect(page.locator('.toast')).toHaveText('Forbidden - Administrator only');
    // Back to its position, not left where it was clicked (#342)
    await expect(toggle).not.toBeChecked();
    await expect(page.getByText(tr('rulesKeepCategorizedOffHelp'))).toBeVisible();
});

test('a refused move puts the rules back in their order', async ({ adminPage: page }) => {
    await page.route('**/api/rule/order', route => route.fulfill({ status: 409, json: { error: 'The rules with conditions need the pending database migrations', error_code: 'rule_migration' } }));
    await openTab(page, tr('tabRules'));
    await byPriority(page);
    await page.getByRole('button', { name: tr('ruleMoveUpOf', { rule: 'SALAIRE' }) }).click();
    await expect(page.locator('.toast')).toHaveText(tr('apiErrors.rule_migration'));
    await expect(summaries(page)).toHaveText(['SUPERMARCHE', 'RESTAURANT', 'LOYER', 'SALAIRE']);
});

test('two rules with the same keyword, one with an amount: placed first, PAYPAL of 10 € goes to Spotify', async ({ adminPage: page, api }) => {
    // Two PayPal payments of the month, uncategorized, and a Spotify category
    const now = new Date();
    const date = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
    for (const [label, amount] of [['PAYPAL SPOTIFY', -10], ['PAYPAL EBAY', -42.5]]) {
        expect((await api.post('/api/transaction', { data: { account: 1, date, label, amount } })).ok()).toBe(true);
    }
    expect((await api.post('/api/category', { data: { name: 'Spotify', type: 'DEBIT' } })).ok()).toBe(true);
    await openTab(page, tr('tabRules'));

    // PAYPAL, any amount: Supermarché
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();
    let modal = page.getByRole('dialog', { name: tr('addRuleTitle') });
    await condition(modal, 1).getByLabel(tr('ruleConditionValue')).fill('PAYPAL');
    await expect(condition(modal, 1).getByLabel(tr('ruleConditionValue'))).toHaveAccessibleDescription(tr('ruleConditionsHelp'));
    await pickCategory(modal, 'Supermarché');
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('ruleSavedApplied', { count: 2 }));

    // PAYPAL of 10 €: Spotify, added after the rule without amount but placed before it
    await page.getByRole('button', { name: tr('addRuleTitle') }).click();
    modal = page.getByRole('dialog', { name: tr('addRuleTitle') });
    await condition(modal, 1).getByLabel(tr('ruleConditionValue')).fill('PAYPAL');
    await modal.getByRole('button', { name: tr('ruleConditionAdd') }).click();
    await condition(modal, 2).getByLabel(tr('ruleConditionField')).selectOption('amount');
    await condition(modal, 2).getByLabel(tr('ruleConditionAmount', { currency: '€' })).fill('10');
    await pickCategory(modal, 'Spotify');
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreview', { count: 1, categorized: 0 }));
    await modal.getByRole('button', { name: tr('save') }).click();
    await expect(page.locator('.toast')).toHaveText(tr('ruleSavedApplied', { count: 1 }));

    // Listed compactly with its amount, readable at rest and on hover
    const withAmount = rule(page, `PAYPAL · ${euros(10)}`, 'Spotify');
    await expect(withAmount).toContainText(`PAYPAL · ${euros(10)}`);
    await expect(rule(page, 'PAYPAL', 'Supermarché')).toBeVisible();
    expect(await contrastProblems(page, tr('tabRules'))).toEqual([]);

    // Placed before the rule without amount, and applied at once: Spotify wins
    await byPriority(page);
    const order = await summaries(page).allTextContents();
    expect(order.indexOf(`PAYPAL · ${euros(10)}`)).toBeLessThan(order.indexOf('PAYPAL'));

    const spotify = (await (await api.get('/api/category')).json()).find(c => c.name === 'Spotify');
    const category = await categories(api);
    expect([category('PAYPAL SPOTIFY'), category('PAYPAL EBAY')]).toEqual([Number(spotify.id), 2]);

    // Opened again: its amount in the field
    await withAmount.click();
    modal = page.getByRole('dialog', { name: tr('editRule') });
    await expect(condition(modal, 2).getByLabel(tr('ruleConditionAmount', { currency: '€' }))).toHaveValue('10.00');
    await expect(modal.locator('.rule-count')).toContainText(tr('rulePreview', { count: 1, categorized: 1 }));
});
