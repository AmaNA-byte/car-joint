-- 3D model for the Honda Pilot: assets/models/showroom/honda_pilot.glb
-- "Honda Pilot 2025" by teenlin3 (Sketchfab, CC-BY-4.0, credit required).
-- The original used one texture atlas for the whole car; triangles with the navy paint colour were moved
-- into a new "PilotPaint" material (greyscale copy of the atlas) so the swatches can repaint the body. Shrunk for the web.
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'Obsidian Blue Pearl' name, '#1A2238' hex, 1 sort_order
      UNION ALL SELECT 'Platinum White Pearl', '#ECEDEB', 2
      UNION ALL SELECT 'Lunar Silver Metallic', '#B5BABE', 3
      UNION ALL SELECT 'Sonic Gray Pearl', '#6B7076', 4
      UNION ALL SELECT 'Crystal Black Pearl', '#0D0D10', 5
      UNION ALL SELECT 'Radiant Red Metallic', '#8B111A', 6
      UNION ALL SELECT 'Diffused Sky Blue Pearl', '#6F8FA6', 7) c
WHERE b.slug = 'honda' AND m.slug = 'pilot'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, 'assets/models/showroom/honda_pilot.glb', '{"PilotPaint":"Paint"}'
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'honda' AND m.slug = 'pilot'
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
