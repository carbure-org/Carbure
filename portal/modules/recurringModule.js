/**
 * Recurring Module
 *
 * Recurring series of the household (#408), in the Recurring tab: the ones saved, with
 * their frequency, amount and next due date, the ones suggested by the detection (to
 * confirm or ignore), and the ones ignored. The series of a month are shown in the
 * Transactions tab by transactionModule.
 *
 * @module recurringModule
 */

import { isoDay } from './manualModule.js';

/** Frequencies of a series, in the order of the form */
export const FREQUENCIES = ['monthly', 'quarterly', 'half_yearly', 'yearly', 'once'];

/** Form of a series, empty */
const EMPTY_SERIES = {
    id: null, label: '', pattern: '', match: 'contains', direction: 'debit', frequency: 'monthly',
    start_date: '', end_date: '', amount: '', category: 0, status: 'confirmed'
};

/**
 * Form of a series found by the detection: its last date gives the month of the first due
 * date, its usual day the day (the last one of a shorter month)
 * @param {Object} suggestion - Series of GET /recurring (label, last, day, amount, variable, category)
 * @returns {Object} Form
 */
export function suggestionForm(suggestion) {
    const [year, month] = suggestion.last.split('-').map(Number);
    const day = Math.min(suggestion.day, new Date(year, month, 0).getDate());
    return {
        ...EMPTY_SERIES,
        label: suggestion.label.trim().slice(0, 100),
        pattern: suggestion.label.trim(),
        match: 'label',
        direction: suggestion.amount < 0 ? 'debit' : 'credit',
        start_date: `${suggestion.last.slice(0, 7)}-${String(day).padStart(2, '0')}`,
        amount: suggestion.variable ? '' : Math.abs(suggestion.amount),
        category: suggestion.category || 0
    };
}

/**
 * Form of a series made from a transaction (button of its detail)
 * @param {Object} transaction - Transaction
 * @returns {Object} Form
 */
export function transactionForm(transaction) {
    const date = String(transaction.date).slice(0, 10);
    return suggestionForm({
        label: transaction.label, last: date, day: Number(date.slice(8, 10)), amount: Number(transaction.amount),
        variable: false, category: Number(transaction.category)
    });
}

/**
 * Creates the recurring module mixin for Vue components
 * @param {Function} getApiService - Function that returns the API service instance
 * @returns {Object} Vue mixin
 */
