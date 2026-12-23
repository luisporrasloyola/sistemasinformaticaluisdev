-- Nombre independiente por registro de valorización. No modifica el catálogo de charlas.
SET @valuation_column_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'empresa_maquirenta_valorizacion_equipos'
      AND COLUMN_NAME = 'nombre_equipo'
);
SET @valuation_sql = IF(@valuation_column_exists = 0,
    'ALTER TABLE empresa_maquirenta_valorizacion_equipos ADD COLUMN nombre_equipo VARCHAR(150) NULL',
    'SELECT 1');
PREPARE valuation_statement FROM @valuation_sql;
EXECUTE valuation_statement;
DEALLOCATE PREPARE valuation_statement;
