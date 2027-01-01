/**
 * Rules Module
 *
 * Manages the automatic categorization rules (API /rule): a rule gives its category to
 * the transactions that match all (or at least one) of its conditions on the label, the
 * absolute amount, the direction, the account and the day of the month. The rules are tried in their order: the first one
 * that matches wins.
 *
 * @module rulesModule
 */

/** Fields of a condition, with their operators (Carbure\Lib\RuleMatcher::FIELDS) */
export const RULE_FIELDS = {
    label: ['contains', 'starts_with', 'ends_with', 'equals', 'not_contains'],
    amount: ['=', '<>', '<', '<=', '>', '>='],
    direction: ['='],
    account: ['=', '<>'],
    day: ['=', '<>', '<', '<=', '>', '>=']
};

/** Values of a condition on the direction */
export const RULE_DIRECTIONS = ['debit', 'credit'];

/** Most conditions in a rule (Carbure\Lib\RuleConditions::MAX_CONDITIONS) */
export const MAX_RULE_CONDITIONS = 10;

/** Distance to the top or the bottom of the window where a dragged rule scrolls the page (px) */
const DRAG_SCROLL_EDGE = 70;

/** Delay before the preview of the transactions matched, after the last change (ms) */
export const RULE_PREVIEW_DELAY = 400;

/** Name of the translation of an account operator */
const ACCOUNT_OPERATOR_NAMES = { '=': 'is', '<>': 'is_not' };

/** Name of the translation of an amount operator (a key cannot hold "<") */
const AMOUNT_OPERATOR_NAMES = { '=': 'eq', '<>': 'ne', '<': 'lt', '<=': 'le', '>': 'gt', '>=': 'ge' };

/** Sign of an amount operator in the summary of a rule */
const AMOUNT_OPERATOR_SIGNS = { '=': '=', '<>': '≠', '<': '<', '<=': '≤', '>': '>', '>=': '≥' };

/**
 * Amount as shown in its field: 2 decimals, '' when there is none
 * @param {string|number|null|undefined} amount - The amount (null: none)
 * @returns {string} "10.00" or ''
 */
export function ruleAmountText(amount) {
    return amount === null || amount === undefined || amount === '' || Number.isNaN(Number(amount)) ? '' : Number(amount).toFixed(2);
}

/**
 * A new condition of a field, with its first operator
 * @param {string} [field] - Field (RULE_FIELDS)
 * @returns {{field: string, operator: string, value: string}}
 */
export function emptyCondition(field = 'label') {
    return { field, operator: RULE_FIELDS[field][0], value: { direction: RULE_DIRECTIONS[0], day: '1' }[field] ?? '' };
}

/**
 * The keyword and the amount of a simple rule, shown compactly ("PAYPAL · 10,00 €"): one
 * condition "label contains", at most one "amount =", every condition required
 * (Carbure\Lib\RuleConditions::simple(), whatever its state)
 * @param {Object} rule - {match, conditions}
 * @returns {{keyword: string, amount: string|null}|null} null if the rule is not simple
 */
export function simpleRule(rule) {
    const conditions = Array.isArray(rule?.conditions) ? rule.conditions : [];
    if (conditions.length === 0 || conditions.length > 2 || (conditions.length === 2 && rule.match === 'any')) {
        return null;
    }
    const keywords = conditions.filter(c => c.field === 'label' && c.operator === 'contains');
    const amounts = conditions.filter(c => c.field === 'amount' && c.operator === '=');
    if (keywords.length !== 1 || keywords.length + amounts.length !== conditions.length) {
        return null;
    }
    return { keyword: String(keywords[0].value), amount: amounts.length ? String(amounts[0].value) : null };
}

/**
 * Whether every condition has a value (the preview and the save need it)
 * @param {Array<{field: string, value: string}>} conditions - The conditions
 * @returns {boolean}
 */
export function conditionsComplete(conditions) {
    return Array.isArray(conditions) && conditions.length > 0 && conditions.every(c => String(c.value ?? '').trim() !== '');
}

/**
 * The conditions as sent to the API: values trimmed
 * @param {Array<{field: string, operator: string, value: string}>} conditions - The conditions of the form
 * @returns {Array<{field: string, operator: string, value: string}>}
 */
export function conditionsPayload(conditions) {
    return conditions.map(c => ({ field: c.field, operator: c.operator, value: String(c.value ?? '').trim() }));
}

