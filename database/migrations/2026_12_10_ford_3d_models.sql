-- 3D models for the Ford models (all Sketchfab, CC-BY-4.0, credit required), shrunk for the web:
--   Explorer: assets/models/showroom/ford_explorer.glb "Ford Explorer ST" by David_Holiday         - paint "Chocofur_Free_Car_02_Exterior_01_..."
--   Ranger:   assets/models/showroom/ford_ranger.glb   "Ford Ranger Next-Gen 2023 Sport" by Asadawut.Kaewma - paint "carpaint"
--   Everest:  assets/models/showroom/ford_everest.glb  "Ford Everest Sport 2023" by Asadawut.Kaewma         - paint "carpaint"
INSERT INTO model_colors (model_id, name, hex, hex2, sort_order)
SELECT m.model_id, c.name, c.hex, NULL, c.sort_order
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
JOIN (SELECT 'explorer' slug, 'Oxford White' name, '#EEEFEE' hex, 1 sort_order
      UNION ALL SELECT 'explorer', 'Iconic Silver', '#B6BABD', 2
      UNION ALL SELECT 'explorer', 'Carbonized Gray', '#55595D', 3
      UNION ALL SELECT 'explorer', 'Agate Black', '#0D0D0F', 4
      UNION ALL SELECT 'explorer', 'Rapid Red', '#8E1218', 5
      UNION ALL SELECT 'explorer', 'Atlas Blue', '#24344F', 6
      UNION ALL SELECT 'ranger', 'Arctic White', '#EEEFEE', 1
      UNION ALL SELECT 'ranger', 'Aluminium', '#B7BBBE', 2
      UNION ALL SELECT 'ranger', 'Meteor Grey', '#5B5F63', 3
      UNION ALL SELECT 'ranger', 'Shadow Black', '#0D0D0F', 4
      UNION ALL SELECT 'ranger', 'Lucid Red', '#8F1219', 5
      UNION ALL SELECT 'ranger', 'Blue Lightning', '#1F4F9E', 6
      UNION ALL SELECT 'ranger', 'Sedona Orange', '#B5531F', 7
      UNION ALL SELECT 'everest', 'Arctic White', '#EEEFEE', 1
      UNION ALL SELECT 'everest', 'Aluminium', '#B7BBBE', 2
      UNION ALL SELECT 'everest', 'Meteor Grey', '#5B5F63', 3
      UNION ALL SELECT 'everest', 'Absolute Black', '#0D0D0F', 4
      UNION ALL SELECT 'everest', 'Blue Lightning', '#1F4F9E', 5
      UNION ALL SELECT 'everest', 'Equinox Bronze', '#6A5440', 6
      UNION ALL SELECT 'everest', 'Sedona Orange', '#B5531F', 7) c ON c.slug = m.slug
WHERE b.slug = 'ford'
  AND NOT EXISTS (SELECT 1 FROM model_colors x WHERE x.model_id = m.model_id);

INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, CONCAT('assets/models/showroom/ford_', m.slug, '.glb'),
       IF(m.slug = 'explorer', '{"Chocofur_Free_Car_02_Exterior_01_f8d764d2-c0b2-413e-a9ed-499eba3a8822":"Paint"}', '{"carpaint":"Paint"}')
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'ford' AND m.slug IN ('explorer', 'ranger', 'everest')
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
