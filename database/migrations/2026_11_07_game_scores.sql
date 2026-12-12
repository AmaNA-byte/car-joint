-- Virtual test drive game: lap times for the leaderboard (logged-in players only)
CREATE TABLE IF NOT EXISTS `game_scores` (
  `score_id`    INT(11) NOT NULL AUTO_INCREMENT,
  `user_id`     INT(11) NOT NULL,
  `car_label`   VARCHAR(160) NOT NULL,
  `car_id`      INT(11) DEFAULT NULL,
  `model_id`    INT(11) DEFAULT NULL,
  `best_lap_ms` INT(11) NOT NULL,
  `total_ms`    INT(11) NOT NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`score_id`),
  KEY `idx_gs_best` (`best_lap_ms`),
  KEY `idx_gs_user` (`user_id`),
  CONSTRAINT `fk_gs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
