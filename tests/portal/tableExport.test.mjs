// Data of the trends charts as a table and its exports (portal/utils/tableExport.js,
// portal/modules/trendTablesModule.js)
import './setup.mjs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { toCsv, toXlsx, columnLetters, sheetName, exportFileName, decimalSeparator } from '../../portal/utils/tableExport.js';
import { readZip } from '../../portal/utils/zip.js';
import { createTrendTablesModule, TREND_TABLES } from '../../portal/modules/trendTablesModule.js';

const COLUMNS = [
    { label: 'Mois', type: 'month' },
    { label: 'Catégorie', type: 'text' },
    { label: 'Montant', type: 'amount' },
    { label: 'Taux (%)', type: 'number' }
];
const ROWS = [
    ['2026-09', 'Alimentation', 1234.5, 12],
    ['2026-10', '=HYPERLINK("x")', -20, null]
];

const text = bytes => new TextDecoder().decode(bytes);

test('the CSV follows the separators of the language and never starts a formula', () => {
    assert.equal(decimalSeparator('fr-FR'), ',');
    assert.equal(decimalSeparator('en-US'), '.');
    assert.equal(toCsv(COLUMNS, ROWS, 'fr-FR'),
        'Mois;Catégorie;Montant;Taux (%)\r\n'
        + '2026-09;Alimentation;1234,50;12\r\n'
        + '2026-10;"\'=HYPERLINK(""x"")";-20,00;\r\n');
    assert.equal(toCsv(COLUMNS, ROWS, 'en-US'),
        'Mois,Catégorie,Montant,Taux (%)\r\n'
        + '2026-09,Alimentation,1234.50,12\r\n'
        + '2026-10,"\'=HYPERLINK(""x"")",-20.00,\r\n');
    // A separator inside a text is quoted
    assert.equal(toCsv([{ label: 'a;b', type: 'text' }], [], 'fr-FR'), '"a;b"\r\n');
});

test('the Excel file holds one sheet with numbers and inline texts', async () => {
    const files = await readZip(await toXlsx('Flux: entrées/sorties', COLUMNS, ROWS, new Date(2026, 9, 1)));
    const byName = Object.fromEntries(files.map(file => [file.name, text(file.data)]));
    assert.deepEqual(Object.keys(byName).sort(), [
        '[Content_Types].xml', '_rels/.rels', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml'
    ]);
    assert.match(byName['xl/workbook.xml'], /<sheet name="Flux entrées sorties"/);
    const sheet = byName['xl/worksheets/sheet1.xml'];
    assert.match(sheet, /<c r="A1" t="inlineStr" s="1"><is><t xml:space="preserve">Mois<\/t><\/is><\/c>/);
    assert.match(sheet, /<c r="C2" s="2"><v>1234.5<\/v><\/c>/);
    assert.match(sheet, /<c r="D2"><v>12<\/v><\/c>/);
    // A text is never a formula, the XML is escaped, an empty cell is left out
    assert.match(sheet, /<c r="B3" t="inlineStr"><is><t xml:space="preserve">=HYPERLINK\(&quot;x&quot;\)<\/t><\/is><\/c>/);
    assert.doesNotMatch(sheet, /r="D3"/);
    assert.doesNotMatch(sheet, /<f>/);
});

test('columns, sheet and file names', () => {
    assert.deepEqual([0, 25, 26, 27, 701, 702].map(columnLetters), ['A', 'Z', 'AA', 'AB', 'ZZ', 'AAA']);
    assert.equal(sheetName('a'.repeat(40)).length, 31);
    assert.equal(sheetName('[*?]'), 'Data');
    assert.equal(exportFileName('Taux d\'épargne mensuel', '2026-01_2026-12', 'xlsx'), 'carbure-taux-d-epargne-mensuel-2026-01_2026-12.xlsx');
    assert.equal(exportFileName('', '', 'csv'), 'carbure-data.csv');
});

