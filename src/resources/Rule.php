<?php

/**
 * Rule.php
 *
 * Categorization rules with conditions (#529): a rule gives its category to the
 * transactions that match all (or any) of its conditions on the label, the absolute amount
 * and the direction (Carbure\Lib\RuleMatcher). The rules are tried in the order of their
 * position: the first one that matches wins. Tables category_rule and
 * category_rule_condition (migration 2026-11-29_category_rule).
 *
 * The keyword rules (/category/keyword, older apps, MCP) work on top of this model: a
 * keyword rule is a simple rule (one condition "label contains", at most one "amount =").
 * The table bank_transaction_category_keyword keeps a copy of the simple rules, rewritten
 * after each change (syncLegacy()), for older versions of Carbure and the insights. Before
 * the migration, the rules are read from it (same order as before: the rules with an
 * amount first, then by id) and the /rule routes that write refuse with rule_migration.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Resources;

use Carbure\Lib\ApiError;
use Carbure\Lib\ApiRoute;
use Carbure\Lib\Db;
use Carbure\Lib\RuleConditions;
use Carbure\Lib\RuleMatcher;
use Carbure\Lib\Schema;
use Error;
use mysqli;

final class Rule {

    /** Transactions updated by one query when the rules are applied */
    private const BATCH = 500;

    /** Transactions shown by the preview of a rule */
    private const SAMPLES = 5;

    /**
     * Rewrite the rules from the keyword rules (bank_transaction_category_keyword): the
     * conversion of the migration 2026-11-29_category_rule, also run after the import of
     * an older backup and by the installer
     */
    private const FROM_KEYWORDS = [
        "DELETE FROM `category_rule_condition`",
        "DELETE FROM `category_rule`",
        "INSERT INTO `category_rule` (`id`, `position`, `category`, `notify`, `match_mode`, `enabled`)
            SELECT `id`, ROW_NUMBER() OVER (ORDER BY `amount` IS NULL, `id`), `category`, `notify`, 'all', 1
            FROM `bank_transaction_category_keyword`",
        "INSERT INTO `category_rule_condition` (`rule`, `field`, `operator`, `value`)
            SELECT `id`, 'label', 'contains', `keyword` FROM `bank_transaction_category_keyword` ORDER BY `id`",
        "INSERT INTO `category_rule_condition` (`rule`, `field`, `operator`, `value`)
            SELECT `id`, 'amount', '=', `amount` FROM `bank_transaction_category_keyword` WHERE `amount` IS NOT NULL ORDER BY `id`",
    ];

    /**
     * Check if the rules with conditions are there (migration 2026-11-29_category_rule).
     *
     * @return bool
     */
    public static function ready(): bool
    {
        return Schema::hasTable('category_rule_condition');
    }

    /**
     * Get the categorization rules, in the order in which they are tried.
     *
     * @return list<array<string, mixed>> The rules: id, position, category, category_name, notify, match (all, any),
     *                                    enabled, conditions [{field, operator, value}], created_at, updated_at
     */
    #[ApiRoute('/rule', method: 'GET')]
    public static function get(): array
    {
        return self::all();
    }

    /**
     * Add a categorization rule (administrators), tried after the others; a simple rule
     * with an amount (label contains + amount =) goes after the first rules with an amount
     * and before the first one without, as the keyword rules were sorted, so that "PAYPAL ·
     * 10.00" wins over "PAYPAL". It applies at once to the history (see apply()), where it is
     * the first rule to match.
     *
     * @param int                  $category   The category given to the transactions matched
     * @param array<mixed>         $conditions The conditions: [{field: label|amount|direction|account|day, operator, value}]
     * @param string|null          $match      all (every condition, default) or any (at least one)
     * @param bool|int|string|null $notify     Notify the household when a new transaction matches ("true"/"false" accepted)
     * @param bool|int|string|null $enabled    False to keep the rule without applying it ("true"/"false" accepted)
     * @return array<string, mixed> The rule, with applied: the transactions of the history recategorized
     * @throws Error If a field is invalid, the category does not exist or the migration is pending
     */
    #[ApiRoute('/rule', method: 'POST', admin: true, changes: ['categories', 'transactions'])]
    public static function create(int $category, array $conditions, ?string $match = 'all',
                                  bool|int|string|null $notify = false, bool|int|string|null $enabled = true): array
    {
        $fields = self::fields($category, $conditions, $match ?? 'all', $notify ?? false, $enabled ?? true);
        $id = Db::transaction(function () use ($fields): int {
            $id = self::insert($fields, self::isSimpleWithAmount($fields['conditions']) ? self::amountPosition(null) : self::endPosition());
            self::syncLegacy();
            return $id;
        });
        return self::find($id) + ['applied' => self::applyAll($id)];
    }

    /**
     * Modify a categorization rule (administrators): its place is kept. It applies at once
     * to the history (see apply()).
     *
     * @param int                  $id         The rule
     * @param int                  $category   The category given to the transactions matched
     * @param array<mixed>         $conditions The conditions: [{field: label|amount|direction|account|day, operator, value}]
     * @param string|null          $match      all or any (omitted: unchanged)
     * @param bool|int|string|null $notify     Notify the household when a new transaction matches (omitted: unchanged)
     * @param bool|int|string|null $enabled    False to keep the rule without applying it (omitted: unchanged)
     * @return array<string, mixed> The rule, with applied: the transactions of the history recategorized
     * @throws Error If not found, invalid or the migration is pending
     */
    #[ApiRoute('/rule', method: 'PUT', admin: true, changes: ['categories', 'transactions'])]
    public static function update(int $id, int $category, array $conditions, ?string $match = null,
                                  bool|int|string|null $notify = null, bool|int|string|null $enabled = null): array
    {
        self::requireReady();
        $rule = self::find($id);
        $fields = self::fields($category, $conditions, $match ?? $rule['match'], $notify ?? $rule['notify'], $enabled ?? $rule['enabled']);
        Db::transaction(function () use ($id, $fields): void {
            self::write($id, $fields);
            self::syncLegacy();
        });
        return self::find($id) + ['applied' => self::applyAll($id)];
    }

    /**
     * Delete a categorization rule (administrators): the transactions keep their category.
     *
     * @param int $id The rule
     * @return bool True if deleted
     * @throws Error If not found or the migration is pending
     */
    #[ApiRoute('/rule', method: 'DELETE', admin: true, changes: ['categories'])]
    public static function delete(int $id): bool
    {
        self::requireReady();
        return Db::transaction(function () use ($id): bool {
            if (Db::execute("DELETE FROM category_rule WHERE id = ?", "i", $id)->affected_rows === 0) {
                throw new ApiError("Rule not found", 404, 'rule_not_found');
            }
            self::syncLegacy();
            return true;
        });
    }

    /**
     * Change the order of the rules (administrators): the first rule of the list is tried
     * first. Nothing is applied to the history (see apply()).
     *
     * @param array<mixed> $ids Every rule id, in the new order
     * @return list<array<string, mixed>> The rules, in the new order
     * @throws Error 400 If the list is not exactly the rules; 409 if the migration is pending
     */
    #[ApiRoute('/rule/order', method: 'PUT', admin: true, changes: ['categories'])]
    public static function reorder(array $ids): array
    {
        self::requireReady();
        $order = array_values(array_map('intval', array_filter($ids, 'is_numeric')));
        $existing = array_map('intval', array_column(self::all(), 'id'));
        $sorted = $order;
        sort($sorted);
        sort($existing);
        if (count($order) !== count($ids) || $sorted !== $existing) {
            throw new ApiError("The order must list every rule once", 400, 'rule_order_invalid');
        }
        $rows = array_map(fn(int $index): array => [$index + 1, $order[$index]], array_keys($order));
        Db::transaction(function () use ($rows): void {
            if ($rows !== []) {
                Db::executeMany("UPDATE category_rule SET position = ? WHERE id = ?", "ii", $rows);
            }
            self::syncLegacy();
        });
        return self::all();
    }

    /**
     * Preview of a rule not saved (administrators): the transactions its conditions match,
     * whatever the other rules, and the most recent of them.
     *
     * @param array<mixed>    $conditions The conditions: [{field: label|amount|direction|account|day, operator, value}]
     * @param string|null     $match      all (default) or any
     * @param int|string|null $category   The category of the rule (optional: categorized is then 0)
     * @return array{matching: int, categorized: int, samples: list<array<string, mixed>>} matching (transactions),
     *         categorized (already with the category), samples (the most recent: id, date, label, amount, category)
     * @throws Error 400 If a condition is invalid
     */
    #[ApiRoute('/rule/count', method: 'POST', admin: true, changes: [])]
    public static function preview(array $conditions, ?string $match = 'all', int|string|null $category = null): array
    {
        $matcher = new RuleMatcher([['id' => 0, 'category' => (int)$category, 'match' => RuleConditions::mode($match ?? 'all'),
            'conditions' => RuleConditions::normalize($conditions)]]);
        // The real date is the one shown, and the one the conditions on the day test
        $result = Db::select("SELECT id, rdate AS date, label, amount, category, bank_name, account_number FROM bank_transaction
            ORDER BY bank_transaction.date DESC, id DESC", "");
        $count = ['matching' => 0, 'categorized' => 0, 'samples' => []];
        while ($row = $result->fetch_assoc()) {
            if ($matcher->firstOf($row) === null) {
                continue;
            }
            $count['matching']++;
            $count['categorized'] += (int)((string)$row['category'] === (string)$category);
            if (count($count['samples']) < self::SAMPLES) {
                unset($row['bank_name'], $row['account_number']);
                $count['samples'][] = $row;
            }
        }
        return $count;
    }

    /**
     * Number of transactions a saved rule categorizes (administrators): those it is the
     * first rule to match (a disabled rule: none).
     *
     * @param int $id The rule
     * @return array{matching: int, categorized: int} matching (transactions), categorized (with the category of the rule)
     * @throws Error 404 If not found
     */
    #[ApiRoute('/rule/count', method: 'GET', admin: true)]
    public static function count(int $id): array
    {
        return self::countOf($id, false);
    }

    /**
     * Number of transactions a saved rule categorizes (see matcherOf()).
     *
     * @param int  $id      The rule
     * @param bool $keyword True for a keyword route (see matcherOf())
     * @return array{matching: int, categorized: int} matching (transactions), categorized (with the category of the rule)
     * @throws Error 404 If not found
     */
    public static function countOf(int $id, bool $keyword): array
    {
        $rule = self::find($id);
        $matcher = self::matcherOf($id, $keyword);
        $result = Db::select("SELECT label, amount, category, bank_name, account_number, rdate FROM bank_transaction", "");
        $count = ['matching' => 0, 'categorized' => 0];
        while ($row = $result->fetch_assoc()) {
            if ((int)($matcher->firstOf($row)['id'] ?? 0) === $id) {
                $count['matching']++;
                $count['categorized'] += (int)((int)$row['category'] === (int)$rule['category']);
            }
        }
        return $count;
    }

    /**
     * Apply the rules to every transaction of the database (categorized ones included,
     * unless keep_categorized is on), except the ones whose category was chosen by hand:
     * the first matching rule gives its category. A split transaction and its parts keep
     * the categories of the split.
     *
     * @return array{updated: int} The number of transactions whose category changed
     */
    #[ApiRoute('/rule/apply', method: 'POST', admin: true, changes: ['transactions'])]
    public static function apply(): array
    {
        return ['updated' => self::applyAll(null)];
    }

    /**
     * The rules, in their order, with their conditions: from bank_transaction_category_keyword
     * before the migration.
     *
     * @return list<array<string, mixed>> The rules (see get())
     */
    public static function all(): array
    {
        if (!self::ready()) {
            return self::fromKeywords();
        }
        $rules = [];
        $sql = "SELECT r.id, r.position, r.category, c.name AS category_name, r.notify, r.match_mode AS `match`, r.enabled,
                r.created_at, r.updated_at
                FROM category_rule r JOIN bank_transaction_category c ON c.id = r.category ORDER BY r.position, r.id";
        foreach (Db::select($sql, "")->fetch_all(MYSQLI_ASSOC) as $row) {
            $rules[(int)$row['id']] = $row + ['conditions' => []];
        }
        foreach (Db::select("SELECT rule, field, operator, value FROM category_rule_condition ORDER BY id", "")->fetch_all(MYSQLI_ASSOC) as $condition) {
            if (isset($rules[(int)$condition['rule']])) {
                $rules[(int)$condition['rule']]['conditions'][] = ['field' => $condition['field'], 'operator' => $condition['operator'],
                    'value' => $condition['value']];
            }
        }
        return array_values($rules);
    }

    /**
     * The matcher of the rules, to categorize many transactions with one load of the rules.
     *
     * @return RuleMatcher The matcher
     */
    public static function matcher(): RuleMatcher
    {
        return new RuleMatcher(self::all());
    }

    /**
     * The keyword rules before the migration, as rules: "label contains" (+ "amount ="),
     * the rules with an amount first, then by id.
     *
     * @return list<array<string, mixed>> The rules (see get())
     */
    private static function fromKeywords(): array
    {
        $amount = Category::amountReady();
        $rows = Db::select("SELECT k.id, k.keyword, k.category, c.name AS category_name, k.notify, " . ($amount ? "k.amount" : "NULL AS amount") . "
            FROM bank_transaction_category_keyword k JOIN bank_transaction_category c ON c.id = k.category
            ORDER BY " . ($amount ? "k.amount IS NULL, " : "") . "k.id", "")->fetch_all(MYSQLI_ASSOC);
        $rules = [];
        foreach ($rows as $index => $row) {
            $conditions = [['field' => 'label', 'operator' => 'contains', 'value' => $row['keyword']]];
            if ($row['amount'] !== null) {
                $conditions[] = ['field' => 'amount', 'operator' => '=', 'value' => $row['amount']];
            }
            $rules[] = ['id' => $row['id'], 'position' => $index + 1, 'category' => $row['category'], 'category_name' => $row['category_name'],
                'notify' => $row['notify'], 'match' => 'all', 'enabled' => 1, 'conditions' => $conditions, 'created_at' => null, 'updated_at' => null];
        }
        return $rules;
    }

    /**
     * A rule by its id.
     *
     * @param int $id The rule
     * @return array<string, mixed> The rule (see get())
     * @throws Error 404 If not found
     */
    public static function find(int $id): array
    {
        foreach (self::all() as $rule) {
            if ((int)$rule['id'] === $id) {
                return $rule;
            }
        }
        throw new ApiError("Rule not found", 404, 'rule_not_found');
    }

    /**
     * Check and normalize the fields of a rule.
     *
     * @param int                  $category   The category
     * @param array<mixed>         $conditions The conditions
     * @param mixed                $match      all or any
     * @param bool|int|string      $notify     Notify ("true"/"false" accepted)
     * @param bool|int|string      $enabled    Enabled ("true"/"false" accepted)
     * @return array{category: int, conditions: list<array{field: string, operator: string, value: string}>, match: string, notify: int, enabled: int}
     * @throws Error If a field is invalid, the category does not exist or the migration is pending
     */
    private static function fields(int $category, array $conditions, mixed $match, bool|int|string $notify, bool|int|string $enabled): array
    {
        self::requireReady();
        if (!Db::queryOne("SELECT id FROM bank_transaction_category WHERE id = ?", "i", $category)) {
            throw new ApiError("Category not found", 404, 'category_not_found');
        }
        $conditions = RuleConditions::normalize($conditions);
        self::requireFields($conditions);
        return ['category' => $category, 'conditions' => $conditions, 'match' => RuleConditions::mode($match),
            'notify' => filter_var($notify, FILTER_VALIDATE_BOOLEAN) ? 1 : 0, 'enabled' => filter_var($enabled, FILTER_VALIDATE_BOOLEAN) ? 1 : 0];
    }

    /**
     * Refuse to write a rule before the migration 2026-11-29_category_rule.
     *
     * @return void
     * @throws ApiError 409 If the migration is pending
     */
    private static function requireReady(): void
    {
        if (!self::ready()) {
            throw new ApiError("The rules with conditions need the pending database migrations", 409, 'rule_migration');
        }
    }

    /**
     * Refuse a condition on the account or the day before the migration 2027-01-01_rule_condition_fields.
     *
     * @param list<array{field: string, operator: string, value: string}> $conditions The conditions
     * @return void
     * @throws ApiError 409 If the migration is pending
     */
    private static function requireFields(array $conditions): void
    {
        if (array_intersect(['account', 'day'], array_column($conditions, 'field')) !== []
            && !Schema::hasEnumValue('category_rule_condition', 'field', 'day')) {
            throw new ApiError("The conditions on the account and the day need the pending database migrations", 409, 'rule_migration');
        }
    }

    /**
     * Add a rule and its conditions (in a database transaction of the caller).
     *
     * @param array{category: int, conditions: list<array{field: string, operator: string, value: string}>, match: string, notify: int, enabled: int} $fields The fields (see fields())
     * @param int $position The place of the rule
     * @return int The id of the rule
     */
    private static function insert(array $fields, int $position): int
    {
        $id = (int)Db::execute("INSERT INTO category_rule (position, category, notify, match_mode, enabled) VALUES (?, ?, ?, ?, ?)",
            "iiisi", $position, $fields['category'], $fields['notify'], $fields['match'], $fields['enabled'])->insert_id;
        self::writeConditions($id, $fields['conditions']);
        return $id;
    }

    /**
     * Modify a rule and replace its conditions (in a database transaction of the caller).
     *
     * @param int $id The rule
     * @param array{category: int, conditions: list<array{field: string, operator: string, value: string}>, match: string, notify: int, enabled: int} $fields The fields (see fields())
     * @return void
     */
    private static function write(int $id, array $fields): void
    {
        Db::execute("UPDATE category_rule SET category = ?, notify = ?, match_mode = ?, enabled = ? WHERE id = ?",
            "iisii", $fields['category'], $fields['notify'], $fields['match'], $fields['enabled'], $id);
        Db::execute("DELETE FROM category_rule_condition WHERE rule = ?", "i", $id);
        self::writeConditions($id, $fields['conditions']);
    }

    /**
     * Write the conditions of a rule.
     *
     * @param int                                                              $id         The rule
     * @param list<array{field: string, operator: string, value: string}> $conditions The conditions
     * @return void
     */
    private static function writeConditions(int $id, array $conditions): void
    {
        Db::executeMany("INSERT INTO category_rule_condition (rule, field, operator, value) VALUES (?, ?, ?, ?)", "isss",
            array_map(fn(array $condition): array => [$id, $condition['field'], $condition['operator'], $condition['value']], $conditions));
    }

    /**
     * Whether conditions are those of a simple rule with an amount: "label contains" and
     * "amount =", nothing else.
     *
     * @param list<array{field: string, operator: string, value: string}> $conditions The conditions
     * @return bool True for a keyword with an amount
     */
    private static function isSimpleWithAmount(array $conditions): bool
    {
        $pairs = array_map(fn(array $condition): string => $condition['field'] . ' ' . $condition['operator'], $conditions);
        sort($pairs);
        return $pairs === ['amount =', 'label contains'];
    }

    /**
     * Place after every rule.
     *
     * @return int The position
     */
    private static function endPosition(): int
    {
        return (int)(Db::queryOne("SELECT MAX(position) AS position FROM category_rule", "")['position'] ?? 0) + 1;
    }

    /**
     * Place of a keyword rule with an amount, as the keyword rules were sorted: after the
     * first rules that have an amount, before the first one that has none (its followers
     * move down by one).
     *
     * @param int|null $except A rule left out (the one being moved)
     * @return int The position
     */
    private static function amountPosition(?int $except): int
    {
        foreach (self::all() as $rule) {
            if ((int)$rule['id'] !== $except && !in_array('amount', array_column($rule['conditions'], 'field'), true)) {
                Db::execute("UPDATE category_rule SET position = position + 1 WHERE position >= ?", "i", (int)$rule['position']);
                return (int)$rule['position'];
            }
        }
        return self::endPosition();
    }

    /**
     * Add a keyword rule (/category/keyword): label contains the keyword (+ amount =),
     * every condition required. A rule with an amount comes after the rules with an
     * amount, the others after every rule, as the keyword rules were sorted.
     *
     * @param string      $keyword  The keyword (upper case)
     * @param string|null $amount   The absolute amount ("10.00") or null for any amount
     * @param int         $category The category
     * @param int         $notify   1 to notify
     * @return int The id of the rule
     */
    public static function createSimple(string $keyword, ?string $amount, int $category, int $notify): int
    {
        return Db::transaction(function () use ($keyword, $amount, $category, $notify): int {
            $id = self::insert(self::simpleFields($keyword, $amount, $category, $notify),
                $amount === null ? self::endPosition() : self::amountPosition(null));
            self::syncLegacy();
            return $id;
        });
    }

    /**
     * Modify a keyword rule (/category/keyword): a rule that gets an amount moves after the
     * rules with an amount, one that loses it after every rule.
     *
     * @param int         $id       The rule
     * @param string      $keyword  The keyword (upper case)
     * @param string|null $amount   The absolute amount or null for any amount
     * @param int         $category The category
     * @param int         $notify   1 to notify
     * @param bool        $moved    True if the rule gets or loses its amount
     * @return void
     */
    public static function updateSimple(int $id, string $keyword, ?string $amount, int $category, int $notify, bool $moved): void
    {
        Db::transaction(function () use ($id, $keyword, $amount, $category, $notify, $moved): void {
            self::write($id, self::simpleFields($keyword, $amount, $category, $notify));
            if ($moved) {
                Db::execute("UPDATE category_rule SET position = ? WHERE id = ?", "ii",
                    $amount === null ? self::endPosition() : self::amountPosition($id), $id);
            }
            self::syncLegacy();
        });
    }

    /**
     * Fields of a keyword rule.
     *
     * @param string      $keyword  The keyword (upper case)
     * @param string|null $amount   The absolute amount or null
     * @param int         $category The category
     * @param int         $notify   1 to notify
     * @return array{category: int, conditions: list<array{field: string, operator: string, value: string}>, match: string, notify: int, enabled: int}
     */
    private static function simpleFields(string $keyword, ?string $amount, int $category, int $notify): array
    {
        $conditions = [['field' => 'label', 'operator' => 'contains', 'value' => $keyword]];
        if ($amount !== null) {
            $conditions[] = ['field' => 'amount', 'operator' => '=', 'value' => $amount];
        }
        return ['category' => $category, 'conditions' => $conditions, 'match' => 'all', 'notify' => $notify, 'enabled' => 1];
    }

    /**
     * The keyword rules: the simple rules (see RuleConditions::simple()) with their keyword
     * and amount, sorted by category, keyword and amount.
     *
     * @return list<array<string, mixed>> The rules: id, keyword, category, category_name, notify, amount (null: any amount)
     */
    public static function keywords(): array
    {
        $keywords = [];
        foreach (self::all() as $rule) {
            $simple = RuleConditions::simple($rule);
            if ($simple !== null) {
                $keywords[] = ['id' => $rule['id'], 'keyword' => $simple[0], 'category' => $rule['category'],
                    'category_name' => $rule['category_name'], 'notify' => $rule['notify'], 'amount' => $simple[1]];
            }
        }
        usort($keywords, fn(array $a, array $b): int => [$a['category_name'], $a['keyword'], $a['amount'] ?? '']
            <=> [$b['category_name'], $b['keyword'], $b['amount'] ?? '']);
        return $keywords;
    }

    /**
     * Rewrite bank_transaction_category_keyword with the simple rules (enabled, in their
     * order; of two with the same keyword and amount, the first), for older versions of
     * Carbure and the insights. In a database transaction of the caller.
     *
     * @return void
     */
    public static function syncLegacy(): void
    {
        $rows = [];
        foreach (self::all() as $rule) {
            $simple = RuleConditions::simple($rule);
            if ($simple !== null) {
                $rows[] = [(int)$rule['id'], $simple[0], (int)$rule['category'], (int)$rule['notify'], $simple[1]];
            }
        }
        Db::query("DELETE FROM bank_transaction_category_keyword");
        if ($rows !== []) {
            Db::executeMany("INSERT IGNORE INTO bank_transaction_category_keyword (id, keyword, category, notify, amount) VALUES (?, ?, ?, ?, ?)",
                "isiis", $rows);
        }
    }

    /**
     * Rewrite the rules from bank_transaction_category_keyword, as the migration
     * 2026-11-29_category_rule does: after the import of a backup that only has keyword
     * rules, after the installer added its rules.
     *
     * @param mysqli $db The connection
     * @return void
     */
    public static function fromKeywordTable(mysqli $db): void
    {
        foreach (self::FROM_KEYWORDS as $sql) {
            $db->query($sql);
        }
    }

    /**
     * Delete the conditions whose rule is no longer there (import of a backup).
     *
     * @return void
     */
    public static function dropOrphans(): void
    {
        Db::query("DELETE c FROM category_rule_condition c LEFT JOIN category_rule r ON r.id = c.rule WHERE r.id IS NULL");
    }

    /**
     * Title of a rule in a notification: the text of its first condition on the label
     * (except "does not contain"), else the name of its category.
     *
     * @param array<string, mixed> $rule The rule (see get())
     * @return string The title
     */
    public static function title(array $rule): string
    {
        foreach ($rule['conditions'] as $condition) {
            if ($condition['field'] === 'label' && $condition['operator'] !== 'not_contains') {
                return (string)$condition['value'];
            }
        }
        return (string)($rule['category_name'] ?? '');
    }

    /**
     * SQL condition (to add with AND) of the transactions whose category the rules may
     * change. A category chosen by hand is never overwritten. With keep_categorized, only
     * the uncategorized transactions and the ones categorized by a rule (not the ones of
     * unknown origin, categorized before the migration 2026-11-02_category_source).
     *
     * @return string " AND ..." or ""
     */
    private static function overwritable(): string
    {
        if (!Transaction::categorySourceReady()) {
            return Category::keepCategorized() ? " AND category = 0" : "";
        }
        return Category::keepCategorized()
            ? " AND (category = 0 OR category_source = '" . Transaction::SOURCE_RULE . "')"
            : " AND NOT (category_source <=> '" . Transaction::SOURCE_MANUAL . "')";
    }

    /**
     * Apply the rules to the history (categorized transactions included, unless
     * keep_categorized is on), except the categories chosen by hand, a split transaction
     * and its parts: the first matching rule gives its category. The transactions are
     * read once and updated by batches.
     *
     * @param int|null $only    Only the transactions this rule is the first to match (null: every rule)
     * @param bool     $keyword True for a keyword route (see matcherOf())
     * @return int The number of transactions whose category changed
     */
    public static function applyAll(?int $only, bool $keyword = false): int
    {
        $matcher = $only === null ? self::matcher() : self::matcherOf($only, $keyword);
        $result = Db::select("SELECT id, label, category, amount, bank_name, account_number, rdate FROM bank_transaction WHERE " . Transaction::NOT_SPLIT . self::overwritable(), "");
        $changes = [];
        while ($row = $result->fetch_assoc()) {
            $rule = $matcher->firstOf($row);
            if ($rule === null || ($only !== null && (int)$rule['id'] !== $only) || (int)$rule['category'] === (int)$row['category']) {
                continue;
            }
            $changes[(int)$rule['category']][] = (int)$row['id'];
        }
        return self::recategorize($changes);
    }

    /**
     * The rules that decide whether a transaction belongs to one rule: every rule (the
     * first matching rule wins), or for a keyword route (/category/keyword, as the keyword
     * rules always did) the rule itself and only the rules with an amount placed before it,
     * so that a keyword rule added or changed in the portal of today applies to every
     * transaction it matches but those of a more specific rule.
     *
     * @param int  $id      The rule
     * @param bool $keyword True for a keyword route
     * @return RuleMatcher The matcher
     */
    private static function matcherOf(int $id, bool $keyword): RuleMatcher
    {
        $rules = self::all();
        if (!$keyword) {
            return new RuleMatcher($rules);
        }
        $kept = [];
        foreach ($rules as $rule) {
            if ((int)$rule['id'] === $id) {
                $kept[] = $rule;
                break;
            }
            if (in_array('amount', array_column($rule['conditions'], 'field'), true)) {
                $kept[] = $rule;
            }
        }
        return new RuleMatcher($kept);
    }

    /**
     * Give their category to transactions, by batches.
     *
     * @param array<int, list<int>> $changes The transaction ids by category
     * @return int The number of transactions updated
     */
    private static function recategorize(array $changes): int
    {
        $updated = 0;
        foreach ($changes as $category => $ids) {
            foreach (array_chunk($ids, self::BATCH) as $batch) {
                $sql = "UPDATE bank_transaction SET category = ?" . Transaction::sourceSql(Transaction::SOURCE_RULE)
                    . " WHERE id IN (" . implode(', ', array_fill(0, count($batch), '?')) . ")";
                $updated += (int)Db::execute($sql, "i" . str_repeat('i', count($batch)), $category, ...$batch)->affected_rows;
            }
        }
        return $updated;
    }
}
