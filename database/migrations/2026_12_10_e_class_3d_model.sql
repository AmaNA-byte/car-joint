-- 3D model for the Mercedes-Benz E-Class: assets/models/showroom/mercedes_e-class.glb
-- "Mercedes E Class W212" by Peter_D (Sketchfab, CC-BY-4.0, credit required) - paint "mat_body".
-- Shrunk for the web (83 MB -> 28 MB) and turned to face forward.
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Polar White' name, '#ECEDEB' hex, 1 sort_order
      UNION ALL SELECT 'Iridium Silver Metallic', '#B9BDC0', 2
      UNION ALL SELECT 'Graphite Grey Metallic', '#4E5257', 3
      UNION ALL SELECT 'Obsidian Black Metallic', '#0B0B0C', 4
      UNION ALL SELECT 'Cavansite Blue Metallic', '#1E3050', 5
      UNION ALL SELECT 'Hyacinth Red Metallic', '#5A0F18', 6) c
WHERE b.slug = 'mercedes-benz' AND m.slug = 'e-class'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, 'assets/models/showroom/mercedes_e-class.glb', '{"mat_body":"Paint"}'
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'mercedes-benz' AND m.slug = 'e-class'
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
