/**
 * Balances Module
 *
 * Balance of each synchronized account, read by the last synchronization that gave one
 * (GET /bank), shown on the home page above the transactions (#652).
 *
 * @module balancesModule
 */

import { currencySymbol } from '../utils/formatters.js';

/**
 * Synchronized accounts with a known balance, in the order of the API (bank, number)
 * @param {Array} accounts - Accounts of GET /bank
 * @returns {Array<{bankId: string, name: string, bank: string, balance: number, currency: string|null, at: string|null}>}
 */
export function syncedBalances(accounts) {
    return (Array.isArray(accounts) ? accounts : [])
        .filter(account => account && !account.manual && account.balance !== null && account.balance !== undefined
            && Number.isFinite(Number(account.balance)))
        .map(account => ({
            bankId: account.bankId,
            name: account.label || account.account_number,
            bank: account.bank_name,
            balance: Number(account.balance),
            currency: account.currency || null,
            at: account.balance_at || null
        }));
}

/**
 * Total of the balances by currency (an account without currency counts in the one of the
 * instance), only when there are several accounts
 * @param {Array<{balance: number, currency: string|null}>} balances - Balances of syncedBalances()
 * @param {string} fallback - Currency of the instance
 * @returns {Array<{currency: string, total: number}>} One total per currency, rounded to the cent
 */
export function balanceTotals(balances, fallback) {
    if (balances.length < 2) {
        return [];
    }
    const totals = new Map();
    for (const { balance, currency } of balances) {
        const key = currency || fallback;
        totals.set(key, (totals.get(key) || 0) + balance);
    }
    return [...totals].map(([currency, total]) => ({ currency, total: Math.round(total * 100) / 100 }));
}

/**
 * Creates the balances module mixin for Vue components
 * @param {Function} getApiService - Function that returns the API service instance
 * @returns {Object} Vue mixin with the balances of the accounts
 */
export function createBalancesModule(getApiService) {
    return {
        data() {
            return {
                // Accounts of GET /bank (every member sees those of the household)
                balanceAccounts: []
            };
        },

        computed: {
            /**
             * Synchronized accounts with a known balance
             * @returns {Array}
             */
            accountBalances() {
                return syncedBalances(this.balanceAccounts);
            },

            /**
             * Total of the balances, one per currency
             * @returns {Array<{currency: string, total: number}>}
             */
            accountBalanceTotals() {
                return balanceTotals(this.accountBalances, this.currency);
            }
        },

        methods: {
            /**
             * Loads the accounts and their balance; a failure keeps those shown (the
             * transactions report their own errors)
             * @returns {Promise<void>}
             */
            async loadBalances() {
                const apiService = getApiService();
                if (!apiService) {
                    return;
                }
                try {
                    this.balanceAccounts = await apiService.fetchAccounts();
                } catch (error) {
                    console.warn('Balances not loaded:', error);
                }
            },

            /**
             * An amount with the symbol of its currency
             * @param {number} amount - The amount
             * @param {string|null} currency - ISO 4217 code, the one of the instance when null
             * @returns {string}
             */
            formatBalance(amount, currency) {
                const symbol = currency && currency !== this.currency
                    ? currencySymbol(currency, this.intlLocale)
                    : this.currencySymbol;
                return `${this.formatAmount(amount)} ${symbol}`;
            }
        }
    };
}
