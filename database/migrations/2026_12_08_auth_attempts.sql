-- Login / email-request rate limiting (also created automatically by includes/rate_limit.php)
CREATE TABLE IF NOT EXISTS `auth_attempts` (
  `attempt_id`   INT(11) NOT NULL AUTO_INCREMENT,
  `action`       VARCHAR(30)  NOT NULL,
  `identifier`   VARCHAR(255) NOT NULL,
  `ip`           VARCHAR(45)  NOT NULL,
  `attempted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`attempt_id`),
  KEY `idx_aa_identifier` (`action`, `identifier`, `attempted_at`),
  KEY `idx_aa_ip` (`action`, `ip`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
