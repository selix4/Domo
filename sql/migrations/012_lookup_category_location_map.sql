-- ============================================================================
-- Domo - Migrazione 012: Mappatura Reparto Spesa -> Ubicazione Dispensa
-- Compatibile con MySQL 8.x (e applicata in modo idempotente anche su SQLite 3
-- tramite domo_ensure_lookup_mapping_schema() in includes/helpers.php).
-- ============================================================================

-- 1. Colonna opzionale per collegare ogni voce di shopping_category a una pantry_location
ALTER TABLE lookup_options
    ADD COLUMN default_target_label VARCHAR(100) NULL DEFAULT NULL AFTER icon_or_color;

-- 2. Popolamento mappature logiche iniziali (solo dove non ancora impostate)
UPDATE lookup_options
SET default_target_label = 'Frigorifero'
WHERE domain = 'shopping_category'
  AND default_target_label IS NULL
  AND LOWER(label) IN (
      'latticini e uova', 'latticini e frigo', 'latticini',
      'carne', 'pesce', 'carne e pesce', 'ortofrutta', 'frutta e verdura', 'salumi e formaggi'
  );

UPDATE lookup_options
SET default_target_label = 'Freezer'
WHERE domain = 'shopping_category'
  AND default_target_label IS NULL
  AND LOWER(label) IN ('surgelati', 'gelati', 'congelati');

UPDATE lookup_options
SET default_target_label = 'Dispensa cucina'
WHERE domain = 'shopping_category'
  AND default_target_label IS NULL
  AND LOWER(label) IN (
      'dispensa e pasta', 'dispensa e conserve', 'dispensa',
      'pane e forno', 'forno e colazione', 'colazione e snack',
      'bevande', 'animali', 'farmacia', 'farmacia / parafarmacia', 'altro'
  );

UPDATE lookup_options
SET default_target_label = 'Ripostiglio'
WHERE domain = 'shopping_category'
  AND default_target_label IS NULL
  AND LOWER(label) IN (
      'detersivi e pulizia', 'casa e detersivi', 'pulizia casa',
      'igiene persona', 'cura persona', 'giardino'
  );
