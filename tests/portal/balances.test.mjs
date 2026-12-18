// Balances of the synchronized accounts on the home page (portal/modules/balancesModule.js, #652)
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { balanceTotals, createBalancesModule, syncedBalances } from '../../portal/modules/balancesModule.js';

const ACCOUNTS = [
    { bankId: '111@bnp', account_number: '111', bank_name: 'bnp', label: 'Compte joint', manual: false, balance: -42.1, currency: 'EUR', balance_at: '2026-12-18 08:00:00' },
    { bankId: '222@bnp', account_number: '222', bank_name: 'bnp', label: null, manual: false, balance: 1000, currency: null, balance_at: '2026-12-18 08:00:00' },
    { bankId: '333@bnp', account_number: '333', bank_name: 'bnp', label: 'Jamais lu', manual: false, balance: null, currency: null, balance_at: null },
    { bankId: 'cash@manual', account_number: 'cash', bank_name: 'manual', label: 'Espèces', manual: true, balance: 12, currency: 'EUR', balance_at: null },
    { bankId: '444@wise', account_number: '444', bank_name: 'wise', label: 'Dollars', manual: false, balance: 10.5, currency: 'USD', balance_at: null },
];

test('syncedBalances keeps the synchronized accounts with a balance, named by their label or number', () => {
    assert.deepEqual(syncedBalances(ACCOUNTS).map(a => [a.bankId, a.name, a.balance, a.currency]), [
        ['111@bnp', 'Compte joint', -42.1, 'EUR'],
        ['222@bnp', '222', 1000, null],
        ['444@wise', 'Dollars', 10.5, 'USD'],
    ]);
    // An older server (no balance field), no answer
    assert.deepEqual(syncedBalances([{ bankId: '1@a', manual: false }]), []);
    assert.deepEqual(syncedBalances(null), []);
});

test('balanceTotals adds the balances by currency, the instance one for an account without', () => {
    assert.deepEqual(balanceTotals(syncedBalances(ACCOUNTS), 'EUR'), [
        { currency: 'EUR', total: 957.9 },
        { currency: 'USD', total: 10.5 },
    ]);
    // One account: its balance is the total
    assert.deepEqual(balanceTotals(syncedBalances(ACCOUNTS.slice(0, 1)), 'EUR'), []);
});

test('loadBalances reads GET /bank and keeps the balances shown when it fails', async () => {
    let api = { async fetchAccounts() { return ACCOUNTS; } };
    const module = createBalancesModule(() => api);
    const context = { ...module.data(), currency: 'EUR' };
    Object.assign(context, module.methods);
    await context.loadBalances();
    assert.equal(module.computed.accountBalances.call(context).length, 3);

    api = { async fetchAccounts() { throw new Error('down'); } };
    const warn = console.warn;
    console.warn = () => {};
    try {
        await context.loadBalances();
    } finally {
        console.warn = warn;
    }
    assert.equal(context.balanceAccounts, ACCOUNTS);
});

test('formatBalance writes the symbol of the currency of the account', () => {
    const module = createBalancesModule(() => null);
    const context = {
        currency: 'EUR', currencySymbol: '€', intlLocale: 'en-US',
        formatAmount: amount => amount.toFixed(2),
    };
    assert.equal(module.methods.formatBalance.call(context, -42.1, 'EUR'), '-42.10 €');
    assert.equal(module.methods.formatBalance.call(context, 10.5, null), '10.50 €');
    assert.equal(module.methods.formatBalance.call(context, 10.5, 'USD'), '10.50 $');
});
