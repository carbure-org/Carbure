import test from 'node:test';
import assert from 'node:assert/strict';
import { createRecurringModule, suggestionForm, transactionForm } from '../../portal/modules/recurringModule.js';

const suggestion = { label: 'PRLV SEPA EDF 12 ', last: '2026-02-27', day: 31, amount: -60.5, average: -61, variable: false, category: 3 };

test('recurring: the form of a suggestion, its usual day in the month of the last one', () => {
    const form = suggestionForm(suggestion);
    assert.deepEqual([form.label, form.match, form.direction, form.start_date, form.amount, form.category],
        ['PRLV SEPA EDF 12', 'label', 'debit', '2026-02-28', 60.5, 3]);
    assert.equal(suggestionForm({ ...suggestion, variable: true }).amount, '');
});

test('recurring: the form made from a transaction', () => {
    const form = transactionForm({ label: 'VIR SALAIRE', date: '2026-03-28', amount: '2200.00', category: '4' });
    assert.deepEqual([form.direction, form.start_date, form.amount, form.category], ['credit', '2026-03-28', 2200, 4]);
});

test('recurring: late series first, then by due date, the ended ones last; the ignored ones apart', () => {
    const { computed } = createRecurringModule(() => null);
    const series = [
        { label: 'ended', status: 'confirmed', late: null, next: null },
        { label: 'later', status: 'confirmed', late: null, next: '2026-05-01' },
        { label: 'late', status: 'confirmed', late: '2026-04-10', next: '2026-05-10' },
        { label: 'soon', status: 'confirmed', late: null, next: '2026-04-20' },
        { label: 'no', status: 'ignored', late: null, next: null }
    ];
    const context = { recurringList: { series } };
    assert.deepEqual(computed.savedRecurring.call(context).map(s => s.label), ['late', 'soon', 'later', 'ended']);
    assert.deepEqual(computed.ignoredRecurring.call(context).map(s => s.label), ['no']);
});

test('recurring: an ignored suggestion is saved as such, an empty amount or end is sent as null', async () => {
    const sent = [];
    const api = { createRecurring: async s => sent.push(s), updateRecurring: async s => sent.push(s) };
    const { methods } = createRecurringModule(() => api);
    const context = { ...methods, t: key => key, showToast: () => {}, reloadRecurring: async () => {} };
    await context.ignoreSuggestion({ ...suggestion, variable: true });
    assert.deepEqual([sent[0].status, sent[0].amount, sent[0].end_date], ['ignored', null, null]);

    context.recurringForm = { ...suggestionForm(suggestion), id: 7 };
    context.showRecurringModal = true;
    await context.saveRecurring();
    assert.deepEqual([sent[1].id, sent[1].amount], [7, 60.5]);
    assert.equal(context.showRecurringModal, false);
});

test('recurring: the amount and the badge', () => {
    const { methods } = createRecurringModule(() => null);
    assert.equal(methods.recurringAmount({ amount: 10, direction: 'debit' }), -10);
    assert.equal(methods.recurringAmount({ amount: null, last: { amount: -12 } }), -12);
    assert.equal(methods.recurringAmount({ amount: null, last: null }), null);
    const context = { t: key => key, recurring: [{ ids: [1], frequency: 'quarterly' }, { ids: [2], frequency: 'monthly' }] };
    assert.equal(methods.recurringBadge.call(context, { id: '1' }), 'recurringFrequency_quarterly');
    assert.equal(methods.recurringBadge.call(context, { id: 2 }), 'recurringBadge');
});
