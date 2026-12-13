-- Ejecutar después de client_pmi_requisitos_propios.sql y su actualización de orden.
SET @pmi_custom_has_active = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='client_pmi_custom_requirement_positions' AND COLUMN_NAME='active');
SET @pmi_custom_active_sql = IF(@pmi_custom_has_active=0, 'ALTER TABLE client_pmi_custom_requirement_positions ADD COLUMN active TINYINT(1) NOT NULL DEFAULT 1', 'SELECT 1');
PREPARE pmi_custom_active_stmt FROM @pmi_custom_active_sql;
EXECUTE pmi_custom_active_stmt;
DEALLOCATE PREPARE pmi_custom_active_stmt;
