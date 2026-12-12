-- 3D models (all Sketchfab, CC-BY-4.0, credit required), shrunk for the web:
--   Highlander: assets/models/showroom/highlander.glb "Toyota Highlander 2020" by ItsDiyor        - paint material "Paint_Color"
--   Fortuner:   assets/models/showroom/fortuner.glb   "Toyota Fortuner 2021" by Asadawut.Kaewma   - paint material "carpaint"
--   Hilux:      assets/models/showroom/hilux.glb      "2022 Toyota Hilux" by BHP3D                - paint material "primary"
--               (its flat red paint texture was replaced by a plain colour so it can be repainted, and it was turned to face forward)
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'highlander' slug, 'Wind Chill Pearl' name, '#EDEEEC' hex, 1 sort_order
      UNION ALL SELECT 'highlander', 'Celestial Silver Metallic', '#B8BDC1', 2
      UNION ALL SELECT 'highlander', 'Magnetic Gray Metallic', '#5B5F63', 3
      UNION ALL SELECT 'highlander', 'Midnight Black Metallic', '#0D0D0F', 4
      UNION ALL SELECT 'highlander', 'Ruby Flare Pearl', '#7A1016', 5
      UNION ALL SELECT 'highlander', 'Blueprint', '#1E3557', 6
      UNION ALL SELECT 'fortuner', 'White Pearl', '#EDEDEA', 1
      UNION ALL SELECT 'fortuner', 'Silver Metallic', '#B9BDBF', 2
      UNION ALL SELECT 'fortuner', 'Grey Metallic', '#6A6E72', 3
      UNION ALL SELECT 'fortuner', 'Attitude Black', '#0E0E10', 4
      UNION ALL SELECT 'fortuner', 'Dark Red Mica', '#5C0D12', 5
      UNION ALL SELECT 'fortuner', 'Phantom Brown', '#4A3A2E', 6
      UNION ALL SELECT 'fortuner', 'Dark Blue Mica', '#1F2E45', 7
      UNION ALL SELECT 'hilux', 'Super White', '#EEEFEE', 1
      UNION ALL SELECT 'hilux', 'Silver Metallic', '#BABEC1', 2
      UNION ALL SELECT 'hilux', 'Grey Metallic', '#5E6266', 3
      UNION ALL SELECT 'hilux', 'Attitude Black', '#0D0D0F', 4
      UNION ALL SELECT 'hilux', 'Red Mica', '#5A1818', 5
      UNION ALL SELECT 'hilux', 'Dark Blue Mica', '#1F2E45', 6
      UNION ALL SELECT 'hilux', 'Oxide Bronze', '#5C4A36', 7) c ON c.slug = m.slug
WHERE b.slug = 'toyota'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, CONCAT('assets/models/showroom/', m.slug, '.glb'),
       CASE m.slug WHEN 'highlander' THEN '{"Paint_Color":"Paint"}' WHEN 'fortuner' THEN '{"carpaint":"Paint"}' ELSE '{"primary":"Paint"}' END
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'toyota' AND m.slug IN ('highlander', 'fortuner', 'hilux')
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
