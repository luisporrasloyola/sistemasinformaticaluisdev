-- Instalar antes de publicar la auditoría de Gastos de personal.
-- No modifica registros previos ni reconstruye cambios que no fueron guardados.
CREATE TABLE IF NOT EXISTS finance_personal_expense_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    worker_id INT UNSIGNED NOT NULL,
    mark_date DATE NOT NULL,
    actor_user_id INT UNSIGNED NULL,
    actor_name VARCHAR(180) NOT NULL,
    actor_role VARCHAR(80) NOT NULL,
    edit_mode VARCHAR(20) NOT NULL,
    changes_json MEDIUMTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_expense_audit_worker_date (worker_id, mark_date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
