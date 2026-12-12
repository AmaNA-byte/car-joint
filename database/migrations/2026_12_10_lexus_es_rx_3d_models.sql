-- 3D models for the Lexus ES and RX (both shrunk for the web). Both models already have colours.
--   ES: assets/models/showroom/lexus_es.glb "2025 Lexus ES 300h" by Ddiaz Design (Sketchfab, CC-BY-NC-SA-4.0: non-commercial only) - paint "CarPaint"
--   RX: assets/models/showroom/lexus_rx.glb "Lexus RX" by Nieve5677 (Sketchfab, CC-BY-4.0, credit required)                  - paint "body"
INSERT INTO showroom_models (model_id, glb_url, material_map)
SELECT m.model_id, CONCAT('assets/models/showroom/lexus_', m.slug, '.glb'),
       IF(m.slug = 'es', '{"CarPaint":"Paint"}', '{"body":"Paint"}')
FROM car_models m JOIN car_brands b ON b.brand_id = m.brand_id
WHERE b.slug = 'lexus' AND m.slug IN ('es', 'rx')
ON DUPLICATE KEY UPDATE glb_url = VALUES(glb_url), material_map = VALUES(material_map);
