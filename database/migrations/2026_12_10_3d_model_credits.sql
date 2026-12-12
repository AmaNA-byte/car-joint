-- Credits for the 3D model files (Creative Commons licences require the title, author, source and licence
-- to be shown, plus a note of any changes). Shown under each 3D viewer and on the About page.
-- includes/showroom.php adds these columns automatically too; this file also fills them in.
ALTER TABLE showroom_models
    ADD COLUMN IF NOT EXISTS credit_title   VARCHAR(160) NULL AFTER material_map,
    ADD COLUMN IF NOT EXISTS credit_author  VARCHAR(120) NULL AFTER credit_title,
    ADD COLUMN IF NOT EXISTS credit_url     VARCHAR(500) NULL AFTER credit_author,
    ADD COLUMN IF NOT EXISTS credit_license VARCHAR(40)  NULL AFTER credit_url,
    ADD COLUMN IF NOT EXISTS credit_changes VARCHAR(200) NULL AFTER credit_license;

UPDATE showroom_models s
JOIN (
    SELECT 'assets/models/showroom/corolla.glb' f, 'Toyota Corolla 2020' t, 'ItsDiyor' a, 'https://sketchfab.com/3d-models/toyota-corolla-2020-6d7d34ee42734d1ab28a6b1f1c5fc4fc' u, 'CC BY 4.0' l, 'colour made changeable' c
    UNION ALL SELECT 'assets/models/showroom/camry.glb', '2025 Toyota Camry (XV80) Hybrid', 'Ddiaz Design', 'https://sketchfab.com/3d-models/2025-toyota-camry-xv80-hybrid-53f8cbf2483940fba956f4e740a3a4ae', 'CC BY-NC-SA 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/rav4_hybrid.glb', '2023 Toyota RAV4 Hybrid', 'Ddiaz Design', 'https://sketchfab.com/3d-models/2023-toyota-rav4-hybrid-ed155ad0cb7d447085a519eaff9aa2df', 'CC BY-NC-SA 4.0', 'colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/prado.glb', '2025 Toyota Land Cruiser 250', 'Ddiaz Design', 'https://sketchfab.com/3d-models/2025-toyota-land-cruiser-250-b53e78d5e3474474a788e7ef4deccda0', 'CC BY-NC-SA 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/land_cruiser.glb', '2024 Toyota Land Cruiser 250 First Edition', 'Ddiaz Design', 'https://sketchfab.com/3d-models/2024-toyota-land-cruiser-250-first-edition-26458d2f6450404d84dd70d42cd41ac4', 'CC BY-NC-SA 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/hilux.glb', '2022 Toyota Hilux', 'BHP3D', 'https://sketchfab.com/3d-models/2022-toyota-hilux-82bd37c5065040098fb0b86e07fcb959', 'CC BY 4.0', 'file size reduced, paint texture replaced so the colour can change, turned to face forward'
    UNION ALL SELECT 'assets/models/showroom/highlander.glb', 'Toyota Highlander 2020', 'ItsDiyor', 'https://sketchfab.com/3d-models/toyota-highlander-2020-ff144d062f244a3ebfae71bc2a41564b', 'CC BY 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/fortuner.glb', 'Toyota Fortuner 2021', 'Asadawut.Kaewma', 'https://sketchfab.com/3d-models/toyota-fortuner-2021-a70b997f11b7482e9affbf318a508f85', 'CC BY 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/lexus_es.glb', '2025 Lexus ES 300h', 'Ddiaz Design', 'https://sketchfab.com/3d-models/2025-lexus-es-300h-71e1a01dd61343cda07cb02fb55bbd9d', 'CC BY-NC-SA 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/lexus_rx.glb', 'Lexus RX', 'Nieve5677', 'https://sketchfab.com/3d-models/lexus-rx-355b521097834003ba85e5a42ac28320', 'CC BY 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/lexus_gx.glb', '2024 Lexus GX', 'DisneyCars', 'https://sketchfab.com/3d-models/2024-lexus-gx-e244015ca952458da17f72356a9e6825', 'CC BY 4.0', 'file size reduced, turned to face forward, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/lexus_lx.glb', '2025 Lexus LX700h', 'Ddiaz Design', 'https://sketchfab.com/3d-models/2025-lexus-lx700h-1dd2df7c68e74ca3a3ea83fb6c4bd1a2', 'CC BY-NC-SA 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/honda_civic.glb', '2023 Honda Civic Type R', 'Ddiaz Design', 'https://sketchfab.com/3d-models/2023-honda-civic-type-r-8c9484184a2b4254aafd67418b8c18db', 'CC BY-NC-SA 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/honda_accord.glb', '2024 Honda Accord', 'NazhDesign', 'https://sketchfab.com/3d-models/2024-honda-accord-89820f6164ec491da844f286b612d8d4', 'CC BY 4.0', 'file size reduced, body colour moved to its own material so it can change, turned to face forward'
    UNION ALL SELECT 'assets/models/showroom/honda_cr-v.glb', '2025 Honda CR-V 1.5 VTEC Turbo CVT', 'Palma123 JAAT', 'https://sketchfab.com/3d-models/2025-honda-cr-v-15-vtec-turbo-cvt-91c6673859444597bf006a0ef8570005', 'CC BY 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/honda_pilot.glb', 'Honda Pilot 2025', 'teenlin3', 'https://sketchfab.com/3d-models/honda-pilot-2025-3449487c9e6842be959fdaacef473df1', 'CC BY 4.0', 'file size reduced, body paint split into its own material so the colour can change'
    UNION ALL SELECT 'assets/models/showroom/ford_ranger.glb', 'Ford Ranger Next-Gen 2023 Sport', 'Asadawut.Kaewma', 'https://sketchfab.com/3d-models/ford-ranger-next-gen-2023-sport-e93ac097ee9a46a4a9decca9aceed03c', 'CC BY 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/ford_explorer.glb', 'Ford Explorer ST', 'David_Holiday', 'https://sketchfab.com/3d-models/ford-explorer-st-7245ab8eb82248dfb93493ed9a79e1b1', 'CC BY 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/ford_everest.glb', 'Ford Everest Sport 2023', 'Asadawut.Kaewma', 'https://sketchfab.com/3d-models/ford-everest-sport-2023-c37bec0353a94f90a3acbe09ceb3aecf', 'CC BY 4.0', 'file size reduced, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/g63.glb', 'Mersedes-Benz G63 AMG', 'Black Snow', 'https://sketchfab.com/3d-models/mersedes-benz-g63-amg-e5e2a1d2238048a1a494b3df983c16bb', 'CC BY 4.0', 'repainted black, colour made changeable'
    UNION ALL SELECT 'assets/models/showroom/mercedes_e-class.glb', 'Mercedes E Class W212', 'Peter_D', 'https://sketchfab.com/3d-models/mercedes-e-class-w212-119c5e10733142b197aa53b86f6aeb04', 'CC BY 4.0', 'file size reduced, turned to face forward, colour made changeable'
) c ON c.f = s.glb_url
SET s.credit_title = c.t, s.credit_author = c.a, s.credit_url = c.u, s.credit_license = c.l, s.credit_changes = c.c;
