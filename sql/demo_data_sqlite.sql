-- ============================================================================
-- Domo - Dataset Demo Italiano Opzionale (SQLite 3)
-- Tutti i record sono contrassegnati con is_demo = 1 per rimozione sicura
-- da Impostazioni -> Sistema -> Gestione Dati Demo.
-- ============================================================================

INSERT OR IGNORE INTO products (ean, name, brand, category, is_food, default_unit, default_min_threshold, default_location, lookup_source, notes, is_demo) VALUES
('8000430133409', 'Latte Intero Fresco Alta Qualita', 'Granarolo', 'Latticini e Uova', 1, 'L', 2.00, 'Frigorifero', 'manual', 'Bottiglia 1 L', 1),
('8001665127585', 'Mozzarella di Bufala Campana', 'Mandara', 'Latticini e Uova', 1, 'conf', 1.00, 'Frigorifero', 'manual', '250 g', 1),
('8076802085738', 'Penne Rigate n. 73', 'Barilla', 'Dispensa e Pasta', 1, 'conf', 2.00, 'Dispensa cucina', 'manual', '500 g', 1),
('8005110000105', 'Passata di Pomodoro Classica', 'Mutti', 'Dispensa e Pasta', 1, 'bott', 3.00, 'Dispensa cucina', 'manual', '700 g', 1),
('8001090603517', 'Detersivo Piatti al Limone', 'Svelto', 'Detersivi e Pulizia', 0, 'flac', 1.00, 'Ripostiglio', 'manual', '980 ml', 1),
('8009470007207', 'Croccantini Cane Adulto Pollo e Riso', 'Monge', 'Animali', 0, 'sacco', 1.00, 'Ripostiglio', 'manual', 'Sacco 12 kg per Luna', 1),
('4008239251206', 'Fieno Naturale di Montagna per Conigli', 'Vitakraft', 'Animali', 0, 'conf', 2.00, 'Ripostiglio', 'manual', '1 kg per Fiocco', 1);

INSERT INTO pantry_items (custom_name, location, quantity, unit, min_threshold, auto_reorder, expiry_date, notes, is_demo) VALUES
('Latte Intero Fresco Alta Qualita', 'Frigorifero', 1.00, 'L', 2.00, 1, date('now', 'localtime', '+2 days'), 'In scadenza e sotto soglia', 1),
('Mozzarella di Bufala Campana', 'Frigorifero', 1.00, 'conf', 1.00, 0, date('now', 'localtime', '+1 day'), 'Consumare entro domani', 1),
('Passata di Pomodoro Classica', 'Dispensa cucina', 2.00, 'bott', 3.00, 1, date('now', 'localtime', '+180 days'), 'Sotto soglia minima', 1),
('Penne Rigate n. 73', 'Dispensa cucina', 4.00, 'conf', 2.00, 1, date('now', 'localtime', '+240 days'), 'Scorta regolare', 1),
('Detersivo Piatti al Limone', 'Ripostiglio', 0.50, 'flac', 1.00, 1, NULL, 'Flacone quasi vuoto', 1),
('Croccantini Cane Adulto (Luna)', 'Ripostiglio', 0.50, 'sacco', 1.00, 1, date('now', 'localtime', '+90 days'), 'Autonomia circa 7 giorni', 1);

INSERT INTO shopping_items (item_name, category, quantity, unit, priority, status, source_type, notes, is_demo) VALUES
('Latte Intero Fresco Alta Qualita', 'Latticini e Uova', 2.00, 'L', 'high', 'pending', 'auto_threshold', 'Sotto soglia in frigo', 1),
('Passata di Pomodoro Classica', 'Dispensa e Pasta', 3.00, 'bott', 'normal', 'pending', 'auto_threshold', 'Per scorta dispensa', 1),
('Mele Golden biologiche', 'Ortofrutta', 1.50, 'kg', 'normal', 'pending', 'manual', 'Croccanti', 1),
('Detersivo Piatti al Limone', 'Detersivi e Pulizia', 2.00, 'flac', 'high', 'pending', 'auto_threshold', 'Quasi terminato', 1),
('Croccantini Cane Adulto Pollo e Riso', 'Animali', 1.00, 'sacco', 'high', 'pending', 'pet_supply', 'Sacco 12 kg per Luna', 1);

INSERT INTO cleaning_tasks (title, room, description, frequency_type, interval_days, next_due_at, is_active, is_demo) VALUES
('Igienizzare piano cottura e lavello', 'Cucina', 'Sgrassatore delicato dopo cena', 'daily', 1, date('now', 'localtime'), 1, 1),
('Passare aspirapolvere (peli animali)', 'Soggiorno', 'Insistere su divano e tappeti', 'custom_days', 2, date('now', 'localtime'), 1, 1),
('Pulizia completa sanitari e doccia', 'Bagno principale', 'Anticalcare su box doccia', 'weekly', 7, date('now', 'localtime', '-1 day'), 1, 1),
('Cambio lenzuola e aerazione materasso', 'Camera matrimoniale', 'Lavaggio 60 gradi', 'weekly', 7, date('now', 'localtime', '+2 days'), 1, 1);

