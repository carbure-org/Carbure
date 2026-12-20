/**
 * Trend Tables Module
 *
 * The data of each chart of the Trends tab as a table, in a modal opened by the table
 * button of the chart, and its export to CSV or Excel (.xlsx), written in the browser from
 * the data already loaded (utils/tableExport.js).
 *
 * Charts: `flows`, `savings`, `rate`, `comparison`, `categories` and the custom charts
 * (by their key, trendChartKey()).
 *
 * @module trendTablesModule
 */

import { csvBlob, toXlsx, exportFileName, downloadFile } from '../utils/tableExport.js';

/** Charts of the tab with a table of their own (the custom charts go by their key) */
export const TREND_TABLES = ['flows', 'savings', 'rate', 'comparison', 'categories'];

/**
 * Creates the trend tables module
 * @returns {Object} Vue mixin
 */
export function createTrendTablesModule() {
    return {
        data() {
            return {
                // Chart whose table is open (null: closed)
                trendTableKey: null,
                exportingTrendTable: false
            };
        },

        computed: {
            /**
             * Table of the open chart, from the data shown (follows a change of period)
             * @returns {{title: string, columns: Array<{label: string, type: string}>, rows: Array<Array<*>>, period: string}|null}
             */
            trendTable() {
                const key = this.trendTableKey;
                if (key === null) {
                    return null;
                }
                const builders = {
                    flows: this.flowsTable,
                    savings: this.savingsTable,
                    rate: this.rateTable,
                    comparison: this.comparisonTable,
                    categories: this.categoriesTable
                };
                const builder = builders[key];
                if (builder) {
                    return builder.call(this);
                }
                const chart = this.trendCharts.find(c => c.key === key);
                return chart ? this.customChartTable(chart) : null;
            }
        },

        methods: {
            /**
             * Opens the table of a chart
             * @param {string} key - Chart (TREND_TABLES or the key of a custom chart)
             */
            openTrendTable(key) {
                this.trendTableKey = key;
            },

            /** Closes the table */
            closeTrendTable() {
                this.trendTableKey = null;
            },

            /**
             * Period of months as in a file name: "2026-01_2026-12"
             * @param {Array<string>} months - Months (YYYY-MM), oldest first
             * @returns {string}
             */
            trendTablePeriod(months) {
                return months.length ? `${months[0]}_${months[months.length - 1]}` : '';
            },

            /**
             * Table of the flows chart: incomes, expenses, off-budget, planned, savings, rate
             * @returns {Object}
             */
            flowsTable() {
                const columns = [
                    { label: this.t('monthLabel'), type: 'month' },
                    ...this.trendsSeries.map(s => ({ label: s.label, type: 'amount' })),
                    { label: this.t('trendsPlanned'), type: 'amount' },
                    { label: this.t('trendsSavings'), type: 'amount' },
                    { label: `${this.t('trendsSavingsRate')} (%)`, type: 'number' }
                ];
                const rows = this.trends.map(m => [
                    m.month, ...this.trendsSeries.map(s => m[s.key]), m.planned, m.savings, this.monthSavingsRate(m)
                ]);
                return { title: this.t('trendsFlowsTitle'), columns, rows, period: this.trendTablePeriod(this.trends.map(m => m.month)) };
            },

            /**
             * Table of the savings chart
             * @returns {Object}
             */
            savingsTable() {
                return {
                    title: this.t('trendsSavingsTitle'),
                    columns: [{ label: this.t('monthLabel'), type: 'month' }, { label: this.t('trendsSavings'), type: 'amount' }],
                    rows: this.trends.map(m => [m.month, m.savings]),
                    period: this.trendTablePeriod(this.trends.map(m => m.month))
                };
            },

            /**
             * Table of the savings rate chart: the rate, the savings and the incomes
             * @returns {Object}
             */
            rateTable() {
                return {
                    title: this.t('trendsSavingsRateTitle'),
                    columns: [
                        { label: this.t('monthLabel'), type: 'month' },
                        { label: `${this.t('trendsSavingsRate')} (%)`, type: 'number' },
                        { label: this.t('trendsSavings'), type: 'amount' },
                        { label: this.t('trendsCredit'), type: 'amount' }
                    ],
                    rows: this.trends.map(m => [m.month, this.monthSavingsRate(m), m.savings, m.credit]),
                    period: this.trendTablePeriod(this.trends.map(m => m.month))
                };
            },

            /**
             * Table of the comparison of the two periods: a row per measure
             * @returns {Object}
             */
            comparisonTable() {
                return {
                    title: this.t('comparisonTitle'),
                    columns: [
                        { label: this.t('trendTableMeasure'), type: 'text' },
                        { label: this.trendsPeriodLabels.current, type: 'amount' },
                        { label: this.trendsPeriodLabels.compare, type: 'amount' },
                        { label: this.t('trendTableDifference'), type: 'amount' }
                    ],
                    rows: this.trendsComparison.map(row => [row.label, row.current, row.compare, row.current - row.compare]),
                    period: this.trendTablePeriod(this.trends.map(m => m.month))
                };
            },

            /**
             * Table of the "By category" chart: a column per shown category, then the total
             * @returns {Object}
             */
            categoriesTable() {
                const { months } = this.trendCategories;
                const categories = this.trendCategoryVisible;
                const amount = (category, i) => Number(category.amounts[i]) || 0;
                return {
                    title: this.t('trendCategoriesTitle'),
                    columns: [
                        { label: this.t('monthLabel'), type: 'month' },
                        ...categories.map(category => ({ label: category.name, type: 'amount' })),
                        { label: this.t('trendCategoriesTotal'), type: 'amount' }
                    ],
                    rows: months.map((month, i) => [
                        month,
                        ...categories.map(category => amount(category, i)),
                        categories.reduce((sum, category) => sum + amount(category, i), 0)
                    ]),
                    period: this.trendTablePeriod(months)
                };
            },

            /**
             * Table of a custom chart: the amount of each month, and its budget when it has one
             * @param {Object} chart - Chart of trendCharts
             * @returns {Object}
             */
            customChartTable(chart) {
                const series = chart.series || [];
                const hasPlanned = series.some(m => m.planned !== null && m.planned !== undefined);
                const columns = [
                    { label: this.t('monthLabel'), type: 'month' },
                    { label: this.t('trendChartAmount'), type: 'amount' },
                    ...(hasPlanned ? [{ label: this.t('trendsPlanned'), type: 'amount' }] : [])
                ];
                return {
                    title: this.trendChartTitle(chart).name,
                    columns,
                    rows: series.map(m => [m.month, m.amount, ...(hasPlanned ? [m.planned] : [])]),
                    period: this.trendTablePeriod(series.map(m => m.month))
                };
            },

            /**
             * Text of a cell of the table shown: month and amounts in the language of the user
             * @param {*} value - Raw value
             * @param {string} type - Type of the column
             * @returns {string}
             */
            trendTableCell(value, type) {
                if (value === null || value === undefined || value === '') {
                    return '–';
                }
                const formats = {
                    month: () => this.formatMonth(value),
                    amount: () => this.formatAmount(value),
                    number: () => new Intl.NumberFormat(this.intlLocale).format(value)
                };
                return (formats[type] || (() => String(value)))();
            },

            /**
             * Downloads the open table
             * @param {string} format - csv or xlsx
             * @returns {Promise<void>}
             */
            async exportTrendTable(format) {
                const table = this.trendTable;
                if (!table) {
                    return;
                }
                this.exportingTrendTable = true;
                try {
                    const blob = format === 'xlsx'
                        ? new Blob([await toXlsx(table.title, table.columns, table.rows)],
                            { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })
                        : csvBlob(table.columns, table.rows, this.intlLocale);
                    downloadFile(blob, exportFileName(table.title, table.period, format));
                } catch (error) {
                    this.showToast(error.message);
                } finally {
                    this.exportingTrendTable = false;
                }
            }
        }
    };
}
