-- Balance of the synchronized accounts (#652): read from the bank at each synchronization,
-- shown on the home page of the portal. NULL = never read (manual account, bank that gives none).
-- applied-if: SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_account' AND COLUMN_NAME = 'balance'

ALTER TABLE `bank_account`
  ADD COLUMN `balance` decimal(15,2) DEFAULT NULL COMMENT 'Balance given by the bank at the last synchronization that read it',
  ADD COLUMN `balance_currency` char(3) DEFAULT NULL COMMENT 'ISO 4217 currency of the balance',
  ADD COLUMN `balance_at` datetime DEFAULT NULL COMMENT 'When the balance was read';
