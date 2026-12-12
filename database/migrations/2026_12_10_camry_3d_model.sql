-- Toyota Camry with its own 3D model (assets/models/showroom/camry.glb,
-- "2025 Toyota Camry (XV80) Hybrid" by Ddiaz Design on Sketchfab, CC-BY-NC-SA-4.0: non-commercial only).
-- The colour swatches repaint the "CarPaint" material and the body-colour door handles ("Hndle_Decal").
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Wind Chill Pearl' name, '#EDEEEC' hex, 1 sort_order
      UNION ALL SELECT 'Celestial Silver Metallic', '#B8BDC1', 2
      UNION ALL SELECT 'Underground', '#4F5257', 3
      UNION ALL SELECT 'Midnight Black Metallic', '#0D0D0F', 4
      UNION ALL SELECT 'Supersonic Red', '#8A0E14', 5
      UNION ALL SELECT 'Reservoir Blue', '#2B3E57', 6
      UNION ALL SELECT 'Ocean Gem', '#2E5560', 7) c
WHERE b.slug = 'toyota' AND m.slug = 'camry'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, 'assets/models/showroom/camry.glb', '{"CarPaint":"Paint","Hndle_Decal":"Paint"}'
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'toyota' AND m.slug = 'camry'
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
