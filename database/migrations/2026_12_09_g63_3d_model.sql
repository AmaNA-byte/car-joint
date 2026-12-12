-- Mercedes-Benz G63 AMG with its own 3D model (assets/models/showroom/g63.glb).
-- The colour swatches repaint the file's "bodypaint" material.
INSERT IGNORE INTO car_brands (name, slug, sort_order) VALUES ('Mercedes-Benz', 'mercedes-benz', 5);

INSERT IGNORE INTO car_models (brand_id, name, slug, body_type, tagline, description, sort_order)
SELECT b.brand_id, 'G63 AMG', 'g63-amg', 'suv', 'The iconic luxury off-roader',
       'The legendary boxy G-Class in its most powerful AMG form: a hand-built twin-turbo V8, three locking differentials and a luxurious leather cabin. Turn it around in 3D and try it in different colours.', 1
FROM car_brands b WHERE b.slug = 'mercedes-benz';

INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Obsidian Black' name, '#0B0B0C' hex, 1 sort_order
      UNION ALL SELECT 'Polar White', '#ECEDEB', 2
      UNION ALL SELECT 'Iridium Silver', '#B9BDC0', 3
      UNION ALL SELECT 'Selenite Grey', '#5E6266', 4
      UNION ALL SELECT 'Brilliant Blue', '#1F3A6B', 5
      UNION ALL SELECT 'Emerald Green', '#1E3B2E', 6
      UNION ALL SELECT 'Hyacinth Red', '#6A1018', 7) c
WHERE b.slug = 'mercedes-benz' AND m.slug = 'g63-amg'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, 'assets/models/showroom/g63.glb', '{"bodypaint":"Paint"}'
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'mercedes-benz' AND m.slug = 'g63-amg'
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