/**
 * A list with one of its items moved to another place
 * @param {Array} list - The items
 * @param {number} from - Index of the item moved
 * @param {number} to - Its new index (clamped to the list)
 * @returns {Array} A new list (the same one when nothing moves)
 */
export function moveRule(list, from, to) {
    const target = Math.max(0, Math.min(list.length - 1, to));
    if (from < 0 || from >= list.length || from === target) {
        return list;
    }
    const moved = list.slice();
    const [item] = moved.splice(from, 1);
    moved.splice(target, 0, item);
    return moved;
}

/** Key of the view of the rules (by category or by priority) in localStorage */
export const RULE_VIEW_KEY = 'rulesView';

/** Views of the rules: grouped as the categories, or in their order of application */
export const RULE_VIEWS = ['category', 'priority'];

/** Types of category, in the order of the Categories tab */
const CATEGORY_TYPES = ['DEBIT', 'CREDIT', 'HORS-BUDGET'];

/**
 * View of the rules kept in this browser: by category unless the priority one was chosen
 * @returns {string} category or priority
 */
export function storedRuleView() {
    try {
        return globalThis.localStorage?.getItem(RULE_VIEW_KEY) === 'priority' ? 'priority' : 'category';
    } catch {
        return 'category';
    }
}

/** Key of the folded categories of the rules tree in localStorage */
export const RULE_FOLDED_KEY = 'rulesFolded';

/**
 * Categories folded in the rules tree, kept in this browser
 * @returns {Array<number>} Their ids
 */
export function storedRuleFolded() {
    try {
        const ids = JSON.parse(globalThis.localStorage?.getItem(RULE_FOLDED_KEY) || '[]');
        return Array.isArray(ids) ? ids.map(Number).filter(Number.isFinite) : [];
    } catch {
        return [];
    }
}

/**
 * The rules in the tree of the categories (#610, #656): by type (expenses, income,
 * off-budget), each top-level category followed by its sub-categories, sorted by name; the
 * rules of a category keep their order. With keepEmpty, every category is shown (but the
 * default one), else only those with rules (a parent stays for its sub-categories).
 * @param {Array<{rule: Object, index: number}>} entries - The rules shown, with their place
 * @param {Array<Object>} categories - Categories of the household: {id, name, parent_category, type}
 * @param {string} [locale] - Locale of the sort by name
 * @param {boolean} [keepEmpty] - Show the categories without rule too
 * @returns {Array<{type: string, count: number, nodes: Array<{category: Object, rules: Array, count: number, children: Array<{category: Object, rules: Array, count: number}>}>}>}
 */
export function ruleCategoryGroups(entries, categories, locale, keepEmpty = false) {
    const byCategory = new Map();
    for (const entry of entries) {
        const id = Number(entry.rule.category);
        byCategory.set(id, [...(byCategory.get(id) || []), entry]);
    }
    const known = categories.map(c => Number(c.id));
    // A category the list does not know yet (loaded since): at the top level, as an expense
    const orphans = [...byCategory.keys()].filter(id => !known.includes(id))
        .map(id => ({ id, name: String(byCategory.get(id)[0].rule.category_name ?? ''), parent_category: 0, type: 'DEBIT' }));
    const all = [...categories, ...orphans];
    const byName = (a, b) => String(a.name).localeCompare(String(b.name), locale);
    const rulesOf = category => byCategory.get(Number(category.id)) || [];
    const shown = item => keepEmpty || item.count > 0;
    const nodes = all
        .filter(c => (Number(c.parent_category) === 0 || Number(c.id) === 0) && (Number(c.id) !== 0 || rulesOf(c).length))
        .sort((a, b) => Number(a.id) === 0 ? -1 : Number(b.id) === 0 ? 1 : byName(a, b))
        .map(category => {
            const children = Number(category.id) === 0 ? [] : all
                .filter(c => Number(c.parent_category) === Number(category.id) && Number(c.id) !== Number(category.id))
                .sort(byName)
                .map(child => ({ category: child, rules: rulesOf(child), count: rulesOf(child).length }))
                .filter(shown);
            const rules = rulesOf(category);
            return { category, rules, children, count: rules.length + children.reduce((n, child) => n + child.count, 0) };
        })
        .filter(shown);
    return CATEGORY_TYPES
        .map(type => {
            const typed = nodes.filter(node => (CATEGORY_TYPES.includes(node.category.type) ? node.category.type : 'DEBIT') === type);
            return { type, count: typed.reduce((sum, node) => sum + node.count, 0), nodes: typed };
        })
        .filter(group => group.nodes.length);
}

