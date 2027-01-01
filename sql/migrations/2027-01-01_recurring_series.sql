-- Recurring series saved by the household (#408): confirmed or added by hand with their
-- frequency, due date and amount, or ignored (found by the detection, but not recurring).
-- applied-if: SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recurring_series'

CREATE TABLE `recurring_series` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `label` varchar(100) NOT NULL COMMENT 'Name shown',
  `pattern` varchar(300) NOT NULL COMMENT 'Label of a transaction of the series, or text that its labels contain',
  `match_mode` enum('label','contains') NOT NULL DEFAULT 'label' COMMENT 'label: same label without its numbers, contains: the label contains the pattern',
  `direction` enum('debit','credit') NOT NULL,
  `category` tinyint(3) unsigned DEFAULT NULL COMMENT 'Category shown while nothing is received (NULL: the one of the last transaction)',
  `frequency` enum('monthly','quarterly','half_yearly','yearly','once') NOT NULL DEFAULT 'monthly',
  `start_date` date NOT NULL COMMENT 'First due date: gives the day and, for the other frequencies, the months',
  `end_date` date DEFAULT NULL COMMENT 'Nothing is expected after it (NULL: still running)',
  `amount` decimal(10,2) unsigned DEFAULT NULL COMMENT 'Amount expected, without its sign (NULL: variable)',
  `status` enum('confirmed','ignored') NOT NULL DEFAULT 'confirmed' COMMENT 'ignored: not a recurring transaction, no more suggested',
  `created` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
