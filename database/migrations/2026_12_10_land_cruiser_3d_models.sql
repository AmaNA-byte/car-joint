-- 3D models for the Land Cruiser Prado and Land Cruiser (both Sketchfab files by Ddiaz Design, CC-BY-NC-SA-4.0: non-commercial only).
--   Prado:        assets/models/showroom/prado.glb        "2025 Toyota Land Cruiser 250"
--   Land Cruiser: assets/models/showroom/land_cruiser.glb "2024 Toyota Land Cruiser 250 First Edition"
-- Files were shrunk for the web (textures 1024 px, compact geometry). "CarPaint" is the body, "CarPaint_N2" the roof.
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, c.hex2, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Precious White Pearl' name, '#EDEDEA' hex, NULL hex2, 1 sort_order
      UNION ALL SELECT 'Silver Metallic', '#B9BDBF', NULL, 2
      UNION ALL SELECT 'Sand Beige', '#A59C8C', NULL, 3
      UNION ALL SELECT 'Sand Beige / White roof', '#A59C8C', '#EDEDEA', 4
      UNION ALL SELECT 'Dark Grey Mica', '#4A4D50', NULL, 5
      UNION ALL SELECT 'Dark Blue', '#24364F', NULL, 6
      UNION ALL SELECT 'Attitude Black', '#0E0E10', NULL, 7) c
WHERE b.slug = 'toyota' AND m.slug = 'land-cruiser-prado'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, c.hex2, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'White Pearl' name, '#ECEDEA' hex, NULL hex2, 1 sort_order
      UNION ALL SELECT 'Silver Metallic', '#BABEC1', NULL, 2
      UNION ALL SELECT 'Grey Metallic', '#6B6F72', NULL, 3
      UNION ALL SELECT 'Attitude Black', '#0D0D0F', NULL, 4
      UNION ALL SELECT 'Dark Red Mica', '#5A0D12', NULL, 5
      UNION ALL SELECT 'Dark Blue Mica', '#1F2E45', NULL, 6
      UNION ALL SELECT 'Avant-Garde Bronze', '#6E5A43', NULL, 7) c
WHERE b.slug = 'toyota' AND m.slug = 'land-cruiser'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, IF(m.slug = 'land-cruiser-prado', 'assets/models/showroom/prado.glb', 'assets/models/showroom/land_cruiser.glb'),
       '{"CarPaint":"Paint","CarPaint_N2":"Roof"}'
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'toyota' AND m.slug IN ('land-cruiser-prado', 'land-cruiser')
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
