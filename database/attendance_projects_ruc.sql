-- Agrega RUC opcional a los proyectos existentes; seguro si ya fue aplicado.
SET @attendance_ruc_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance_projects' AND COLUMN_NAME = 'ruc');
SET @attendance_ruc_sql = IF(@attendance_ruc_exists = 0,
    'ALTER TABLE attendance_projects ADD COLUMN ruc TEXT NULL DEFAULT NULL AFTER name',
    'SELECT 1');
PREPARE attendance_ruc_statement FROM @attendance_ruc_sql;
EXECUTE attendance_ruc_statement;
DEALLOCATE PREPARE attendance_ruc_statement;
-- Amplía la columna si se ejecutó una versión anterior con límite de 11 caracteres.
SET @attendance_ruc_type = (SELECT DATA_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance_projects' AND COLUMN_NAME = 'ruc' LIMIT 1);
SET @attendance_ruc_sql = IF(@attendance_ruc_type <> 'text',
    'ALTER TABLE attendance_projects MODIFY COLUMN ruc TEXT NULL DEFAULT NULL',
    'SELECT 1');
PREPARE attendance_ruc_statement FROM @attendance_ruc_sql;
EXECUTE attendance_ruc_statement;
DEALLOCATE PREPARE attendance_ruc_statement;
