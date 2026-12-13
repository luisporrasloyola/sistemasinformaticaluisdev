-- Conserva los archivos y datos cuando se retira el último puesto de una habilitación.
SET @pmi_hidden_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='client_pmi_habilitations' AND COLUMN_NAME='is_hidden');
SET @pmi_hidden_sql = IF(@pmi_hidden_exists=0, 'ALTER TABLE client_pmi_habilitations ADD COLUMN is_hidden TINYINT(1) NOT NULL DEFAULT 0', 'SELECT 1');
PREPARE pmi_hidden_stmt FROM @pmi_hidden_sql;
EXECUTE pmi_hidden_stmt;
DEALLOCATE PREPARE pmi_hidden_stmt;
