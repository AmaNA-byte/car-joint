-- A car can be linked to one of its model's versions (to inherit the version's specs)
-- and can have its own extra specs (same JSON format as model_versions.specs).
ALTER TABLE `cars`
  ADD COLUMN `version_id`  INT(11) DEFAULT NULL AFTER `model_id`,
  ADD COLUMN `extra_specs` TEXT DEFAULT NULL AFTER `description`,
  ADD KEY `idx_cars_version` (`version_id`),
  ADD CONSTRAINT `fk_cars_version` FOREIGN KEY (`version_id`) REFERENCES `model_versions` (`version_id`) ON DELETE SET NULL;
