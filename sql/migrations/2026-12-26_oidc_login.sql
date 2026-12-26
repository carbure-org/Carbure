-- Single sign-on (OpenID Connect): the identity of a provider (issuer + subject, the
-- stable id given by the provider) linked by a user from his profile, after giving his
-- password; the single sign-on logs in only the user it is linked to. Also the signed
-- login tokens already used (a single sign-on ticket works once), kept until they expire.
-- Deleting the user drops his link.
-- applied-if: SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_oidc'

CREATE TABLE `user_oidc` (
  `issuer` varchar(255) NOT NULL COMMENT 'Issuer of the provider (iss of the id_token)',
  `subject` varchar(255) NOT NULL COMMENT 'Id of the user at the provider (sub of the id_token)',
  `user_id` int(10) unsigned NOT NULL,
  `linked_at` datetime NOT NULL,
  PRIMARY KEY (`issuer`, `subject`),
  UNIQUE KEY `user_issuer` (`user_id`, `issuer`),
  CONSTRAINT `fk_user_oidc_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE `signed_token_used` (
  `purpose` varchar(32) NOT NULL COMMENT 'Purpose of the token (SignedToken)',
  `jti` char(16) NOT NULL COMMENT 'Id of the token',
  `expires_at` datetime NOT NULL COMMENT 'Expiry of the token: the row can be deleted after',
  PRIMARY KEY (`purpose`, `jti`),
  KEY `expires_at` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
