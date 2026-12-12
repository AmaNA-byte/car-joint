-- 3D models (shrunk for the web):
--   Lexus GX:    assets/models/showroom/lexus_gx.glb    "2024 Lexus GX" by DisneyCars (Sketchfab, CC-BY-4.0, credit required) - paint "...20240331Mtl"; turned to face forward
--   Lexus LX:    assets/models/showroom/lexus_lx.glb    "2025 Lexus LX700h" by Ddiaz Design (CC-BY-NC-SA-4.0: non-commercial only) - paint "LX700hCarPaint1"
--   Honda Civic: assets/models/showroom/honda_civic.glb "2023 Honda Civic Type R" by Ddiaz Design (CC-BY-NC-SA-4.0: non-commercial only) - paint "...2023Paint_Material"
-- The GX and LX already have colours; the Civic gets a set of real Civic paint names.
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Platinum White Pearl' name, '#ECEDEB' hex, 1 sort_order
      UNION ALL SELECT 'Lunar Silver Metallic', '#B5BABE', 2
      UNION ALL SELECT 'Meteoroid Gray Metallic', '#5C6066', 3
      UNION ALL SELECT 'Crystal Black Pearl', '#0D0D10', 4
      UNION ALL SELECT 'Rallye Red', '#B0121B', 5
      UNION ALL SELECT 'Boost Blue Pearl', '#1F4FA8', 6) c
WHERE b.slug = 'honda' AND m.slug = 'civic'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, CONCAT('assets/models/showroom/', b.slug, '_', m.slug, '.glb'),
       CASE m.slug WHEN 'gx' THEN '{"Lexusgxmk3j180overtrail20240331Mtl":"Paint"}'
                   WHEN 'lx' THEN '{"LX700hCarPaint1":"Paint"}'
                   ELSE '{"Honda_CivicTypeRRewardRecycled_2023Paint_Material":"Paint"}' END
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE (b.slug = 'lexus' AND m.slug IN ('gx', 'lx')) OR (b.slug = 'honda' AND m.slug = 'civic')
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
