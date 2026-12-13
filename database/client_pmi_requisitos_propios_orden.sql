-- Ejecutar después de client_pmi_requisitos_propios.sql; conserva los requisitos existentes.
SET @pmi_has_custom_sort = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='client_pmi_custom_requirement_positions' AND COLUMN_NAME='sort_order');
SET @pmi_custom_sort_sql = IF(@pmi_has_custom_sort=0, 'ALTER TABLE client_pmi_custom_requirement_positions ADD COLUMN sort_order INT UNSIGNED NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE pmi_custom_sort_stmt FROM @pmi_custom_sort_sql;
EXECUTE pmi_custom_sort_stmt;
DEALLOCATE PREPARE pmi_custom_sort_stmt;
