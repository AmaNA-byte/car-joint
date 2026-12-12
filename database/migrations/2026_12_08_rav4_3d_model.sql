-- Use the code-built RAV4 3D model (tools/showroom/build_rav4.py) for the Toyota RAV4
-- in the 3D showroom and on its model page. Its materials already use the part names.
INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, 'assets/models/showroom/rav4.glb', NULL
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.name = 'Toyota' AND m.slug = 'rav4'
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = NULL;