INSERT INTO maintenance_items (title, category, room, description, due_date, remind_days_before, is_recurring, recurrence_unit, recurrence_value, status, estimated_cost, is_demo) VALUES
('Revisione annuale caldaia e controllo fumi', 'Impianti e Caldaia', 'Lavanderia / Ripostiglio', 'Tecnico autorizzato', date('now', 'localtime', '+12 days'), 14, 1, 'months', 12, 'pending', 110.00, 1),
('Pulizia filtri condizionatori', 'Climatizzazione', 'Soggiorno', 'Spray igienizzante split', date('now', 'localtime', '+25 days'), 14, 1, 'months', 6, 'pending', 15.00, 1),
('Pulizia filtro lavatrice e ciclo anticalcare', 'Elettrodomestici', 'Lavanderia / Ripostiglio', 'Ciclo a vuoto 60 gradi', date('now', 'localtime', '+3 days'), 5, 1, 'months', 3, 'pending', 5.00, 1);

INSERT INTO pets (name, species, breed, birth_date, weight_kg, vet_info, notes, is_active, is_demo) VALUES
('Luna', 'Cane', 'Golden Retriever', '2021-04-15', 28.40, 'Clinica Vet San Marco · Dr. Verdi', 'Socievole, sensibile ai pollini.', 1, 1),
('Milo', 'Gatto', 'Europeo', '2020-09-02', 4.60, 'Clinica Vet San Marco · Dr. Verdi', 'Vive in casa + terrazzo protetto.', 1, 1),
('Fiocco', 'Coniglio', 'Ariete Nano', '2023-02-10', 1.80, 'Amb. Esotici Dr.ssa Neri', 'Dieta a base di fieno illimitato.', 1, 1);

INSERT INTO pet_care_schedules (pet_id, care_type, title, dosage_or_notes, is_recurring, recurrence_unit, recurrence_value, next_due_at, remind_days_before, is_active, is_demo)
SELECT id, 'Antiparassitari', 'Antiparassitario mensile', '1 compressa con il pasto', 1, 'months', 1, date('now', 'localtime', '+2 days') || ' 19:00:00', 3, 1, 1 FROM pets WHERE name = 'Luna' AND is_demo = 1 LIMIT 1;

INSERT INTO pet_care_schedules (pet_id, care_type, title, dosage_or_notes, is_recurring, recurrence_unit, recurrence_value, next_due_at, remind_days_before, is_active, is_demo)
SELECT id, 'Antiparassitari', 'Pipetta spot-on', 'Applicare tra le scapole', 1, 'months', 1, date('now', 'localtime', '+4 days') || ' 20:00:00', 3, 1, 1 FROM pets WHERE name = 'Milo' AND is_demo = 1 LIMIT 1;

INSERT INTO garden_tasks (title, zone_or_plant, activity_type, description, schedule_mode, interval_days, active_seasons, next_due_at, is_active, is_demo) VALUES
('Irrigazione erbe aromatiche (basilico, rosmarino)', 'Balcone / Terrazzo', 'watering', 'Annaffiare la sera evitando ristagni', 'interval_days', 2, 'spring,summer,autumn', date('now', 'localtime'), 1, 1),
('Concimazione biologica limone in vaso', 'Limone terrazzo', 'fertilizing', 'Concime bio per agrumi (pet-safe)', 'seasonal', 30, 'spring,summer', date('now', 'localtime', '+5 days'), 1, 1),
('Potatura leggera rose e fiori secchi', 'Aiuola Rose', 'pruning', 'Forbici disinfettate', 'seasonal', 21, 'spring,summer,autumn', date('now', 'localtime', '+9 days'), 1, 1);

INSERT INTO operational_history (domain, action_type, title, details, performed_by_name, performed_at, is_demo) VALUES
('shopping', 'purchased', 'Completata spesa settimanale (8 articoli)', 'Alimentari freschi e detersivi', 'Famiglia Demo', datetime('now', 'localtime'), 1),
('cleaning', 'completed', 'Passare aspirapolvere · Soggiorno', 'Turno ricorrente completato', 'Famiglia Demo', datetime('now', 'localtime', '-1 day'), 1),
('pets', 'care_done', 'Pesatura mensile Luna (28,4 kg) e Milo (4,6 kg)', 'Valori nella norma', 'Famiglia Demo', datetime('now', 'localtime', '-2 days'), 1);
