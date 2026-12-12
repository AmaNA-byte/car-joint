-- Model showcase: description + available colours (with optional photo per colour)
ALTER TABLE `car_models`
  ADD COLUMN `tagline`     VARCHAR(160) DEFAULT NULL AFTER `body_type`,
  ADD COLUMN `description` TEXT DEFAULT NULL AFTER `tagline`;

CREATE TABLE IF NOT EXISTS `model_colors` (
  `color_id`   INT(11) NOT NULL AUTO_INCREMENT,
  `model_id`   INT(11) NOT NULL,
  `name`       VARCHAR(80) NOT NULL,
  `hex`        CHAR(7) NOT NULL,               -- main body colour, e.g. #F2F2F0
  `hex2`       CHAR(7) DEFAULT NULL,           -- roof colour for two-tone paint
  `image_url`  VARCHAR(500) DEFAULT NULL,      -- photo of the model in this colour
  `sort_order` INT(11) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`color_id`),
  KEY `idx_mc_model` (`model_id`, `sort_order`),
  CONSTRAINT `fk_mc_model` FOREIGN KEY (`model_id`) REFERENCES `car_models` (`model_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Example: RAV4 (edit in Admin → Brands & models → RAV4 → Details & colours)
UPDATE `car_models` m JOIN `car_brands` b ON b.brand_id = m.brand_id
SET m.tagline = 'The hybrid SUV built for everyday adventures',
    m.description = 'A comfortable, practical SUV with a fuel-saving hybrid engine, plenty of room for the family and modern safety and connectivity features. Comfortable in town traffic and on long trips alike.'
WHERE b.slug = 'toyota' AND m.slug = 'rav4' AND m.description IS NULL;

INSERT INTO `model_colors` (`model_id`, `name`, `hex`, `hex2`, `sort_order`)
SELECT m.model_id, c.name, c.hex, c.hex2, c.ord
FROM `car_models` m JOIN `car_brands` b ON b.brand_id = m.brand_id
JOIN (
  SELECT 'Pearl White' AS name, '#E9ECEA' AS hex, NULL AS hex2, 1 AS ord UNION ALL
  SELECT 'Silver Metallic', '#BFC5C8', NULL, 2 UNION ALL
  SELECT 'Dark Blue', '#22304A', NULL, 3 UNION ALL
  SELECT 'Grey Metallic', '#9EA4B4', NULL, 4 UNION ALL
  SELECT 'Black', '#0A0A0A', NULL, 5 UNION ALL
  SELECT 'Dark Red', '#4A0B07', NULL, 6 UNION ALL
  SELECT 'Blue / Black roof', '#1F2D44', '#1E1E1E', 7 UNION ALL
  SELECT 'Grey / Black roof', '#686470', '#1E1E1E', 8
) c
WHERE b.slug = 'toyota' AND m.slug = 'rav4'
  AND NOT EXISTS (SELECT 1 FROM `model_colors` x WHERE x.model_id = m.model_id);
