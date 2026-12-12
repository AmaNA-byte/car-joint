-- Toyota Corolla with its own 3D model (assets/models/showroom/corolla.glb, "Toyota Corolla 2020" by ItsDiyor on Sketchfab, CC-BY-4.0).
-- The colour swatches repaint the file's "Paint_Color" material.
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Super White' name, '#ECEEED' hex, 1 sort_order
      UNION ALL SELECT 'Silver Metallic', '#BCC1C4', 2
      UNION ALL SELECT 'Celestite Grey', '#7D8389', 3
      UNION ALL SELECT 'Attitude Black', '#0C0C0E', 4
      UNION ALL SELECT 'Barcelona Red', '#7A0F14', 5
      UNION ALL SELECT 'Blueprint', '#1E3557', 6) c
WHERE b.slug = 'toyota' AND m.slug = 'corolla'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, 'assets/models/showroom/corolla.glb', '{"Paint_Color":"Paint"}'
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'toyota' AND m.slug = 'corolla'
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
