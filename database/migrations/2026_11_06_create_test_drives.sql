-- Test drive bookings (Book a test drive wizard)
CREATE TABLE IF NOT EXISTS `test_drives` (
  `booking_id`  INT(11) NOT NULL AUTO_INCREMENT,
  `car_id`      INT(11) NOT NULL,
  `user_id`     INT(11) DEFAULT NULL,
  `full_name`   VARCHAR(150) NOT NULL,
  `email`       VARCHAR(190) NOT NULL,
  `phone`       VARCHAR(20)  NOT NULL,
  `location`    ENUM('showroom','home') NOT NULL DEFAULT 'showroom',
  `address`     VARCHAR(255) DEFAULT NULL,
  `drive_date`  DATE NOT NULL,
  `drive_time`  TIME NOT NULL,
  `notes`       TEXT DEFAULT NULL,
  `status`      ENUM('pending','confirmed','completed','cancelled') NOT NULL DEFAULT 'pending',
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`booking_id`),
  KEY `idx_td_car_slot` (`car_id`, `drive_date`, `drive_time`),
  KEY `idx_td_user` (`user_id`),
  KEY `idx_td_status_date` (`status`, `drive_date`),
  CONSTRAINT `fk_td_car`  FOREIGN KEY (`car_id`)  REFERENCES `cars`  (`car_id`)  ON DELETE CASCADE,
  CONSTRAINT `fk_td_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
