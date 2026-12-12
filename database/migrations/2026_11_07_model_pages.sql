-- Model landing pages: banner, photo gallery and versions with specs
ALTER TABLE `car_models` ADD COLUMN `hero_image` VARCHAR(500) DEFAULT NULL AFTER `description`;

CREATE TABLE IF NOT EXISTS `model_gallery` (
  `photo_id`   INT(11) NOT NULL AUTO_INCREMENT,
  `model_id`   INT(11) NOT NULL,
  `image_url`  VARCHAR(500) NOT NULL,
  `caption`    VARCHAR(160) DEFAULT NULL,
  `sort_order` INT(11) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`photo_id`),
  KEY `idx_mg_model` (`model_id`, `sort_order`),
  CONSTRAINT `fk_mg_model` FOREIGN KEY (`model_id`) REFERENCES `car_models` (`model_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A version is a factory configuration of a model, e.g. "1.0 Petrol Style AMT (Automatic)".
-- specs = JSON: {"engine": [["Fuel type","Petrol"], ...], "dimensions": [...], ...}
CREATE TABLE IF NOT EXISTS `model_versions` (
  `version_id`    INT(11) NOT NULL AUTO_INCREMENT,
  `model_id`      INT(11) NOT NULL,
  `name`          VARCHAR(150) NOT NULL,
  `price_from`    DECIMAL(12,2) DEFAULT NULL,
  `image_url`     VARCHAR(500) DEFAULT NULL,
  `datasheet_url` VARCHAR(500) DEFAULT NULL,
  `specs`         TEXT DEFAULT NULL,
  `sort_order`    INT(11) NOT NULL DEFAULT 0,
  `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`version_id`),
  KEY `idx_mv_model` (`model_id`, `sort_order`),
  CONSTRAINT `fk_mv_model` FOREIGN KEY (`model_id`) REFERENCES `car_models` (`model_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Example model: Toyota Vitz (edit in Admin → Brands & models → Vitz → Details & colours)
INSERT IGNORE INTO `car_models` (`brand_id`, `name`, `slug`, `body_type`, `sort_order`, `tagline`, `description`)
SELECT b.brand_id, 'Vitz', 'vitz', 'hatchback', 3,
       'Small car, big savings',
       'A compact, easy-to-drive city car that sips fuel and slips into tight parking spaces. Light, nimble and dependable — a smart choice for daily trips around town.'
FROM `car_brands` b WHERE b.slug = 'toyota';

INSERT INTO `model_colors` (`model_id`, `name`, `hex`, `hex2`, `sort_order`)
SELECT m.model_id, c.name, c.hex, NULL, c.ord
FROM `car_models` m JOIN `car_brands` b ON b.brand_id = m.brand_id
JOIN (
  SELECT 'Blue' AS name, '#1F2F72' AS hex, 1 AS ord UNION ALL
  SELECT 'Silver', '#9A9DA0', 2 UNION ALL
  SELECT 'Red', '#B3261E', 3 UNION ALL
  SELECT 'Black', '#1A1513', 4 UNION ALL
  SELECT 'White', '#EEEEEE', 5 UNION ALL
  SELECT 'Dark Grey', '#47494D', 6
) c
WHERE b.slug = 'toyota' AND m.slug = 'vitz'
  AND NOT EXISTS (SELECT 1 FROM `model_colors` x WHERE x.model_id = m.model_id);

INSERT INTO `model_versions` (`model_id`, `name`, `specs`, `sort_order`)
SELECT m.model_id, '1.0 Petrol Style AMT (Automatic)',
       '{"engine":[["Fuel type","Petrol"],["Displacement (cc)","998"],["Fuel system","Multipoint injection"]],"dimensions":[],"weight":[],"interior":[],"passive_safety":[],"active_safety":[]}',
       1
FROM `car_models` m JOIN `car_brands` b ON b.brand_id = m.brand_id
WHERE b.slug = 'toyota' AND m.slug = 'vitz'
  AND NOT EXISTS (SELECT 1 FROM `model_versions` v WHERE v.model_id = m.model_id);