/** `this` of the portal for the table methods, with the data of a period of two months */
function context() {
    const module = createTrendTablesModule();
    const self = {
        ...module.data(),
        ...module.methods,
        t: key => key,
        intlLocale: 'fr-FR',
        formatMonth: month => `m${month}`,
        formatAmount: amount => amount.toFixed(2),
        trendsSeries: [{ key: 'credit', label: 'trendsCredit' }, { key: 'debit', label: 'trendsDebit' }, { key: 'offBudget', label: 'trendsOffBudget' }],
        trends: [
            { month: '2026-09', credit: 2000, debit: 1500, offBudget: -100, planned: 1600, savings: 400 },
            { month: '2026-10', credit: 0, debit: 300, offBudget: 0, planned: 1600, savings: -300 }
        ],
        monthSavingsRate: month => month.credit > 0 ? Math.round(month.savings / month.credit * 100) : null,
        trendsPeriodLabels: { current: 'sept. – oct.', compare: 'juil. – août' },
        trendsComparison: [{ key: 'credit', label: 'trendsCredit', current: 2000, compare: 1800 }],
        trendCategories: { months: ['2026-09', '2026-10'] },
        trendCategoryVisible: [{ id: 1, name: 'Alimentation', amounts: [300, 250] }, { id: 2, name: 'Logement', amounts: [800, null] }],
        trendCharts: [{ key: 'category-1', series: [{ month: '2026-09', amount: 300, planned: null }, { month: '2026-10', amount: 250, planned: 280 }] }],
        trendChartTitle: () => ({ name: 'Alimentation' })
    };
    // The computed property, read again after each change of key
    Object.defineProperty(self, 'trendTable', { get: () => module.computed.trendTable.call(self) });
    return self;
}

test('each chart of the tab has its table, from the data shown', () => {
    const self = context();
    assert.deepEqual(TREND_TABLES, ['flows', 'savings', 'rate', 'comparison', 'categories']);
    assert.equal(self.trendTable, null);

    self.openTrendTable('flows');
    assert.equal(self.trendTable.title, 'trendsFlowsTitle');
    assert.equal(self.trendTable.period, '2026-09_2026-10');
    assert.deepEqual(self.trendTable.rows, [['2026-09', 2000, 1500, -100, 1600, 400, 20], ['2026-10', 0, 300, 0, 1600, -300, null]]);

    self.openTrendTable('savings');
    assert.deepEqual(self.trendTable.rows, [['2026-09', 400], ['2026-10', -300]]);

    self.openTrendTable('rate');
    assert.deepEqual(self.trendTable.rows[0], ['2026-09', 20, 400, 2000]);

    self.openTrendTable('comparison');
    assert.deepEqual(self.trendTable.columns.map(c => c.label), ['trendTableMeasure', 'sept. – oct.', 'juil. – août', 'trendTableDifference']);
    assert.deepEqual(self.trendTable.rows, [['trendsCredit', 2000, 1800, 200]]);

    self.openTrendTable('categories');
    assert.deepEqual(self.trendTable.columns.map(c => c.label), ['monthLabel', 'Alimentation', 'Logement', 'trendCategoriesTotal']);
    assert.deepEqual(self.trendTable.rows, [['2026-09', 300, 800, 1100], ['2026-10', 250, 0, 250]]);

    // A custom chart: the budget column only when a month has one
    self.openTrendTable('category-1');
    assert.equal(self.trendTable.title, 'Alimentation');
    assert.deepEqual(self.trendTable.rows, [['2026-09', 300, null], ['2026-10', 250, 280]]);

    // A custom chart removed meanwhile: nothing to show
    self.openTrendTable('insight-9');
    assert.equal(self.trendTable, null);
    self.closeTrendTable();
    assert.equal(self.trendTableKey, null);
});

test('the cells of the table are written in the language of the user', () => {
    const self = context();
    assert.equal(self.trendTableCell('2026-09', 'month'), 'm2026-09');
    assert.equal(self.trendTableCell(12.5, 'amount'), '12.50');
    assert.equal(self.trendTableCell(1234, 'number'), new Intl.NumberFormat('fr-FR').format(1234));
    assert.equal(self.trendTableCell(null, 'number'), '–');
    assert.equal(self.trendTableCell('Mesure', 'text'), 'Mesure');
});