/**
 * Translation key of an operator, as offered in the editor
 * @param {string} field - Field (RULE_FIELDS)
 * @param {string} operator - The operator
 * @returns {string}
 */
export function ruleOperatorKey(field, operator) {
    const names = { amount: AMOUNT_OPERATOR_NAMES, day: AMOUNT_OPERATOR_NAMES, account: ACCOUNT_OPERATOR_NAMES }[field];
    return 'ruleOperator_' + (names ? names[operator] : operator);
}

/**
 * Creates a rules module mixin for Vue components
 * @param {Function} getApiService - Function that returns the API service instance
 * @returns {Object} Vue mixin with rules data and methods
 */
export function createRulesModule(getApiService) {
    return {
        data() {
            return {
                rules: [],
                ruleCategories: [],
                // Followed accounts, offered by the conditions on the account: [{bankId, label…}]
                ruleAccounts: [],
                loadingRules: false,
                ruleFilter: '',
                // category: grouped as the categories; priority: in their order of application
                ruleView: storedRuleView(),
                // Categories folded in the tree of the rules (their ids)
                ruleFolded: storedRuleFolded(),
                // Rule of the modal: {id (null for a new one), conditions, match, category, notify, enabled}
                ruleForm: { id: null, conditions: [emptyCondition()], match: 'all', category: '', notify: false, enabled: true },
                // Transactions matching the conditions of the modal: {matching, categorized, samples}
                rulePreview: null,
                rulePreviewLoading: false,
                // Number of the last preview asked: an older answer is ignored
                rulePreviewSeq: 0,
                rulePreviewTimer: null,
                showRuleModal: false,
                savingRule: false,
                applyingRules: false,
                // Rule being moved or switched on/off (its id)
                movingRule: null,
                togglingRule: null,
                // Rule dragged by its handle (its id) and the order before it
                draggingRule: null,
                ruleOrderBefore: [],
                // Announced to the screen readers when a rule moves
                ruleOrderAnnouncement: '',
                // The rules leave the categorized transactions of the history alone
                keepCategorized: false,
                switchingKeepCategorized: false
            };
        },

        watch: {
            ruleForm: {
                deep: true,
                handler() {
                    if (this.showRuleModal) {
                        this.scheduleRulePreview();
                    }
                }
            }
        },

        computed: {
            /**
             * Categories as options: parents first, each followed by its sub-categories
             * @returns {Array<{id: number, label: string}>}
             */
            ruleCategoryOptions() {
                const parents = this.ruleCategories.filter(c => Number(c.parent_category) === 0 && Number(c.id) !== 0);
                const options = [];
                const byName = (a, b) => a.name.localeCompare(b.name);
                for (const parent of parents.sort(byName)) {
                    options.push({ id: parent.id, label: parent.name });
                    this.ruleCategories
                        .filter(c => Number(c.parent_category) === Number(parent.id) && Number(c.id) !== Number(parent.id))
                        .sort(byName)
                        .forEach(child => options.push({ id: child.id, label: `${parent.name} › ${child.name}` }));
                }
                return options;
            },

            /**
             * Ids of the categories that have sub-categories
             * @returns {Set<number>}
             */
            ruleParentIds() {
                return new Set(this.ruleCategories
                    .filter(c => Number(c.parent_category) !== 0 && Number(c.parent_category) !== Number(c.id))
                    .map(c => Number(c.parent_category)));
            },

            /**
             * The rules in their order, with their place, matching the filter (their
             * summary or their category)
             * @returns {Array<{rule: Object, index: number}>}
             */
            displayedRules() {
                const filter = this.ruleFilter.trim().toUpperCase();
                return this.rules
                    .map((rule, index) => ({ rule, index }))
                    .filter(({ rule }) => !filter || this.ruleLabel(rule).toUpperCase().includes(filter)
                        || String(rule.category_name || '').toUpperCase().includes(filter));
            },

            /**
             * The tree of the rules: every category, or only those of the rules found by the filter
             * @returns {Array<{type: string, count: number, nodes: Array}>}
             */
            ruleGroups() {
                return ruleCategoryGroups(this.displayedRules, this.ruleCategories, this.intlLocale, !this.ruleFilter.trim());
            },

            /**
             * Whether one more condition can be added to the rule of the modal
             * @returns {boolean}
             */
            ruleConditionsFull() {
                return this.ruleForm.conditions.length >= MAX_RULE_CONDITIONS;
            }
        },

        methods: {
            /**
             * Shows the rules by category or by priority, kept in this browser
             * @param {string} view - category or priority
             */
            setRuleView(view) {
                this.ruleView = RULE_VIEWS.includes(view) ? view : 'category';
                try {
                    globalThis.localStorage?.setItem(RULE_VIEW_KEY, this.ruleView);
                } catch {
                    // Private mode: the choice lasts until the page is closed
                }
            },

            /**
             * Whether a category of the rules tree is unfolded: always while filtering
             * @param {Object} category - The category
             * @returns {boolean}
             */
            ruleUnfolded(category) {
                return !!this.ruleFilter.trim() || !this.ruleFolded.includes(Number(category.id));
            },

            /**
             * Folds or unfolds categories of the rules tree, kept in this browser
             * @param {Array<number>} ids - The categories folded
             */
            setRuleFolded(ids) {
                this.ruleFolded = [...new Set(ids.map(Number))];
                try {
                    globalThis.localStorage?.setItem(RULE_FOLDED_KEY, JSON.stringify(this.ruleFolded));
                } catch {
                    // Private mode: the choice lasts until the page is closed
                }
            },

            /**
             * Folds an unfolded category of the rules tree, unfolds a folded one
             * @param {Object} category - The category
             */
            toggleRuleFold(category) {
                const id = Number(category.id);
                this.setRuleFolded(this.ruleFolded.includes(id) ? this.ruleFolded.filter(f => f !== id) : [...this.ruleFolded, id]);
            },

            /**
             * Folds (or unfolds) every category of the rules tree
             * @param {boolean} folded - true: fold them all
             */
            foldAllRules(folded) {
                const ids = this.ruleGroups.flatMap(group => group.nodes.flatMap(node => [node.category, ...node.children.map(child => child.category)]))
                    .map(category => Number(category.id));
                this.setRuleFolded(folded ? ids : []);
            },

            /**
             * Name of a rule of the tree for the screen readers: its summary, its category and its state
             * @param {Object} rule - The rule
             * @returns {string}
             */
            ruleChipName(rule) {
                return [this.t('ruleEditOf', { rule: this.ruleLabel(rule), category: rule.category_name }),
                    this.ruleEnabled(rule) ? '' : this.t('ruleStateDisabled'),
                    this.ruleOnParent(rule) ? this.t('ruleOnParent') : ''].filter(Boolean).join(', ');
            },

            /**
             * The rule gives a category that has sub-categories: its transactions go to none
             * of them, it should give one of them (#608)
             * @param {Object} rule - Rule
             * @returns {boolean}
             */
            ruleOnParent(rule) {
                return this.ruleParentIds.has(Number(rule.category));
            },

            /**
             * Whether a rule is shown compactly, by its keyword (see simpleRule())
             * @param {Object} rule - The rule
             * @returns {boolean}
             */
            ruleIsSimple(rule) {
                return simpleRule(rule) !== null;
            },

            /**
             * Operators of a field of a condition
             * @param {string} field - Field (RULE_FIELDS)
             * @returns {string[]}
             */
            ruleOperators(field) {
                return RULE_FIELDS[field] || [];
            },

            /**
             * Translation key of an operator (see ruleOperatorKey())
             * @param {string} field - Field (RULE_FIELDS)
             * @param {string} operator - The operator
             * @returns {string}
             */
            ruleOperatorKey(field, operator) {
                return ruleOperatorKey(field, operator);
            },

            /**
             * Text of an amount with its currency ("10,00 €")
             * @param {string|number} amount - The amount
             * @returns {string}
             */
            ruleMoney(amount) {
                return `${this.formatAmount(Number(String(amount).replace(',', '.')))} ${this.currencySymbol}`;
            },

            /**
             * Name of the account of a condition: its label, else its number and its bank
             * (an account no more followed)
             * @param {string} bankId - Account "<number>@<bank>"
             * @returns {string}
             */
            ruleAccountName(bankId) {
                const account = this.ruleAccounts.find(a => a.bankId === bankId);
                return account ? account.label || this.accountName(account) : this.bankIdName(bankId);
            },

            /**
             * Accounts offered by a condition: the followed ones, and the one of the condition
             * when it is no more followed
             * @param {Object} condition - {value}
             * @returns {Array<{id: string, name: string}>}
             */
            ruleAccountOptions(condition) {
                const ids = this.ruleAccounts.map(a => a.bankId);
                if (condition.value && !ids.includes(condition.value)) {
                    ids.push(condition.value);
                }
                return ids.map(id => ({ id, name: this.ruleAccountName(id) }));
            },

            /**
             * Text of a condition ("label contains « AMAZON »", "amount > 50,00 €", "debit")
             * @param {Object} condition - {field, operator, value}
             * @returns {string}
             */
            ruleConditionText(condition) {
                if (condition.field === 'direction') {
                    return this.t('ruleDirection_' + condition.value);
                }
                if (condition.field === 'account') {
                    return this.t('ruleSummaryAccount', { operator: this.t(ruleOperatorKey('account', condition.operator)), account: this.ruleAccountName(condition.value) });
                }
                if (condition.field === 'day') {
                    return this.t('ruleSummaryDay', { operator: AMOUNT_OPERATOR_SIGNS[condition.operator] || condition.operator, day: condition.value });
                }
                if (condition.field === 'amount') {
                    return this.t('ruleSummaryAmount', { operator: AMOUNT_OPERATOR_SIGNS[condition.operator] || condition.operator, amount: this.ruleMoney(condition.value) });
                }
                return this.t('ruleSummaryLabel', { operator: this.t(ruleOperatorKey('label', condition.operator)), value: condition.value });
            },

            /**
             * Text of a rule: its keyword (and amount) for a simple rule, else its conditions
             * joined by "and" / "or"
             * @param {Object} rule - {match, conditions}
             * @returns {string} "PAYPAL", "PAYPAL · 10,00 €" or "Label contains « AMAZON » and amount > 50,00 €"
             */
            ruleLabel(rule) {
                const simple = simpleRule(rule);
                if (simple) {
                    return simple.amount === null ? simple.keyword : `${simple.keyword} · ${this.ruleMoney(simple.amount)}`;
                }
                const text = (rule.conditions || []).map(c => this.ruleConditionText(c))
                    .join(` ${this.t(rule.match === 'any' ? 'ruleJoinAny' : 'ruleJoinAll')} `);
                return text.charAt(0).toLocaleUpperCase(this.intlLocale) + text.slice(1);
            },

            /**
             * Whether a rule is applied
             * @param {Object} rule - {enabled}
             * @returns {boolean}
             */
            ruleEnabled(rule) {
                return rule.enabled === undefined || !!Number(rule.enabled);
            },

            /**
             * Loads the rules and the categories
             * @returns {Promise<void>}
             */
            async loadRules() {
                const apiService = getApiService();
                if (!apiService) {
                    return;
                }

                this.loadingRules = true;
                try {
                    let settings;
                    [this.rules, this.ruleCategories, settings, this.ruleAccounts] = await Promise.all([
                        apiService.fetchRules(),
                        apiService.fetchCategories(),
                        apiService.fetchRuleSettings(),
                        apiService.fetchAccounts()
                    ]);
                    this.keepCategorized = !!settings.keep_categorized;
                } catch (error) {
                    this.error = this.apiErrorText(error);
                } finally {
                    this.loadingRules = false;
                }
            },

            /**
             * Opens the rule modal: a saved rule, a keyword suggested from a transaction
             * ({keyword, category}), or an empty rule
             * @param {Object|null} rule - {id, conditions, match, category, notify, enabled} or {keyword, category}
             */
            openRuleModal(rule = null) {
                const conditions = Array.isArray(rule?.conditions) && rule.conditions.length
                    ? rule.conditions.map(c => ({ field: c.field, operator: c.operator, value: c.field === 'amount' ? ruleAmountText(c.value) : String(c.value) }))
                    : [{ ...emptyCondition(), value: rule?.keyword || '' }];
                this.ruleForm = {
                    id: rule?.id ? Number(rule.id) : null,
                    conditions,
                    match: rule?.match === 'any' ? 'any' : 'all',
                    category: rule?.category !== undefined && rule?.category !== '' ? Number(rule.category) : '',
                    notify: !!Number(rule?.notify || 0),
                    enabled: rule ? this.ruleEnabled(rule) : true
                };
                this.rulePreview = null;
                this.showRuleModal = true;
                this.scheduleRulePreview(0);
                // Let the user shorten the keyword (dates, card numbers...)
                this.$nextTick(() => {
                    const input = document.getElementById('rule-condition-value-0');
                    if (input) {
                        input.focus();
                        if (input.select) {
                            input.select();
                        }
                    }
                });
            },

            /**
             * Closes the rule modal, its pending preview dropped
             */
            closeRuleModal() {
                clearTimeout(this.rulePreviewTimer);
                this.rulePreviewSeq++;
                this.showRuleModal = false;
            },

            /**
             * Adds a condition to the rule of the modal, its value field focused
             */
            addRuleCondition() {
                if (this.ruleConditionsFull) {
                    return;
                }
                this.ruleForm.conditions.push(emptyCondition());
                const index = this.ruleForm.conditions.length - 1;
                this.$nextTick(() => document.getElementById(`rule-condition-field-${index}`)?.focus());
            },

            /**
             * Removes a condition of the rule of the modal (one is always kept); the focus
             * goes to the condition now at its place, else to the button adding one
             * @param {number} index - Index of the condition
             */
            removeRuleCondition(index) {
                if (this.ruleForm.conditions.length <= 1) {
                    return;
                }
                this.ruleForm.conditions.splice(index, 1);
                const next = Math.min(index, this.ruleForm.conditions.length - 1);
                this.$nextTick(() => document.getElementById(`rule-condition-field-${next}`)?.focus());
            },

            /**
             * A condition changes of field: its first operator, its value emptied (debit for a
             * direction, the first account for an account)
             * @param {Object} condition - The condition of the form
             */
            changeRuleConditionField(condition) {
                const fresh = emptyCondition(condition.field);
                condition.operator = fresh.operator;
                condition.value = condition.field === 'account' ? this.ruleAccounts[0]?.bankId ?? '' : fresh.value;
            },

            /**
             * Asks the preview of the rule of the modal once the user stops typing
             * @param {number} [delay] - Delay in ms
             */
            scheduleRulePreview(delay = RULE_PREVIEW_DELAY) {
                clearTimeout(this.rulePreviewTimer);
                this.rulePreviewTimer = setTimeout(() => this.previewRule(), delay);
            },

            /**
             * Transactions matched by the conditions of the modal, whatever the other rules
             * (POST /rule/count): none while a condition has no value
             * @returns {Promise<void>}
             */
            async previewRule() {
                const seq = ++this.rulePreviewSeq;
                if (!conditionsComplete(this.ruleForm.conditions)) {
                    this.rulePreview = null;
                    this.rulePreviewLoading = false;
                    return;
                }
                this.rulePreviewLoading = true;
                try {
                    const preview = await getApiService().previewRule(conditionsPayload(this.ruleForm.conditions), this.ruleForm.match, this.ruleForm.category);
                    if (seq === this.rulePreviewSeq) {
                        this.rulePreview = preview;
                    }
                } catch (error) {
                    // An invalid amount being typed: no count, the save tells why
                    if (seq === this.rulePreviewSeq) {
                        this.rulePreview = null;
                    }
                } finally {
                    if (seq === this.rulePreviewSeq) {
                        this.rulePreviewLoading = false;
                    }
                }
            },

            /**
             * Saves the rule of the form (added after the others, or modified at its place)
             * @returns {Promise<void>}
             */
            async saveRule() {
                if (!conditionsComplete(this.ruleForm.conditions) || this.ruleForm.category === '') {
                    this.showToast(this.t('ruleRequired'));
                    return;
                }

                this.savingRule = true;
                const rule = {
                    category: Number(this.ruleForm.category),
                    conditions: conditionsPayload(this.ruleForm.conditions),
                    match: this.ruleForm.match,
                    notify: !!this.ruleForm.notify,
                    enabled: !!this.ruleForm.enabled
                };
                try {
                    // The rule applies at once to the history (its uncategorized transactions only if set so)
                    const saved = this.ruleForm.id
                        ? await getApiService().updateRule(this.ruleForm.id, rule)
                        : await getApiService().createRule(rule);
                    this.closeRuleModal();
                    this.showToast(rule.enabled
                        ? this.t('ruleSavedApplied', { count: Number(saved && saved.applied) || 0 })
                        : this.t('ruleSavedDisabled'));
                    this.rules = await getApiService().fetchRules();
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.savingRule = false;
                }
            },

            /**
             * Deletes the rule of the modal after confirmation
             * @returns {Promise<void>}
             */
            async removeRule() {
                const id = this.ruleForm.id;
                const rule = this.rules.find(r => Number(r.id) === Number(id)) || { conditions: this.ruleForm.conditions, match: this.ruleForm.match };
                if (!confirm(this.t('confirmDeleteRule', { rule: this.ruleLabel(rule) }))) {
                    return;
                }

                try {
                    await getApiService().deleteRule(id);
                    this.rules = this.rules.filter(r => Number(r.id) !== Number(id));
                    this.closeRuleModal();
                    this.showToast(this.t('ruleDeleted'));
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                }
            },

            /**
             * Switches a rule on or off from the list: a rule switched on applies at once
             * to the history; switched off, the transactions keep their category
             * @param {Object} rule - The rule
             * @param {Event} [event] - Change of the switch: shown again as saved when refused
             * @returns {Promise<void>}
             */
            async toggleRuleEnabled(rule, event) {
                // Not disabled while saved: a disabled switch would lose the focus of the keyboard
                if (this.togglingRule !== null) {
                    if (event && event.target) {
                        event.target.checked = this.ruleEnabled(rule);
                    }
                    return;
                }
                const enabled = !this.ruleEnabled(rule);
                this.togglingRule = rule.id;
                try {
                    const saved = await getApiService().updateRule(Number(rule.id), {
                        category: Number(rule.category), conditions: conditionsPayload(rule.conditions), match: rule.match, notify: !!Number(rule.notify), enabled
                    });
                    rule.enabled = enabled ? 1 : 0;
                    this.showToast(enabled
                        ? this.t('ruleEnabledApplied', { count: Number(saved && saved.applied) || 0 })
                        : this.t('ruleDisabledToast'));
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.togglingRule = null;
                    // Vue does not patch a value that did not change (#342)
                    if (event && event.target) {
                        event.target.checked = this.ruleEnabled(rule);
                    }
                }
            },

            /**
             * Moves a rule up or down by one place, saved for the household (PUT /rule/order);
             * the focus stays on the button (or on the other one at an end of the list)
             * and its new place is announced
             * @param {Object} rule - The rule moved
             * @param {number} step - -1 (up) or 1 (down)
             * @returns {Promise<void>}
             */
            async moveRuleBy(rule, step) {
                const from = this.rules.findIndex(r => Number(r.id) === Number(rule.id));
                const moved = moveRule(this.rules, from, from + step);
                if (moved === this.rules || this.movingRule !== null) {
                    return;
                }
                const before = this.rules;
                this.rules = moved;
                const position = from + step;
                // At the top (or the bottom), the button just used is disabled: the other one takes the focus
                const focused = step < 0 ? (position > 0 ? 'up' : 'down') : (position < moved.length - 1 ? 'down' : 'up');
                this.$nextTick(() => document.getElementById(`rule-move-${focused}-${rule.id}`)?.focus());
                await this.saveRuleOrder(rule, before);
            },

            /**
             * Starts dragging a rule by its handle (mouse, pen or finger): the rule follows the
             * pointer in the list, and the order is saved when it is dropped. The keyboard and
             * the screen readers have the buttons (see moveRuleBy())
             * @param {PointerEvent} event - pointerdown on the handle
             * @param {Object} rule - The rule dragged
             */
            startRuleDrag(event, rule) {
                if (event.button > 0 || this.draggingRule !== null || this.movingRule !== null) {
                    return;
                }
                event.preventDefault();
                this.draggingRule = rule.id;
                this.ruleOrderBefore = this.rules;
                let pointer = { x: event.clientX, y: event.clientY };
                const move = e => {
                    pointer = { x: e.clientX, y: e.clientY };
                    this.dragRuleTo(pointer.x, pointer.y);
                };
                // A long list: the page scrolls while the pointer stays near its top or its bottom
                const scroll = setInterval(() => {
                    const step = pointer.y < DRAG_SCROLL_EDGE ? -12 : pointer.y > window.innerHeight - DRAG_SCROLL_EDGE ? 12 : 0;
                    if (step !== 0) {
                        window.scrollBy(0, step);
                        this.dragRuleTo(pointer.x, pointer.y);
                    }
                }, 30);
                const end = e => {
                    clearInterval(scroll);
                    window.removeEventListener('pointermove', move);
                    window.removeEventListener('pointerup', end);
                    window.removeEventListener('pointercancel', end);
                    this.endRuleDrag(e.type === 'pointercancel');
                };
                window.addEventListener('pointermove', move);
                window.addEventListener('pointerup', end);
                window.addEventListener('pointercancel', end);
            },

            /**
             * Moves the dragged rule to the place of the rule under the pointer, once the
             * pointer is past its middle (the rows have different heights: no flicker)
             * @param {number} x - Pointer abscissa (client)
             * @param {number} y - Pointer ordinate (client)
             */
            dragRuleTo(x, y) {
                const row = document.elementFromPoint(x, y)?.closest('.rule-row[data-rule-id]');
                if (!row || Number(row.dataset.ruleId) === Number(this.draggingRule)) {
                    return;
                }
                const from = this.rules.findIndex(r => Number(r.id) === Number(this.draggingRule));
                const to = this.rules.findIndex(r => Number(r.id) === Number(row.dataset.ruleId));
                const { top, height } = row.getBoundingClientRect();
                if (from < to ? y > top + height / 2 : y < top + height / 2) {
                    this.rules = moveRule(this.rules, from, to);
                }
            },

            /**
             * Drops the dragged rule: saves the order when it changed
             * @param {boolean} [cancelled] - The gesture was interrupted: the order before is shown again
             * @returns {Promise<void>}
             */
            async endRuleDrag(cancelled = false) {
                const before = this.ruleOrderBefore;
                const rule = this.rules.find(r => Number(r.id) === Number(this.draggingRule));
                this.draggingRule = null;
                if (cancelled) {
                    this.rules = before;
                } else if (rule && this.rules.some((r, index) => r.id !== before[index]?.id)) {
                    await this.saveRuleOrder(rule, before);
                }
            },

            /**
             * Saves the order of the rules shown for the household (PUT /rule/order) and
             * announces the new place of the rule moved; refused, the order before is shown again
             * @param {Object} rule - The rule moved
             * @param {Object[]} before - The rules in their order before
             * @returns {Promise<void>}
             */
            async saveRuleOrder(rule, before) {
                this.movingRule = rule.id;
                try {
                    this.rules = await getApiService().setRuleOrder(this.rules.map(r => Number(r.id)));
                    const position = this.rules.findIndex(r => Number(r.id) === Number(rule.id)) + 1;
                    this.ruleOrderAnnouncement = this.t('ruleMoved', { rule: this.ruleLabel(rule), position, count: this.rules.length });
                } catch (error) {
                    this.rules = before;
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.movingRule = null;
                }
            },

            /**
             * Applies the rules to the transactions of the database
             * @returns {Promise<void>}
             */
            async applyRules() {
                this.applyingRules = true;
                try {
                    const result = await getApiService().applyRules();
                    this.showToast(this.t(this.keepCategorized ? 'rulesAppliedUncategorized' : 'rulesApplied', { count: result.updated }));
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.applyingRules = false;
                }
            },

            /**
             * Lets the rules recategorize the categorized transactions of the history or not
             * @param {Event} [event] - Change of the switch: shown again as saved when refused
             * @returns {Promise<void>}
             */
            async toggleKeepCategorized(event) {
                this.switchingKeepCategorized = true;
                try {
                    this.keepCategorized = !!(await getApiService().updateRuleSettings(!this.keepCategorized)).keep_categorized;
                    this.showToast(this.t(this.keepCategorized ? 'rulesKeepCategorizedOn' : 'rulesKeepCategorizedOff'));
                } catch (error) {
                    this.showToast(this.apiErrorText(error));
                } finally {
                    this.switchingKeepCategorized = false;
                    // Vue does not patch a value that did not change (#342)
                    if (event && event.target) {
                        event.target.checked = this.keepCategorized;
                    }
                }
            }
        }
    };
}
