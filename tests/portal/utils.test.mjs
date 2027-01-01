// utils/formatters.js and utils/categoryIcons.js
import './setup.mjs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { formatAmount, currencySymbol, formatDate, formatShortDate, getTransactionIcon, transactionTypeKey, getInsightIcon, isDebugMode } from '../../portal/utils/formatters.js';
import { materialIconFor, cssColorFor, badgeStyle, CATEGORY_ICONS, CATEGORY_COLORS } from '../../portal/utils/categoryIcons.js';

const spaces = text => text.replace(/\s/g, ' ');

test('formatAmount: two decimals in the locale', () => {
    assert.equal(spaces(formatAmount(1234.5, 'fr')), '1 234,50');
    assert.equal(formatAmount(-6.8, 'en'), '-6.80');
    assert.equal(formatAmount('82.4', 'en'), '82.40');
});

test('currencySymbol: the symbol of the currency in the locale, else its code', () => {
    assert.equal(currencySymbol('EUR', 'fr-FR'), '€');
    assert.equal(currencySymbol('USD', 'fr-FR'), '$');
    assert.equal(currencySymbol('GBP', 'en-US'), '£');
    assert.equal(currencySymbol('CHF', 'fr-FR'), 'CHF');
    assert.equal(currencySymbol('not a currency', 'fr-FR'), 'not a currency');
});

test('formatDate: ISO dates and MySQL datetimes', () => {
    assert.equal(formatDate('2026-10-03', 'fr'), '03 octobre 2026');
    // MySQL datetime: a space instead of the T
    assert.equal(formatDate('2026-10-03 15:00:00', 'en'), 'October 03, 2026');
});

test('formatShortDate: day and short month, the year only when not the current one', () => {
    const now = new Date('2026-12-20T08:00:00');
    assert.equal(formatShortDate('2026-12-18 15:00:00', 'fr', now), '18 déc.');
    assert.equal(formatShortDate('2026-12-18', 'en', now), 'Dec 18');
    assert.equal(formatShortDate('2025-12-18', 'fr', now), '18 déc. 2025');
});

test('getTransactionIcon: icon of the type of operation', () => {
    assert.equal(getTransactionIcon(7), 'credit_card');
    assert.equal(getTransactionIcon('1'), 'compare_arrows');
    assert.equal(getTransactionIcon(99), 'payment');
});

test('transactionTypeKey: name of the type, the unknown one for a type without a name', () => {
    assert.equal(transactionTypeKey(2), 'transactionTypes.2');
    assert.equal(transactionTypeKey('12'), 'transactionTypes.12');
    assert.equal(transactionTypeKey(0), 'transactionTypes.0');
    // Woob types Carbure does not name, missing or broken values
    for (const type of [10, 11, 13, 99, -1, 1.5, '', ' ', null, undefined, 'abc']) {
        assert.equal(transactionTypeKey(type), 'transactionTypes.0', String(type));
    }
});

test('transactionTypeKey: every key it gives has a name in every locale', () => {
    for (const locale of ['fr', 'en', 'de', 'es', 'it', 'pt']) {
        const types = JSON.parse(readFileSync(new URL(`../../portal/i18n/${locale}.json`, import.meta.url), 'utf8')).transactionTypes;
        for (let type = -1; type <= 20; type++) {
            const key = transactionTypeKey(type).split('.')[1];
            assert.ok(types[key], `${locale}: transactionTypes.${key}`);
        }
    }
});

test('getInsightIcon: icon from the name, a default one otherwise', () => {
    assert.equal(getInsightIcon('EPARGNE'), 'savings');
    assert.equal(getInsightIcon('Loyer'), 'insights');
});

test('isDebugMode: ?debug=true', () => {
    window.location.search = '?debug=true';
    assert.equal(isDebugMode(), true);
    window.location.search = '?debug=1';
    assert.equal(isDebugMode(), false);
    window.location.search = '';
});

test('materialIconFor: Material names, SF Symbols of the iOS app, default icon', () => {
    const available = name => /^[a-z_]+$/.test(name);
    assert.equal(materialIconFor('shopping_cart', available), 'shopping_cart');
    assert.equal(materialIconFor('house', () => false), 'category');
    assert.equal(materialIconFor('house', name => name === 'home'), 'home');
    // Variants of an SF Symbol
    assert.equal(materialIconFor('car.fill', name => name === 'directions_car'), 'directions_car');
    assert.equal(materialIconFor('', available), 'category');
    assert.equal(materialIconFor('  ', available), 'category');
    assert.equal(materialIconFor('unknown.symbol', name => name !== 'unknown.symbol'), 'category');
});

test('cssColorFor: hex, SwiftUI names, CSS names', () => {
    assert.equal(cssColorFor('#9e9e9e'), '#9e9e9e');
    assert.equal(cssColorFor('Teal'), '#30b0c7');
    assert.equal(cssColorFor('tomato'), 'tomato');
    assert.equal(cssColorFor('notacolor'), null);
    assert.equal(cssColorFor('red; background: url(x)'), null);
    assert.equal(cssColorFor(''), null);
    assert.equal(cssColorFor(null), null);
});

test('badgeStyle: the color on a light tint of it, lightened by the dark theme', () => {
    assert.deepEqual(badgeStyle('#ff0000'), {
        // --category-ink: 100% (the color itself) in the light theme, 60% in the dark one
        color: 'color-mix(in srgb, #ff0000 var(--category-ink, 100%), white)',
        background: 'color-mix(in srgb, #ff0000 14%, transparent)'
    });
});

test('the colors and icons offered for the categories are understood by the portal', () => {
    for (const color of CATEGORY_COLORS) {
        assert.ok(cssColorFor(color), color);
    }
    assert.ok(CATEGORY_ICONS.length > 20);
    assert.equal(new Set(CATEGORY_ICONS).size, CATEGORY_ICONS.length);
});
