-- ============================================================================
-- Domo - Seed Base SQLite (Classificazioni iniziali italiane "La Mia Casa")
-- ============================================================================
-- Popola le classificazioni predefinite in lookup_options senza inserire dati demo.
-- I dati dimostrativi opzionali risiedono in sql/demo_data_sqlite.sql (is_demo = 1).

INSERT OR IGNORE INTO lookup_options (domain, label, icon_or_color, sort_order, is_active) VALUES
('shopping_category', 'Ortofrutta', '#16a34a', 10, 1),
('shopping_category', 'Latticini e Uova', '#0ea5e9', 20, 1),
('shopping_category', 'Carne', '#dc2626', 30, 1),
('shopping_category', 'Pesce', '#0284c7', 40, 1),
('shopping_category', 'Pane e Forno', '#d97706', 50, 1),
('shopping_category', 'Dispensa e Pasta', '#ca8a04', 60, 1),
('shopping_category', 'Surgelati', '#2563eb', 70, 1),
('shopping_category', 'Bevande', '#0891b2', 80, 1),
('shopping_category', 'Colazione e Snack', '#ea580c', 90, 1),
('shopping_category', 'Detersivi e Pulizia', '#7c3aed', 100, 1),
('shopping_category', 'Igiene Persona', '#db2777', 110, 1),
('shopping_category', 'Animali', '#0f766e', 120, 1),
('shopping_category', 'Giardino', '#15803d', 130, 1),
('shopping_category', 'Farmacia', '#e11d48', 140, 1),
('shopping_category', 'Altro', '#64748b', 150, 1),

('pantry_location', 'Frigorifero', '#0284c7', 10, 1),
('pantry_location', 'Freezer', '#2563eb', 20, 1),
('pantry_location', 'Dispensa cucina', '#0f766e', 30, 1),
('pantry_location', 'Ripostiglio', '#7c3aed', 40, 1),
('pantry_location', 'Lavanderia', '#0891b2', 50, 1),
('pantry_location', 'Cantina', '#92400e', 60, 1),
('pantry_location', 'Garage', '#475569', 70, 1),
('pantry_location', 'Altro', '#64748b', 80, 1),

('house_room', 'Cucina', '#ea580c', 10, 1),
('house_room', 'Soggiorno', '#0f766e', 20, 1),
('house_room', 'Camera matrimoniale', '#4f46e5', 30, 1),
('house_room', 'Camera 2', '#6366f1', 40, 1),
('house_room', 'Bagno principale', '#0284c7', 50, 1),
('house_room', 'Bagno servizio', '#0891b2', 60, 1),
('house_room', 'Ingresso / Corridoio', '#64748b', 70, 1),
('house_room', 'Lavanderia / Ripostiglio', '#7c3aed', 80, 1),
('house_room', 'Balcone / Terrazzo', '#16a34a', 90, 1),
('house_room', 'Giardino / Esterno', '#15803d', 100, 1),
('house_room', 'Generale', '#475569', 110, 1),

('pet_care_type', 'Vaccini', '#0f766e', 10, 1),
('pet_care_type', 'Visite veterinarie', '#0284c7', 20, 1),
('pet_care_type', 'Farmaci', '#dc2626', 30, 1),
('pet_care_type', 'Terapie cicliche', '#e11d48', 40, 1),
('pet_care_type', 'Antiparassitari', '#d97706', 50, 1),
('pet_care_type', 'Toelettatura', '#9333ea', 60, 1),
('pet_care_type', 'Pesatura', '#0891b2', 70, 1),
('pet_care_type', 'Scorte dedicate', '#15803d', 80, 1),
('pet_care_type', 'Altro', '#64748b', 90, 1);

INSERT OR IGNORE INTO app_settings (setting_key, setting_value) VALUES ('default_theme_slug', 'nordic-light');
