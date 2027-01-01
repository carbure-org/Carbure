-- Conditions of a rule on the account and on the day of the month (#694): two more fields,
-- and a value long enough for an account (number@bank).
-- applied-if: SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'category_rule_condition' AND COLUMN_NAME = 'field' AND LOCATE('''day''', COLUMN_TYPE) > 0

ALTER TABLE `category_rule_condition`
  MODIFY `field` enum('label','amount','direction','account','day') NOT NULL COMMENT 'What is tested on the transaction',
  MODIFY `value` varchar(160) NOT NULL COMMENT 'Label text in upper case, absolute amount (10.50), direction (debit, credit), account (number@bank) or day (1 to 31)';
