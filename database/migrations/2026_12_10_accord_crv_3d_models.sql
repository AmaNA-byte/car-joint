-- 3D models (Sketchfab, CC-BY-4.0, credit required), shrunk for the web:
--   Accord: assets/models/showroom/honda_accord.glb "2024 Honda Accord" by NazhDesign
--           (body colour was baked into vertex colours; moved into a new "AccordPaint" material so it can be repainted; turned to face forward)
--   CR-V:   assets/models/showroom/honda_cr-v.glb   "2025 Honda CR-V 1.5 VTEC Turbo CVT" by Palma123 JAAT - paint "paintBlue"
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Platinum White Pearl' name, '#ECEDEB' hex, 1 sort_order
      UNION ALL SELECT 'Lunar Silver Metallic', '#B5BABE', 2
      UNION ALL SELECT 'Urban Gray Pearl', '#6F767A', 3
      UNION ALL SELECT 'Crystal Black Pearl', '#0D0D10', 4
      UNION ALL SELECT 'Radiant Red Metallic', '#8B111A', 5
      UNION ALL SELECT 'Canyon River Blue Metallic', '#2E4E6E', 6
      UNION ALL SELECT 'Still Night Blue Pearl', '#1C2639', 7) c
WHERE b.slug = 'honda' AND m.slug IN ('accord', 'cr-v')
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, CONCAT('assets/models/showroom/honda_', m.slug, '.glb'),
       IF(m.slug = 'accord', '{"AccordPaint":"Paint"}', '{"paintBlue":"Paint"}')
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'honda' AND m.slug IN ('accord', 'cr-v')
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
