-- Domo - Migrazione 015: Scadenze Amministrative, Utenze, Veicoli & Garanzie (Prompt 32)
-- Compatibile con MySQL 8+ e SQLite 3 (eseguita in modo idempotente anche a runtime da includes/deadlines.php)

-- 1. Estensione maintenance_items con tipologia (technical | admin) e riferimento/targa/matricola
ALTER TABLE maintenance_items ADD COLUMN item_kind VARCHAR(20) NOT NULL DEFAULT 'technical';
ALTER TABLE maintenance_items ADD COLUMN reference_code VARCHAR(120) NULL DEFAULT NULL;

-- 2. Classificazione automatica dei record storici gia esistenti di tipo amministrativo/veicoli/garanzie
UPDATE maintenance_items
SET item_kind = 'admin'
WHERE LOWER(category) LIKE '%auto%'
   OR LOWER(category) LIKE '%bollo%'
   OR LOWER(category) LIKE '%assicur%'
   OR LOWER(category) LIKE '%revision%'
   OR LOWER(category) LIKE '%utenz%'
   OR LOWER(category) LIKE '%bollett%'
   OR LOWER(category) LIKE '%contratt%'
   OR LOWER(category) LIKE '%garanz%'
   OR LOWER(category) LIKE '%document%'
   OR LOWER(category) LIKE '%abbonam%'
   OR LOWER(category) LIKE '%tass%';

-- 3. Categorie configurabili iniziali per Manutenzioni & Scadenze (lookup_options: deadline_category)
-- Nota: icon_or_color salva il colore badge; default_target_label salva il tipo predefinito ('technical' | 'admin')
INSERT IGNORE INTO lookup_options (domain, label, icon_or_color, default_target_label, sort_order, is_active, created_at, updated_at) VALUES
('deadline_category', 'Impianti e Caldaia', '#0f766e', 'technical', 10, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
('deadline_category', 'Filtri e Elettrodomestici', '#0284c7', 'technical', 20, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
('deadline_category', 'Interventi Casa', '#475569', 'technical', 30, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
('deadline_category', 'Bollo / Assicurazione / Revisione auto', '#b45309', 'admin', 40, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
('deadline_category', 'Utenze / Bollette / Contratti', '#7c3aed', 'admin', 50, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
('deadline_category', 'Garanzie elettrodomestici', '#0891b2', 'admin', 60, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
('deadline_category', 'Documenti / Abbonamenti / Tasse casa', '#be123c', 'admin', 70, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
('deadline_category', 'Promemoria Vari', '#64748b', 'technical', 80, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
