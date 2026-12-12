-- Interior options for a model (shown on the model page; also created automatically by includes/store.php)
CREATE TABLE IF NOT EXISTS `model_interiors` (
  `interior_id` INT(11) NOT NULL AUTO_INCREMENT,
  `model_id`    INT(11) NOT NULL,
  `name`        VARCHAR(80) NOT NULL,
  `image_url`   VARCHAR(500) NOT NULL,
  `sort_order`  INT(11) NOT NULL DEFAULT 0,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`interior_id`),
  KEY `idx_mi_model` (`model_id`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
