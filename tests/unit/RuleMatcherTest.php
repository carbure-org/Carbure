<?php

use Carbure\Lib\ApiError;
use Carbure\Lib\RuleConditions;
use Carbure\Lib\RuleMatcher;
use PHPUnit\Framework\TestCase;

/**
 * The categorization engine (RuleMatcher) and the check of the conditions (RuleConditions).
 */
class RuleMatcherTest extends TestCase
{
    private function rule($conditions, $match = 'all', $id = 1, $category = 1, $enabled = 1)
    {
        return ['id' => $id, 'category' => $category, 'notify' => 0, 'match' => $match, 'enabled' => $enabled,
            'conditions' => array_map(fn($c) => ['field' => $c[0], 'operator' => $c[1], 'value' => $c[2]], $conditions)];
    }

    public static function labelCases()
    {
        return [
            'contains' => ['contains', 'SUPER', 'CB SUPERMARCHE', true],
            'contains, other case of the label' => ['contains', 'SUPER', 'cb supermarche', true],
            'contains, accents significant' => ['contains', 'ENERGIE', 'PRLV ÉNERGIE', false],
            'contains, not found' => ['contains', 'EDF', 'CB SUPERMARCHE', false],
            'starts with' => ['starts_with', 'CB ', 'CB SUPERMARCHE', true],
            'starts with, inside' => ['starts_with', 'SUPER', 'CB SUPERMARCHE', false],
            'ends with, trailing spaces ignored' => ['ends_with', 'EDF', 'PRLV SEPA EDF ', true],
            'ends with, inside' => ['ends_with', 'SEPA', 'PRLV SEPA EDF', false],
            'equals' => ['equals', 'VIR SALAIRE', ' VIR SALAIRE ', true],
            'equals, longer label' => ['equals', 'VIR SALAIRE', 'VIR SALAIRE ACME', false],
            'does not contain' => ['not_contains', 'AMAZON', 'CB SUPERMARCHE', true],
            'does not contain, found' => ['not_contains', 'AMAZON', 'CB AMAZON EU', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('labelCases')]
    public function testLabelOperators($operator, $value, $label, $expected)
    {
        $this->assertSame($expected, RuleMatcher::matches($this->rule([['label', $operator, $value]]), $label, -10));
    }

    public static function accountAndDayCases()
    {
        $account = '00040000001@bank';
        return [
            'account' => [['account', '=', $account], $account, '2026-10-05', true],
            'other account' => [['account', '=', $account], '00040000002@bank', '2026-10-05', false],
            'not this account' => [['account', '<>', $account], '00040000002@bank', '2026-10-05', true],
            'not this account, this one' => [['account', '<>', $account], $account, '2026-10-05', false],
            'unknown account' => [['account', '<>', $account], null, '2026-10-05', false],
            'day' => [['day', '=', '5'], null, '2026-10-05', true],
            'other day' => [['day', '=', '5'], null, '2026-10-15', false],
            'first days' => [['day', '<=', '5'], null, '2026-10-03', true],
            'last days' => [['day', '>', '25'], null, '2026-10-25', false],
            'unknown day' => [['day', '<>', '5'], null, null, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('accountAndDayCases')]
    public function testAccountAndDay($condition, $account, $date, $expected)
    {
        $this->assertSame($expected, RuleMatcher::matches($this->rule([$condition]), 'VIR', -10, $account, $date));
    }

    public function testAccountAndDayOfARow()
    {
        $matcher = new RuleMatcher([$this->rule([['account', '=', '1@bank'], ['day', '=', '5']])]);
        $row = ['label' => 'VIR', 'amount' => 1, 'bank_name' => 'bank', 'account_number' => '1', 'date' => '2026-10-07', 'rdate' => '2026-10-05'];
        $this->assertSame(1, $matcher->category($row), 'The real date, as shown');
        $this->assertNull($matcher->category(['rdate' => null] + $row));
        $this->assertNull($matcher->category(['account_number' => null] + $row));
    }

    public function testNormalizeAccountAndDay()
    {
        $day = fn($value) => RuleConditions::normalize([['field' => 'day', 'operator' => '=', 'value' => $value]])[0]['value'];
        $account = fn($value) => RuleConditions::normalize([['field' => 'account', 'operator' => '=', 'value' => $value]])[0]['value'];
        $this->assertSame(['5', '31', '1'], [$day(' 05 '), $day(31), $day('1')]);
        $this->assertSame('a@b@bank', $account(' a@b@bank '));
        foreach ([[$day, ['0', '32', '-1', '1.5', '', 'x', []], 'rule_day_invalid'],
            [$account, ['', 'bank', '@bank', '1@', str_repeat('1', 150) . '@b', []], 'rule_account_invalid']] as [$check, $values, $code]) {
            foreach ($values as $value) {
                try {
                    $check($value);
                    $this->fail(json_encode($value) . ' accepted');
                } catch (ApiError $e) {
                    $this->assertSame([400, $code], [$e->getCode(), $e->getErrorCode()]);
                }
            }
        }
    }

    public static function amountCases()
    {
        return [
            '= expense' => ['=', '10.00', -10, true],
            '= income' => ['=', '10.00', '10.00', true],
            '= to the cent' => ['=', '10.00', -10.01, false],
            '<>' => ['<>', '10.00', -10.01, true],
            '<> equal' => ['<>', '10.00', 10, false],
            '< absolute value' => ['<', '50.00', -49.99, true],
            '< equal' => ['<', '50.00', -50, false],
            '<=' => ['<=', '50.00', -50, true],
            '>' => ['>', '50.00', -80, true],
            '> smaller' => ['>', '50.00', 20, false],
            '>=' => ['>=', '50.00', 50, true],
            'unknown amount' => ['<>', '10.00', null, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('amountCases')]
    public function testAmountOperatorsCompareTheAbsoluteValue($operator, $value, $amount, $expected)
    {
        $this->assertSame($expected, RuleMatcher::matches($this->rule([['amount', $operator, $value]]), 'X', $amount));
    }

    public function testDirection()
    {
        $debit = $this->rule([['direction', '=', 'debit']]);
        $credit = $this->rule([['direction', '=', 'credit']]);
        $this->assertSame([true, false], [RuleMatcher::matches($debit, 'X', -1), RuleMatcher::matches($credit, 'X', -1)]);
        $this->assertSame([false, true], [RuleMatcher::matches($debit, 'X', '12.5'), RuleMatcher::matches($credit, 'X', '12.5')]);
        // A zero or unknown amount is neither
        $this->assertSame([false, false], [RuleMatcher::matches($debit, 'X', 0), RuleMatcher::matches($credit, 'X', 0)]);
        $this->assertFalse(RuleMatcher::matches($debit, 'X', null));
    }

    public function testAllAndAny()
    {
        $conditions = [['label', 'contains', 'AMAZON'], ['amount', '>', '50'], ['direction', '=', 'debit']];
        $all = $this->rule($conditions);
        $any = $this->rule($conditions, 'any');
        $this->assertTrue(RuleMatcher::matches($all, 'CB AMAZON', -80));
        $this->assertFalse(RuleMatcher::matches($all, 'CB AMAZON', -20));
        $this->assertFalse(RuleMatcher::matches($all, 'CB AMAZON', 80));
        $this->assertTrue(RuleMatcher::matches($any, 'CB AMAZON', 20));
        $this->assertTrue(RuleMatcher::matches($any, 'VIR', -1));
        $this->assertFalse(RuleMatcher::matches($any, 'VIR', 20));
        // Without condition, a rule never matches
        $this->assertFalse(RuleMatcher::matches($this->rule([]), 'X', -1));
        $this->assertFalse(RuleMatcher::matches($this->rule([], 'any'), 'X', -1));
    }

    public function testTheFirstMatchingRuleWins()
    {
        $matcher = new RuleMatcher([
            $this->rule([['label', 'contains', 'AMAZON'], ['amount', '>', '100']], 'all', 1, 5),
            $this->rule([['label', 'contains', 'AMAZON']], 'all', 2, 6, 0),
            $this->rule([['label', 'contains', 'AMAZON']], 'all', 3, 7),
            $this->rule([['direction', '=', 'credit']], 'all', 4, 8),
        ]);
        $this->assertSame(5, $matcher->category(['label' => 'CB AMAZON', 'amount' => -150]));
        // The disabled rule is skipped
        $this->assertSame(7, $matcher->category(['label' => 'CB AMAZON', 'amount' => -15]));
        $this->assertSame(7, $matcher->category(['label' => 'CB AMAZON', 'amount' => 15]));
        $this->assertSame(8, $matcher->category(['label' => 'VIR', 'amount' => 15]));
        $this->assertNull($matcher->category(['label' => 'VIR', 'amount' => -15]));
        $this->assertSame([1, 3, 4], array_column($matcher->rules(), 'id'));
        $this->assertSame(3, $matcher->first('cb amazon', '-15.00')['id']);
    }

    public function testCents()
    {
        $this->assertSame(-1050, RuleMatcher::cents('-10.50'));
        $this->assertSame(1001, RuleMatcher::cents(10.005 + 0.004));
        $this->assertNull(RuleMatcher::cents(null));
        $this->assertNull(RuleMatcher::cents('abc'));
    }

    public function testNormalize()
    {
        $this->assertSame([
            ['field' => 'label', 'operator' => 'starts_with', 'value' => 'CB AMAZON'],
            ['field' => 'amount', 'operator' => '>=', 'value' => '50.50'],
            ['field' => 'direction', 'operator' => '=', 'value' => 'credit'],
        ], RuleConditions::normalize([
            ['field' => 'label', 'operator' => 'starts_with', 'value' => '  cb amazon '],
            ['field' => 'amount', 'operator' => '>=', 'value' => '-50,5'],
            ['field' => 'direction', 'operator' => '=', 'value' => 'CREDIT'],
        ]));
        $this->assertSame('all', RuleConditions::mode(' ALL'));
        $this->assertSame('any', RuleConditions::mode('any'));
        $this->assertNull(RuleConditions::amount(''));
        $this->assertSame('12.00', RuleConditions::amount(12));
    }

    public static function invalidCases()
    {
        $label = fn($value) => [['field' => 'label', 'operator' => 'contains', 'value' => $value]];
        return [
            'no condition' => [[], 'rule_conditions_empty'],
            'not a list' => ['AMAZON', 'rule_conditions_empty'],
            'too many' => [array_fill(0, 11, $label('A')[0]), 'rule_conditions_limit'],
            'unknown field' => [[['field' => 'date', 'operator' => '=', 'value' => '1']], 'rule_condition_field_invalid'],
            'not an object' => [['label'], 'rule_condition_field_invalid'],
            'operator of another field' => [[['field' => 'label', 'operator' => '>', 'value' => 'A']], 'rule_condition_operator_invalid'],
            'regex refused' => [[['field' => 'label', 'operator' => 'regex', 'value' => 'A.*']], 'rule_condition_operator_invalid'],
            'direction operator' => [[['field' => 'direction', 'operator' => '<>', 'value' => 'debit']], 'rule_condition_operator_invalid'],
            'empty label' => [$label('  '), 'keyword_length'],
            'long label' => [$label(str_repeat('A', 61)), 'keyword_length'],
            'label not a text' => [$label(['A']), 'keyword_length'],
            'amount not a number' => [[['field' => 'amount', 'operator' => '=', 'value' => 'ten']], 'rule_amount_invalid'],
            'amount zero' => [[['field' => 'amount', 'operator' => '<', 'value' => '0']], 'rule_amount_invalid'],
            'amount missing' => [[['field' => 'amount', 'operator' => '<']], 'rule_amount_invalid'],
            'direction' => [[['field' => 'direction', 'operator' => '=', 'value' => 'out']], 'rule_direction_invalid'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidCases')]
    public function testInvalidConditions($conditions, $code)
    {
        try {
            RuleConditions::normalize($conditions);
            $this->fail('Accepted');
        } catch (ApiError $e) {
            $this->assertSame([400, $code], [$e->getCode(), $e->getErrorCode()]);
        }
    }

    public function testInvalidMode()
    {
        $this->expectException(ApiError::class);
        RuleConditions::mode('first');
    }

    public function testSimpleRules()
    {
        $this->assertSame(['EDF', null], RuleConditions::simple($this->rule([['label', 'contains', 'EDF']])));
        $this->assertSame(['EDF', null], RuleConditions::simple($this->rule([['label', 'contains', 'EDF']], 'any')));
        $this->assertSame(['EDF', '10.00'], RuleConditions::simple($this->rule([['amount', '=', '10.00'], ['label', 'contains', 'EDF']])));
        foreach ([
            $this->rule([['label', 'contains', 'EDF'], ['amount', '=', '10.00']], 'any'),
            $this->rule([['label', 'starts_with', 'EDF']]),
            $this->rule([['label', 'contains', 'EDF'], ['amount', '>', '10.00']]),
            $this->rule([['label', 'contains', 'EDF'], ['label', 'contains', 'GDF']]),
            $this->rule([['amount', '=', '10.00']]),
            $this->rule([['label', 'contains', 'EDF'], ['amount', '=', '10.00'], ['direction', '=', 'debit']]),
            $this->rule([['label', 'contains', 'EDF']], 'all', 1, 1, 0),
            $this->rule([]),
        ] as $index => $rule) {
            $this->assertNull(RuleConditions::simple($rule), "Case $index");
        }
    }
}
