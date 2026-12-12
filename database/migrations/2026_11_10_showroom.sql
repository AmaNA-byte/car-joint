-- 3D virtual showroom (these tables also create themselves the first time the showroom page loads)
CREATE TABLE IF NOT EXISTS `showroom_options` (
  `option_id`  INT(11) NOT NULL AUTO_INCREMENT,
  `grp`        ENUM('rims','seats','trim') NOT NULL,
  `name`       VARCHAR(80) NOT NULL,
  `hex`        CHAR(7) NOT NULL DEFAULT '#888888',
  `finish`     ENUM('gloss','metal','matte') NOT NULL DEFAULT 'metal',
  `price`      DECIMAL(12,2) NOT NULL DEFAULT 0,
  `sort_order` INT(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`option_id`), KEY `idx_so_grp` (`grp`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `showroom_models` (
  `model_id`   INT(11) NOT NULL,
  `shape`      VARCHAR(20) DEFAULT NULL,
  `glb_url`    VARCHAR(500) DEFAULT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`model_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `showroom_options` (grp, name, hex, finish, price, sort_order)
SELECT * FROM (SELECT 'rims' g, 'Silver alloy' n, '#C9CCD1' h, 'metal' f, 0 p, 0 o UNION ALL SELECT 'rims','Gloss black','#151617','gloss',2500,1
  UNION ALL SELECT 'rims','Gunmetal','#4A4E55','metal',3000,2 UNION ALL SELECT 'rims','Bronze','#8C6A3E','metal',4500,3
  UNION ALL SELECT 'seats','Black fabric','#1A1A1B','matte',0,4 UNION ALL SELECT 'seats','Grey fabric','#6E7177','matte',0,5
  UNION ALL SELECT 'seats','Black leather','#101011','gloss',6000,6 UNION ALL SELECT 'seats','Tan leather','#9A6235','gloss',7500,7
  UNION ALL SELECT 'seats','Red leather','#7A1218','gloss',8000,8 UNION ALL SELECT 'trim','Chrome','#D9DADC','metal',0,9
  UNION ALL SELECT 'trim','Gloss black','#111112','gloss',1500,10 UNION ALL SELECT 'trim','Satin silver','#9EA3A8','matte',1200,11) seed
WHERE NOT EXISTS (SELECT 1 FROM `showroom_options`);

-- Added 2026-11-10: parts mapping for uploaded 3D models
ALTER TABLE `showroom_models` ADD COLUMN IF NOT EXISTS `material_map` TEXT NULL AFTER `glb_url`;
