<?php

use Carbure\Lib\ApiError;
use Carbure\Lib\Db;
use Carbure\Lib\Migrator;
use Carbure\Lib\Schema;
use Carbure\Resources\Backup;
use Carbure\Resources\Bank;
use Carbure\Resources\Category;
use Carbure\Resources\Purge;
use Carbure\Resources\Rule;

/**
 * Categorization rules with conditions (#529): routes /rule, order, apply and count, the
 * keyword routes on top of them, the migration of the keyword rules, the backup.
 *
 * Data set (DatabaseTestCase): rules SUPERMARCHE (2), EDF (3), SALAIRE (4); transactions
 * u1 CB SUPERMARCHE -80 (2), u2 PRLV SEPA EDF -50 (3), u3 VIR SALAIRE 2000 (4),
 * u4 CB 100% BIO -10 (0), u5 CB SUPERMARCHE ANCIEN -5 (2).
 */
class RuleTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loginAs(self::ADMIN);
    }

    private function category($uuid)
    {
        return (int)Db::queryOne("SELECT category FROM bank_transaction WHERE uuid = ?", "s", $uuid)['category'];
    }

    private function condition($field, $operator, $value)
    {
        return ['field' => $field, 'operator' => $operator, 'value' => $value];
    }

    private function keywordTable()
    {
        return Db::select("SELECT id, keyword, category, notify, amount FROM bank_transaction_category_keyword ORDER BY id", "")->fetch_all(MYSQLI_ASSOC);
    }

    public function testTheKeywordRulesAreRulesWithConditions()
    {
        $rules = Rule::get();
        $this->assertSame(['1', '2', '3'], array_column($rules, 'id'));
        $this->assertSame(['Supermarché', 'Énergie', 'Salaire'], array_column($rules, 'category_name'));
        $this->assertSame('all', $rules[0]['match']);
        $this->assertSame([$this->condition('label', 'contains', 'SUPERMARCHE')], $rules[0]['conditions']);
        $this->assertNotEmpty($rules[0]['created_at']);
    }

    public function testCreateUpdateAndDelete()
    {
        $rule = Rule::create(1, [$this->condition('label', 'starts_with', 'cb '), $this->condition('amount', '<', '20'),
            $this->condition('direction', '=', 'debit')], 'all', 'true');
        // Tried after the others, applied at once where it is the first to match: CB 100% BIO
        $this->assertSame('4', (string)$rule['position']);
        $this->assertSame([1, '1', 'CB'], [$rule['applied'], (string)$rule['notify'], $rule['conditions'][0]['value']]);
        $this->assertSame('20.00', $rule['conditions'][1]['value']);
        $this->assertSame([1, 2], [$this->category('u4'), $this->category('u5')]);
        // Not a keyword rule: not listed by /category/keyword, not copied in the keyword table
        $this->assertCount(3, Category::getKeywords());
        $this->assertCount(3, $this->keywordTable());

        // Modified: omitted fields unchanged
        $updated = Rule::update((int)$rule['id'], 3, [$this->condition('label', 'contains', 'BIO')]);
        $this->assertSame(['1', '1', 'all', 1], [(string)$updated['notify'], (string)$updated['enabled'], $updated['match'], $updated['applied']]);
        $this->assertSame(3, $this->category('u4'));
        // Now a keyword rule
        $this->assertSame(['BIO', 3], [$this->keywordTable()[3]['keyword'], (int)$this->keywordTable()[3]['category']]);
        $this->assertSame('BIO', array_column(Category::getKeywords(), 'keyword', 'id')[$rule['id']]);

        // Disabled: kept, not applied, not a keyword rule
        $disabled = Rule::update((int)$rule['id'], 1, [$this->condition('label', 'contains', 'BIO')], null, null, 'false');
        $this->assertSame([0, '0'], [$disabled['applied'], (string)$disabled['enabled']]);
        $this->assertSame(3, $this->category('u4'));
        $this->assertCount(3, $this->keywordTable());

        $this->assertTrue(Rule::delete((int)$rule['id']));
        $this->assertCount(3, Rule::get());
        $this->assertSame(0, (int)Db::queryOne("SELECT COUNT(*) AS n FROM category_rule_condition WHERE rule = ?", "i", $rule['id'])['n']);
    }

    public function testInvalidRules()
    {
        $label = [$this->condition('label', 'contains', 'BIO')];
        $cases = [
            [fn() => Rule::create(99, $label), 404, 'category_not_found'],
            [fn() => Rule::create(1, []), 400, 'rule_conditions_empty'],
            [fn() => Rule::create(1, $label, 'first'), 400, 'rule_match_invalid'],
            [fn() => Rule::create(1, [$this->condition('amount', 'contains', '10')]), 400, 'rule_condition_operator_invalid'],
            [fn() => Rule::update(99, 1, $label), 404, 'rule_not_found'],
            [fn() => Rule::delete(99), 404, 'rule_not_found'],
            [fn() => Rule::count(99), 404, 'rule_not_found'],
            [fn() => Rule::reorder([1, 2]), 400, 'rule_order_invalid'],
            [fn() => Rule::reorder([1, 2, 2]), 400, 'rule_order_invalid'],
            [fn() => Rule::reorder([1, 2, 'x']), 400, 'rule_order_invalid'],
            [fn() => Rule::reorder([1, 2, 3, 4]), 400, 'rule_order_invalid'],
        ];
        foreach ($cases as $index => [$call, $code, $error]) {
            try {
                $call();
                $this->fail("Case $index accepted");
            } catch (ApiError $e) {
                $this->assertSame([$code, $error], [$e->getCode(), $e->getErrorCode()], "Case $index");
            }
        }
    }

    public function testTheFirstMatchingRuleWinsAndTheOrderCanChange()
    {
        // CB SUPERMARCHE of 80 to category 1 by a rule tried after the keyword rule SUPERMARCHE: no effect
        $big = Rule::create(1, [$this->condition('label', 'contains', 'SUPERMARCHE'), $this->condition('amount', '>', '50')]);
        $this->assertSame(0, $big['applied']);
        $this->assertSame(['matching' => 0, 'categorized' => 0], Rule::count((int)$big['id']));

        // First: it wins for the large expense only
        $rules = Rule::reorder([$big['id'], 1, 2, 3]);
        $this->assertSame([(string)$big['id'], '1', '2', '3'], array_column($rules, 'id'));
        $this->assertSame(['1', '2', '3', '4'], array_map('strval', array_column($rules, 'position')));
        $this->assertSame(['updated' => 1], Rule::apply());
        $this->assertSame([1, 2], [$this->category('u1'), $this->category('u5')]);
        $this->assertSame(['matching' => 1, 'categorized' => 1], Rule::count((int)$big['id']));
        $this->assertSame(['matching' => 1, 'categorized' => 1], Category::countKeyword(1));
        $this->assertSame(1, Category::find(['label' => 'CB SUPERMARCHE', 'amount' => -80]));
        $this->assertSame(2, Category::find(['label' => 'CB SUPERMARCHE', 'amount' => -8]));
        // The keyword table keeps the simple rules in their order
        $this->assertSame(['1', '2', '3'], array_column($this->keywordTable(), 'id'));
    }

    public function testANewSimpleRuleWithAnAmountGoesBeforeTheRulesWithoutOne()
    {
        // SUPERMARCHE of 80 to category 1, added after the keyword rule SUPERMARCHE but placed before it: it wins at once
        $big = Rule::create(1, [$this->condition('label', 'contains', 'SUPERMARCHE'), $this->condition('amount', '=', '80')]);
        $this->assertSame([1, 1], [(int)$big['position'], $big['applied']]);
        $this->assertSame([(string)$big['id'], '1', '2', '3'], array_column(Rule::get(), 'id'));
        $this->assertSame([1, 2], [$this->category('u1'), $this->category('u5')]);
        $this->assertSame(1, Category::find(['label' => 'CB SUPERMARCHE', 'amount' => -80]));
        $this->assertSame(2, Category::find(['label' => 'CB SUPERMARCHE', 'amount' => -8]));

        // A second one goes after it, still before the rules without amount
        $small = Rule::create(3, [$this->condition('amount', '=', '50'), $this->condition('label', 'contains', 'EDF')]);
        $rules = Rule::get();
        $this->assertSame([(string)$big['id'], (string)$small['id'], '1', '2', '3'], array_column($rules, 'id'));
        $this->assertSame(['1', '2', '3', '4', '5'], array_map('strval', array_column($rules, 'position')));

        // Any other condition with the amount: after every rule
        $other = Rule::create(1, [$this->condition('label', 'contains', 'EDF'), $this->condition('amount', '>', '40')]);
        $this->assertSame(6, (int)$other['position']);
    }

    public function testApplyKeepsTheCategoriesChosenByHandAndTheSplits()
    {
        Db::query("UPDATE bank_transaction SET category = 4, category_source = 'manual' WHERE uuid = 'u5'");
        Db::query("UPDATE bank_transaction SET category = 0 WHERE uuid = 'u1'");
        $this->assertSame(['updated' => 1], Rule::apply());
        $this->assertSame([2, 4], [$this->category('u1'), $this->category('u5')]);
        $this->assertSame('rule', Db::queryOne("SELECT category_source FROM bank_transaction WHERE uuid = 'u1'", "")['category_source']);

        // Keep the categories: a transaction categorized by hand before the origin was recorded stays
        Category::updateKeywordSettings(true);
        Db::query("UPDATE bank_transaction SET category = 1, category_source = NULL WHERE uuid = 'u1'");
        $this->assertSame(['updated' => 0], Rule::apply());
        $this->assertSame(1, $this->category('u1'));
    }

    public function testApplyByBatches()
    {
        $rows = [];
        for ($i = 0; $i < 1203; $i++) {
            $rows[] = ["b$i", $this->day(1), $this->day(1), 'CB AMAZON ' . $i, $i % 2 ? -12.5 : 80];
        }
        Db::executeMany("INSERT INTO bank_transaction (uuid, date, rdate, type, label, category, amount, card, pointed, user)
            VALUES (?, ?, ?, 7, ?, 0, ?, '', 0, 1)", "ssssd", $rows);
        $rule = Rule::create(1, [$this->condition('label', 'contains', 'AMAZON'), $this->condition('direction', '=', 'debit')]);
        $this->assertSame(601, $rule['applied']);
        $this->assertSame(601, (int)Db::queryOne("SELECT COUNT(*) AS n FROM bank_transaction WHERE category = 1", "")['n']);
    }

    public function testPreviewOfARuleNotSaved()
    {
        $preview = Rule::preview([$this->condition('label', 'starts_with', 'cb'), $this->condition('amount', '<=', '10')], 'all', '2');
        $this->assertSame(2, $preview['matching']);
        $this->assertSame(1, $preview['categorized']);
        $this->assertSame(['u4', 'u5'], array_map(fn($row) => Db::queryOne("SELECT uuid FROM bank_transaction WHERE id = ?", "i", $row['id'])['uuid'],
            $preview['samples']));
        $this->assertSame(['id', 'date', 'label', 'amount', 'category'], array_keys($preview['samples'][0]));
        // Whatever the other rules; any: at least one condition
        $any = Rule::preview([$this->condition('direction', '=', 'credit'), $this->condition('label', 'contains', 'EDF')], 'any');
        $this->assertSame([2, 0], [$any['matching'], $any['categorized']]);
        // Nothing saved
        $this->assertCount(3, Rule::get());
    }

    public function testConditionsOnTheAccountAndTheDay()
    {
        Db::execute("UPDATE bank_transaction SET label = 'VIR EPARGNE', rdate = '2026-10-05', date = '2026-10-07', bank_name = 'bank', account_number = '00040000001', category = 0 WHERE uuid = ?", "s", 'u5');
        $account = '00040000001@bank';
        $conditions = [$this->condition('account', '=', $account), $this->condition('day', '<=', '05')];
        $preview = Rule::preview($conditions);
        $this->assertSame([1, '2026-10-05'], [$preview['matching'], $preview['samples'][0]['date']], 'The real date');
        $this->assertSame(0, Rule::preview([$this->condition('account', '=', $account), $this->condition('day', '>', '5')])['matching']);

        $rule = Rule::create(3, $conditions);
        $this->assertSame([1, 3], [$rule['applied'], $this->category('u5')]);
        $this->assertSame([$this->condition('account', '=', $account), $this->condition('day', '<=', '5')], Rule::find((int)$rule['id'])['conditions']);
        $this->assertSame(1, Rule::count((int)$rule['id'])['matching']);
        // Not a keyword rule; kept by a backup
        $this->assertCount(3, $this->keywordTable());
        $backup = json_decode($this->callRoute('GET', '/backup/export', ['datasets' => 'category_rules,rule_conditions']), true)['datasets'];
        $before = Rule::get();
        Backup::import($backup);
        $this->assertSame($before, Rule::get());
    }

    public function testBeforeTheirMigrationTheAccountAndTheDayAreRefused()
    {
        $restore = (string)Db::queryOne("SHOW CREATE TABLE category_rule_condition", "")['Create Table'];
        preg_match("/`field` (enum\(.*?\))/", $restore, $type);
        Db::query("ALTER TABLE category_rule_condition MODIFY `field` enum('label','amount','direction') NOT NULL");
        Schema::forget();
        try {
            $this->assertSame('BIO', Rule::create(1, [$this->condition('label', 'contains', 'BIO')])['conditions'][0]['value']);
            Rule::create(1, [$this->condition('day', '=', '5')]);
            $this->fail('Saved before the migration');
        } catch (ApiError $e) {
            $this->assertSame([409, 'rule_migration'], [$e->getCode(), $e->getErrorCode()]);
        } finally {
            Db::query("ALTER TABLE category_rule_condition MODIFY `field` $type[1] NOT NULL COMMENT 'What is tested on the transaction'");
            Schema::forget();
        }
    }

    public function testRoutes()
    {
        $conditions = [$this->condition('label', 'contains', 'bio'), $this->condition('amount', '=', '10')];
        $created = json_decode($this->callRoute('POST', '/rule', ['category' => 1, 'conditions' => $conditions, 'notify' => 'false']), true);
        $this->assertSame(1, $created['applied']);
        $this->assertSame('BIO', $created['conditions'][0]['value']);
        $this->assertCount(4, json_decode($this->callRoute('GET', '/rule'), true));
        $count = json_decode($this->callRoute('POST', '/rule/count', ['conditions' => $conditions]), true);
        $this->assertSame(1, $count['matching']);
        $this->assertSame(['matching' => 1, 'categorized' => 1], json_decode($this->callRoute('GET', '/rule/count', ['id' => $created['id']]), true));
        $order = json_decode($this->callRoute('PUT', '/rule/order', ['ids' => [$created['id'], 3, 2, 1]]), true);
        $this->assertSame($created['id'], $order[0]['id']);
        $this->assertSame(['updated' => 0], json_decode($this->callRoute('POST', '/rule/apply'), true));
        $this->assertSame('true', $this->callRoute('DELETE', '/rule', ['id' => $created['id']]));

        // Read by every member, written by the administrators
        $this->loginAs(self::USER);
        $this->assertCount(3, json_decode($this->callRoute('GET', '/rule'), true));
        $this->assertAdminOnly(['POST /rule', 'PUT /rule', 'DELETE /rule', 'PUT /rule/order', 'POST /rule/count', 'GET /rule/count', 'POST /rule/apply']);
    }

    public function testKeywordRoutesOnTopOfTheRules()
    {
        $any = Category::createKeyword('paypal', 1);
        $ten = Category::createKeyword('PAYPAL', 3, true, '10');
        // The rule with an amount comes before the first rule without amount, as the keyword rules were sorted
        $this->assertSame([(string)$ten['id'], '1', '2', '3', (string)$any['id']], array_map('strval', array_column(Rule::get(), 'id')));
        $rule = Rule::find($ten['id']);
        $this->assertSame([$this->condition('label', 'contains', 'PAYPAL'), $this->condition('amount', '=', '10.00')], $rule['conditions']);
        $copied = $this->keywordTable();
        $this->assertSame(['PAYPAL', '3', '1', '10.00'], array_values(array_slice(end($copied), 1)));

        // Losing its amount, it goes after every rule; getting one back, before the rules without amount
        Category::deleteKeyword($any['id']);
        Category::updateKeyword($ten['id'], 'PAYPAL', 3, true, '');
        $this->assertSame([(string)$ten['id']], array_slice(array_map('strval', array_column(Rule::get(), 'id')), -1));
        Category::updateKeyword($ten['id'], 'PAYPAL', 3, true, '12');
        $this->assertSame((string)$ten['id'], (string)Rule::get()[0]['id']);

        // A rule with conditions is not a keyword rule: the keyword routes do not see it
        $advanced = Rule::create(1, [$this->condition('label', 'ends_with', 'EUROPE')]);
        try {
            Category::updateKeyword((int)$advanced['id'], 'EUROPE', 1);
            $this->fail('Rule with conditions changed by the keyword route');
        } catch (ApiError $e) {
            $this->assertSame('rule_not_found', $e->getErrorCode());
        }
        // A keyword rule is unique by keyword and amount
        try {
            Category::createKeyword('EDF', 1);
            $this->fail('Duplicate keyword accepted');
        } catch (ApiError $e) {
            $this->assertSame('keyword_exists', $e->getErrorCode());
        }
        // Its id is shared: the keyword route deletes it
        $this->assertTrue(Category::deleteKeyword((int)$advanced['id']));
        $this->expectException(ApiError::class);
        Category::deleteKeyword((int)$advanced['id']);
    }

    public function testNotificationOfARuleWithConditions()
    {
        FakePushRelay::start();
        Rule::create(1, [$this->condition('amount', '>', '100'), $this->condition('direction', '=', 'debit')], 'all', true);
        $this->assertSame(0, Bank::alertRuleMatches([['label' => 'CB FNAC', 'amount' => -50.0, 'date' => $this->day(1)]]));
        // One notification per user (3), titled by the category without a label condition
        $this->assertSame(3, Bank::alertRuleMatches([['label' => 'CB FNAC', 'amount' => -150.0, 'date' => $this->day(1)]]));
        $this->assertStringContainsString('Alimentation', json_encode(FakePushRelay::requests(), JSON_UNESCAPED_UNICODE));
    }

    public function testMigrationOfTheKeywordRules()
    {
        Db::query("DROP TABLE category_rule_condition, category_rule");
        Db::query("DELETE FROM schema_migrations WHERE version = '2026-11-29_category_rule'");
        Db::query("INSERT INTO bank_transaction_category_keyword (id, keyword, category, notify, amount) VALUES
            (7, 'PAYPAL', 1, 1, NULL), (8, 'PAYPAL', 3, 0, 10.00), (9, 'AMAZON', 3, 0, 25.50)");
        Schema::forget();
        try {
            // Before the migration: the same rules, read from the keyword table
            $before = Rule::get();
            $this->assertSame(['8', '9', '1', '2', '3', '7'], array_column($before, 'id'));
            $this->assertSame(3, Category::find(['label' => 'PAYPAL EUROPE', 'amount' => -10]));
            try {
                Rule::create(1, [$this->condition('label', 'contains', 'X')]);
                $this->fail('Rule written before the migration');
            } catch (ApiError $e) {
                $this->assertSame([409, 'rule_migration'], [$e->getCode(), $e->getErrorCode()]);
            }
            $this->assertNotContains('category_rules', Backup::available(['rules', 'category_rules', 'rule_conditions']));

            $this->assertContains('2026-11-29_category_rule', (new Migrator(Db::getConnection()))->migrate());
            Schema::forget();
            $after = Rule::get();
            // Same ids, order and conditions
            $this->assertSame(['8', '9', '1', '2', '3', '7'], array_column($after, 'id'));
            $this->assertSame(['1', '2', '3', '4', '5', '6'], array_map('strval', array_column($after, 'position')));
            $this->assertSame(array_column($before, 'conditions'), array_column($after, 'conditions'));
            $this->assertSame([$this->condition('label', 'contains', 'PAYPAL'), $this->condition('amount', '=', '10.00')], $after[0]['conditions']);
            $this->assertSame(['1', '0'], [(string)$after[5]['notify'], (string)$after[0]['notify']]);
            $this->assertSame(3, Category::find(['label' => 'PAYPAL EUROPE', 'amount' => -10]));
            $this->assertSame(1, Category::find(['label' => 'PAYPAL EUROPE', 'amount' => -11]));
        } finally {
            Schema::forget();
        }
    }

    public function testAMigrationStoppedBeforeConvertingTheRulesIsRunAgain()
    {
        // Stopped after creating the tables: no rule converted, no comment on category_rule
        Db::query("DELETE FROM schema_migrations WHERE version = '2026-11-29_category_rule'");
        Db::query("DELETE FROM category_rule");
        Db::query("ALTER TABLE category_rule COMMENT = ''");
        try {
            // Not recorded as applied: run again, the keyword rules converted
            $this->assertContains('2026-11-29_category_rule', (new Migrator(Db::getConnection()))->migrate());
            Schema::forget();
            $keywords = (int)Db::queryOne("SELECT COUNT(*) AS n FROM bank_transaction_category_keyword", "")['n'];
            $this->assertGreaterThan(0, $keywords);
            $this->assertCount($keywords, Rule::get());
            $comment = Db::queryOne("SELECT TABLE_COMMENT AS c FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'category_rule'", "");
            $this->assertSame('Categorization rules with conditions', $comment['c']);
        } finally {
            Schema::forget();
        }
    }

    public function testBeforeTheMigrationTheKeywordRoutesKeepWorking()
    {
        $this->withoutRuleTables(function () {
            $rule = Category::createKeyword('BIO', 1);
            $this->assertSame(1, $rule['applied']);
            $this->assertSame(['matching' => 1, 'categorized' => 1], Category::countKeyword($rule['id']));
            $this->assertSame('BIO', Rule::get()[3]['conditions'][0]['value']);
            $this->assertSame(1, Category::updateKeyword($rule['id'], 'BIO', 3)['applied']);
            $this->assertSame(['updated' => 0], Category::applyKeywords());
            $this->assertTrue(Category::deleteKeyword($rule['id']));
            $this->assertSame(['categories', 'rules'], Backup::available(['categories', 'rules', 'category_rules', 'rule_conditions']));
        });
    }

    public function testBackupRoundTrip()
    {
        $rule = Rule::create(1, [$this->condition('label', 'not_contains', 'VIR'), $this->condition('amount', '>=', '1000')], 'any', true, false);
        $backup = json_decode($this->callRoute('GET', '/backup/export', ['datasets' => 'rules,category_rules,rule_conditions']), true)['datasets'];
        $this->assertSame([3, 4, 5], [count($backup['rules']), count($backup['category_rules']), count($backup['rule_conditions'])]);
        $this->assertSame(['id', 'position', 'category', 'notify', 'match_mode', 'enabled', 'created_at', 'updated_at'], array_keys($backup['category_rules'][3]));
        $before = Rule::get();

        Db::query("DELETE FROM category_rule");
        Db::query("DELETE FROM bank_transaction_category_keyword");
        $imported = Backup::import($backup)['imported'];
        $this->assertSame(['rules' => 3, 'category_rules' => 4, 'rule_conditions' => 5], $imported);
        $this->assertSame($before, Rule::get());
        $this->assertSame('any', Rule::find((int)$rule['id'])['match']);

        // The rules with conditions alone: the keyword table is rewritten from them
        Db::query("DELETE FROM bank_transaction_category_keyword");
        Backup::import(['category_rules' => $backup['category_rules'], 'rule_conditions' => $backup['rule_conditions']]);
        $this->assertCount(3, $this->keywordTable());

        // An older backup, with the keyword rules only: they become the rules
        Backup::import(['rules' => [['id' => 9, 'keyword' => 'BOULANGERIE', 'category' => 1, 'notify' => true, 'amount' => 2.5]]]);
        $rules = Rule::get();
        $this->assertSame(['9'], array_column($rules, 'id'));
        $this->assertSame([$this->condition('label', 'contains', 'BOULANGERIE'), $this->condition('amount', '=', '2.50')], $rules[0]['conditions']);

        // Conditions checked as when saved; a condition without rule is dropped
        $conditions = $backup['rule_conditions'];
        $conditions[0]['operator'] = '>';
        try {
            Backup::import(['rule_conditions' => $conditions]);
            $this->fail('Invalid condition imported');
        } catch (Error $e) {
            $this->assertStringContainsString('rule_conditions, row 1', $e->getMessage());
        }
        $conditions[0]['operator'] = 'contains';
        $conditions[0]['value'] = 'bio';
        $conditions[0]['rule'] = 9;
        Backup::import(['rule_conditions' => $conditions]);
        $this->assertSame([$this->condition('label', 'contains', 'BIO')], Rule::get()[0]['conditions']);
        $this->assertSame(1, (int)Db::queryOne("SELECT COUNT(*) AS n FROM category_rule_condition", "")['n']);
        $this->assertSame('BIO', $this->keywordTable()[0]['keyword']);
    }

    public function testPurgeTheRules()
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.10';
        try {
            $datasets = array_column(Purge::get()['datasets'], 'dependents', 'name');
            $this->assertSame(['category_rules', 'rule_conditions'], $datasets['rules']);
            $this->assertSame(['rules', 'rule_conditions'], $datasets['category_rules']);
            $purged = Purge::purge(['rules', 'category_rules', 'rule_conditions'])['purged'];
            $this->assertSame(['rules' => 3, 'category_rules' => 3, 'rule_conditions' => 3], $purged);
            $this->assertSame([], Rule::get());
        } finally {
            unset($_SERVER['REMOTE_ADDR']);
        }
    }
}