export function createRecurringModule(getApiService) {
    return {
        data() {
            return {
                // GET /recurring: saved series and suggestions; ready: false before the migration
                recurringList: { ready: true, series: [], suggestions: [] },
                loadingRecurringList: false,
                // Series being created or changed (modal)
                showRecurringModal: false,
                recurringForm: { ...EMPTY_SERIES },
                savingRecurring: false,
                recurringFrequencies: FREQUENCIES
            };
        },

        computed: {
            /**
             * Saved series, the late ones first, then by next due date, the ended ones last
             * @returns {Array<Object>}
             */
            savedRecurring() {
                const rank = s => s.late || s.next || '9999-12-31';
                return this.recurringList.series.filter(s => s.status === 'confirmed')
                    .sort((a, b) => Boolean(b.late) - Boolean(a.late) || rank(a).localeCompare(rank(b)) || a.label.localeCompare(b.label));
            },

            /**
             * Series ignored, by name
             * @returns {Array<Object>}
             */
            ignoredRecurring() {
                return this.recurringList.series.filter(s => s.status === 'ignored').sort((a, b) => a.label.localeCompare(b.label));
            }
        },

        methods: {
            /**
             * Loads the saved series and the suggestions
             * @returns {Promise<void>}
             */
            async loadRecurringList() {
                if (!getApiService()) {
                    return;
                }
                this.loadingRecurringList = true;
                try {
                    this.recurringList = await getApiService().fetchRecurringList();
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.loadingRecurringList = false;
                }
            },

            /**
             * Amount shown for a saved series: the one expected, or the last one received
             * @param {Object} series - Series
             * @returns {number|null} Null when none is known
             */
            recurringAmount(series) {
                if (series.amount !== null) {
                    return series.direction === 'debit' ? -series.amount : series.amount;
                }
                return series.last ? series.last.amount : null;
            },

            /**
             * Badge of a transaction of a recurring series: its frequency
             * @param {Object} transaction - Transaction
             * @returns {string}
             */
            recurringBadge(transaction) {
                const series = this.recurring.find(s => s.ids.map(Number).includes(Number(transaction.id)));
                return series?.frequency && series.frequency !== 'monthly'
                    ? this.t('recurringFrequency_' + series.frequency)
                    : this.t('recurringBadge');
            },

            /**
             * Opens the form of a series: an empty one, or filled by a saved series or a form
             * @param {Object|null} series - Series to change, or form made by suggestionForm()
             */
            openRecurringModal(series = null) {
                this.ensureCategories?.();
                this.recurringForm = series
                    ? { ...EMPTY_SERIES, ...series, amount: series.amount ?? '', end_date: series.end_date || '', category: series.category || 0 }
                    : { ...EMPTY_SERIES, start_date: isoDay(new Date()) };
                this.showRecurringModal = true;
                this.$nextTick?.(() => document.querySelector('#recurring-label')?.focus());
            },

            /** Closes the form of a series */
            closeRecurringModal() {
                this.showRecurringModal = false;
            },

            /**
             * Opens the form filled by a suggestion, to confirm it
             * @param {Object} suggestion - Series found by the detection
             */
            confirmSuggestion(suggestion) {
                this.openRecurringModal(suggestionForm(suggestion));
            },

            /**
             * Ignores a suggestion: it is no more found as recurring
             * @param {Object} suggestion - Series found by the detection
             * @returns {Promise<void>}
             */
            async ignoreSuggestion(suggestion) {
                if (await this.writeRecurring({ ...suggestionForm(suggestion), status: 'ignored' })) {
                    this.showToast(this.t('recurringIgnoredToast'));
                }
            },

            /** Makes a recurring series of the transaction whose detail is open */
            markRecurring() {
                const form = transactionForm(this.transactionDetail);
                this.transactionDetail = null;
                this.openRecurringModal(form);
            },

            /**
             * Saves the series of the form
             * @returns {Promise<void>}
             */
            async saveRecurring() {
                if (await this.writeRecurring(this.recurringForm)) {
                    this.showRecurringModal = false;
                    this.showToast(this.t('recurringSaved'));
                }
            },

            /**
             * Writes a series, then reloads what shows it
             * @param {Object} form - Form of the series
             * @returns {Promise<boolean>} False if it failed (the error is shown)
             */
            async writeRecurring(form) {
                const { id, label, pattern, match, direction, frequency, start_date, end_date, amount, category, status } = form;
                const series = {
                    label: label.trim(), pattern: pattern.trim(), match, direction, frequency, start_date,
                    end_date: end_date || null, amount: amount === '' ? null : amount, category: category || null, status
                };
                this.savingRecurring = true;
                try {
                    if (id === null) {
                        await getApiService().createRecurring(series);
                    } else {
                        await getApiService().updateRecurring({ id, ...series });
                    }
                    await this.reloadRecurring();
                    return true;
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                    return false;
                } finally {
                    this.savingRecurring = false;
                }
            },

            /**
             * Deletes a saved series after confirmation, or stops ignoring one (at once)
             * @param {Object} series - Series
             * @returns {Promise<void>}
             */
            async removeRecurring(series) {
                if (series.status !== 'ignored' && !confirm(this.t('recurringDeleteConfirm', { name: series.label }))) {
                    return;
                }
                try {
                    await getApiService().deleteRecurring(series.id);
                    await this.reloadRecurring();
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                }
            },

            /**
             * Reloads the list of the tab, or the series of the month in Transactions
             * @returns {Promise<void>}
             */
            async reloadRecurring() {
                if (this.activeTab === 'transactions') {
                    await this.loadRecurring(this.selectedMonth, this.selectedYear);
                } else {
                    await this.loadRecurringList();
                }
            }
        }
    };
}
