-- Historial de ediciones por trabajador y fecha, sin alterar marcaciones existentes.
CREATE TABLE IF NOT EXISTS attendance_report_change_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    actor_id INT UNSIGNED DEFAULT NULL,
    field_name VARCHAR(80) NOT NULL,
    before_value VARCHAR(255) DEFAULT NULL,
    after_value VARCHAR(255) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_report_history_lookup (worker_id, work_date, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
