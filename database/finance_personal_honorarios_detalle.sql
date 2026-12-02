-- Ejecutar una vez antes de publicar el editor de honorarios por concepto.
-- El importe total continúa en finance_personal_per_diem_edits.honorarios.
CREATE TABLE IF NOT EXISTS finance_personal_honorarios_detalle (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    worker_id INT UNSIGNED NOT NULL,
    mark_date DATE NOT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    amount DECIMAL(9,2) NOT NULL,
    reason VARCHAR(1000) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY idx_personal_honorarios_fecha (worker_id, mark_date, sort_order, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
