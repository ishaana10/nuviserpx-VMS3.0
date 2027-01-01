-- Two-factor sign-in (authenticator app). Kept apart from `users` so that saving a user can never write these fields.
CREATE TABLE IF NOT EXISTS `user_two_factor` (
  `user_id` int(11) NOT NULL,
  `secret` varchar(255) DEFAULT NULL,
  `enabled_at` datetime DEFAULT NULL,
  `last_step` bigint(20) NOT NULL DEFAULT 0,
  `exempt` tinyint(1) NOT NULL DEFAULT 0,
  `exempt_by` int(11) DEFAULT NULL,
  `exempt_at` datetime DEFAULT NULL,
  `fail_day` date DEFAULT NULL,
  `fail_count` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `user_two_factor_codes` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `code_hash` char(64) NOT NULL,
  `used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `user_code` (`user_id`, `code_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The old security screen saved this choice while it did nothing, so the upgrade itself must not start enforcing it.
-- The marker makes the reset happen once: a choice saved afterwards is kept, even if this file is run again.
-- Until the marker exists the application treats the setting as disabled.
UPDATE `system_info` SET `meta_value` = 'disabled' WHERE `meta_field` = 'sec_2fa_enforcement'
  AND NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `system_info` WHERE `meta_field` = 'sec_2fa_baseline' LIMIT 1) AS `done`);

INSERT INTO `system_info` (`meta_field`, `meta_value`) SELECT 'sec_2fa_baseline', '1' FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM (SELECT `id` FROM `system_info` WHERE `meta_field` = 'sec_2fa_baseline' LIMIT 1) AS `done`);
