-- Fechas propias del pase. No modifica ni elimina los archivos existentes.
SET @pmi_pass_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='client_pmi_habilitations' AND COLUMN_NAME='pass_registration_date');
SET @pmi_pass_sql = IF(@pmi_pass_col=0, 'ALTER TABLE client_pmi_habilitations ADD COLUMN pass_registration_date DATE NULL', 'SELECT 1');
PREPARE pmi_pass_stmt FROM @pmi_pass_sql; EXECUTE pmi_pass_stmt; DEALLOCATE PREPARE pmi_pass_stmt;
SET @pmi_pass_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='client_pmi_habilitations' AND COLUMN_NAME='pass_start_date');
SET @pmi_pass_sql = IF(@pmi_pass_col=0, 'ALTER TABLE client_pmi_habilitations ADD COLUMN pass_start_date DATE NULL', 'SELECT 1');
PREPARE pmi_pass_stmt FROM @pmi_pass_sql; EXECUTE pmi_pass_stmt; DEALLOCATE PREPARE pmi_pass_stmt;
SET @pmi_pass_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='client_pmi_habilitations' AND COLUMN_NAME='pass_end_date');
SET @pmi_pass_sql = IF(@pmi_pass_col=0, 'ALTER TABLE client_pmi_habilitations ADD COLUMN pass_end_date DATE NULL', 'SELECT 1');
PREPARE pmi_pass_stmt FROM @pmi_pass_sql; EXECUTE pmi_pass_stmt; DEALLOCATE PREPARE pmi_pass_stmt;
