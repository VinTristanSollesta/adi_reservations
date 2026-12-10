SET @migration_sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'reservations'
       AND column_name = 'reservation_end_date') = 0,
    'ALTER TABLE reservations ADD COLUMN reservation_end_date DATE NULL AFTER reservation_date',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

UPDATE reservations
SET reservation_end_date = reservation_date
WHERE reservation_end_date IS NULL;

SET @migration_sql = IF(
    (SELECT is_nullable FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'reservations'
       AND column_name = 'reservation_end_date') = 'YES',
    'ALTER TABLE reservations MODIFY COLUMN reservation_end_date DATE NOT NULL',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'reservations'
       AND column_name = 'projector_id') = 0,
    'ALTER TABLE reservations ADD COLUMN projector_id BIGINT UNSIGNED NULL AFTER quantity',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
    (SELECT COUNT(*) FROM information_schema.statistics
     WHERE table_schema = DATABASE()
       AND table_name = 'reservations'
       AND index_name = 'idx_reservations_projector_dates') = 0,
    'ALTER TABLE reservations ADD INDEX idx_reservations_projector_dates (projector_id, reservation_date, reservation_end_date, status)',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_sql = IF(
    (SELECT COUNT(*) FROM information_schema.key_column_usage
     WHERE table_schema = DATABASE()
       AND table_name = 'reservations'
       AND column_name = 'projector_id'
       AND referenced_table_name = 'projectors') = 0,
    'ALTER TABLE reservations ADD CONSTRAINT fk_reservations_projector FOREIGN KEY (projector_id) REFERENCES projectors (id) ON DELETE SET NULL',
    'SELECT 1'
);
PREPARE migration_statement FROM @migration_sql;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
