-- Carvana-style features: shop settings (finance), free 48-hour reservations,
-- trade-in requests and delivery choice at checkout.

CREATE TABLE IF NOT EXISTS `site_settings` (
  `setting_key`   VARCHAR(60)  NOT NULL,
  `setting_value` VARCHAR(255) NOT NULL,
  `updated_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `site_settings` (`setting_key`, `setting_value`) VALUES
  ('finance_enabled', '1'),
  ('finance_apr', '28'),            -- yearly interest rate, %
  ('finance_deposit_pct', '20'),    -- minimum deposit, % of price
  ('finance_term_months', '48'),    -- term used for the "from ₵X/month" estimate
  ('finance_terms', '12,24,36,48,60'),
  ('reserve_hours', '48'),
  ('return_days', '7');

CREATE TABLE IF NOT EXISTS `reservations` (
  `reservation_id` INT(11) NOT NULL AUTO_INCREMENT,
  `car_id`     INT(11) NOT NULL,
  `user_id`    INT(11) NOT NULL,
  `status`     ENUM('active','cancelled','purchased') NOT NULL DEFAULT 'active',
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`reservation_id`),
  KEY `idx_res_car` (`car_id`, `status`, `expires_at`),
  KEY `idx_res_user` (`user_id`, `status`),
  CONSTRAINT `fk_res_car`  FOREIGN KEY (`car_id`)  REFERENCES `cars` (`car_id`)   ON DELETE CASCADE,
  CONSTRAINT `fk_res_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `trade_ins` (
  `trade_in_id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id`    INT(11) NULL,
  `car_id`     INT(11) NULL,              -- the car they want to buy, if any
  `name`       VARCHAR(120) NOT NULL,
  `email`      VARCHAR(255) NOT NULL,
  `phone`      VARCHAR(40)  NOT NULL,
  `make`       VARCHAR(60)  NOT NULL,
  `model`      VARCHAR(60)  NOT NULL,
  `year`       SMALLINT     NOT NULL,
  `mileage`    INT          NOT NULL,
  `fuel`       VARCHAR(20)  NOT NULL DEFAULT '',
  `transmission` VARCHAR(20) NOT NULL DEFAULT '',
  `car_condition` ENUM('excellent','good','fair','poor') NOT NULL DEFAULT 'good',
  `accidents`  ENUM('none','minor','major') NOT NULL DEFAULT 'none',
  `notes`      TEXT NULL,
  `status`     ENUM('new','offer_sent','accepted','declined','closed') NOT NULL DEFAULT 'new',
  `offer_amount` DECIMAL(12,2) NULL,
  `ip`         VARCHAR(45) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`trade_in_id`),
  KEY `idx_ti_status` (`status`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `orders`
  ADD COLUMN IF NOT EXISTS `delivery_method` ENUM('pickup','delivery') NOT NULL DEFAULT 'pickup' AFTER `shipping_country`,
  ADD COLUMN IF NOT EXISTS `delivery_date` DATE NULL AFTER `delivery_method`;
