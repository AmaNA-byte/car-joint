-- Swap the RAV4's simple built-in 3D model for the detailed 2023 RAV4 Hybrid model.
-- The body paint sits on two materials: Tdummy_material_0_085 (doors, hood, bumpers, fenders, mirrors)
-- and Color_2 (roof, tailgate, part of the rear fender). Both follow the chosen paint colour.
UPDATE showroom_models sm
JOIN car_models m ON m.model_id = sm.model_id
JOIN car_brands b ON b.brand_id = m.brand_id
SET sm.glb_url = 'assets/models/showroom/rav4_hybrid.glb',
    sm.material_map = '{"Tdummy_material_0_085":"Paint","Color_2":"Paint"}'
WHERE b.slug = 'toyota' AND m.slug = 'rav4';
