-- Balance alerts: a user is alerted when the balance of a followed account goes below or
-- above his threshold, once per crossing (armed again when the balance comes back on the
-- other side, or when the alert is changed). Deleting the user drops his alerts.
-- applied-if: SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'balance_alert'

CREATE TABLE `balance_alert` (
  `user_id` int(10) unsigned NOT NULL,
  `account_number` varchar(100) NOT NULL,
  `bank_name` varchar(50) NOT NULL,
  `direction` enum('above','below') NOT NULL COMMENT 'Alert when the balance goes above or below the threshold',
  `threshold` decimal(15,2) NOT NULL COMMENT 'Amount compared with the balance (negative: an overdraft)',
  `triggered` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Alerted, the balance still beyond the threshold (0: armed)',
  PRIMARY KEY (`user_id`, `account_number`, `bank_name`, `direction`),
  CONSTRAINT `fk_balance_alert_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
