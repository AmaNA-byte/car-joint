-- Brand → Model → Car hierarchy
-- Brand (Toyota) → Model / product line (Corolla) → Car (2022 Toyota Corolla LE, white)

CREATE TABLE IF NOT EXISTS `car_brands` (
  `brand_id`   INT(11) NOT NULL AUTO_INCREMENT,
  `name`       VARCHAR(80)  NOT NULL,
  `slug`       VARCHAR(90)  NOT NULL,
  `sort_order` INT(11) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`brand_id`),
  UNIQUE KEY `uq_brand_name` (`name`),
  UNIQUE KEY `uq_brand_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `car_models` (
  `model_id`   INT(11) NOT NULL AUTO_INCREMENT,
  `brand_id`   INT(11) NOT NULL,
  `name`       VARCHAR(100) NOT NULL,
  `slug`       VARCHAR(110) NOT NULL,
  `body_type`  ENUM('sedan','suv','coupe','hatchback','truck','van','convertible','wagon') DEFAULT NULL,
  `sort_order` INT(11) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`model_id`),
  UNIQUE KEY `uq_model_brand_slug` (`brand_id`, `slug`),
  UNIQUE KEY `uq_model_brand_name` (`brand_id`, `name`),
  CONSTRAINT `fk_model_brand` FOREIGN KEY (`brand_id`) REFERENCES `car_brands` (`brand_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Each car belongs to a model and has a trim level (e.g. LE, XLE, GR Sport).
-- cars.brand / cars.model keep the names as text so older pages and reports still work.
ALTER TABLE `cars`
  ADD COLUMN `model_id`   INT(11) DEFAULT NULL AFTER `seller_id`,
  ADD COLUMN `trim_level` VARCHAR(80) DEFAULT NULL AFTER `model`,
  ADD KEY `idx_cars_model` (`model_id`),
  ADD CONSTRAINT `fk_cars_model` FOREIGN KEY (`model_id`) REFERENCES `car_models` (`model_id`) ON DELETE SET NULL;

-- Starter brand and models (edit or remove in Admin → Brands & models)
INSERT IGNORE INTO `car_brands` (`name`, `slug`, `sort_order`) VALUES ('Toyota', 'toyota', 1);
INSERT IGNORE INTO `car_models` (`brand_id`, `name`, `slug`, `body_type`, `sort_order`)
SELECT b.brand_id, m.name, m.slug, m.body_type, m.sort_order
FROM `car_brands` b
JOIN (
  SELECT 'Corolla' AS name, 'corolla' AS slug, 'sedan' AS body_type, 1 AS sort_order UNION ALL
  SELECT 'Camry', 'camry', 'sedan', 2 UNION ALL
  SELECT 'Yaris', 'yaris', 'hatchback', 3 UNION ALL
  SELECT 'RAV4', 'rav4', 'suv', 4 UNION ALL
  SELECT 'Highlander', 'highlander', 'suv', 5 UNION ALL
  SELECT 'Fortuner', 'fortuner', 'suv', 6 UNION ALL
  SELECT 'Land Cruiser Prado', 'land-cruiser-prado', 'suv', 7 UNION ALL
  SELECT 'Land Cruiser', 'land-cruiser', 'suv', 8 UNION ALL
  SELECT 'Hilux', 'hilux', 'truck', 9 UNION ALL
  SELECT 'Hiace', 'hiace', 'van', 10
) m
WHERE b.slug = 'toyota';

-- Link existing cars: create brands/models from the names they already have
INSERT IGNORE INTO `car_brands` (`name`, `slug`)
SELECT DISTINCT TRIM(brand), LOWER(REPLACE(TRIM(brand), ' ', '-')) FROM `cars` WHERE TRIM(brand) <> '';

INSERT IGNORE INTO `car_models` (`brand_id`, `name`, `slug`, `body_type`)
SELECT b.brand_id, TRIM(c.model), LOWER(REPLACE(TRIM(c.model), ' ', '-')), MIN(c.body_type)
FROM `cars` c JOIN `car_brands` b ON b.name = TRIM(c.brand)
WHERE TRIM(c.model) <> ''
GROUP BY b.brand_id, TRIM(c.model);

UPDATE `cars` c
JOIN `car_brands` b ON b.name = TRIM(c.brand)
JOIN `car_models` m ON m.brand_id = b.brand_id AND m.name = TRIM(c.model)
SET c.model_id = m.model_id
WHERE c.model_id IS NULL;
