-- Saved cars ("favourites") for logged-in customers.
-- Guests' saved cars live in their browser and are moved here when they log in.
CREATE TABLE IF NOT EXISTS `favourites` (
  `user_id`    INT(11) NOT NULL,
  `car_id`     INT(11) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `car_id`),
  KEY `idx_fav_car` (`car_id`),
  CONSTRAINT `fk_fav_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_fav_car`  FOREIGN KEY (`car_id`)  REFERENCES `cars` (`car_id`)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
