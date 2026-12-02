-- Fase 2. Ejecutar una vez antes de usar el registro de tramos.
-- Solo agrega vínculos: no modifica attendance_marks, sus fotos, GPS ni fechas.
-- No reconstruye históricos automáticamente ni habilita reingresos en pantalla.
CREATE TABLE IF NOT EXISTS attendance_work_segments (
    entry_mark_id INT UNSIGNED NOT NULL,
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    exit_mark_id INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (entry_mark_id),
    UNIQUE KEY uq_aws_exit (exit_mark_id),
    KEY idx_aws_worker_date (worker_id, work_date),
    CONSTRAINT fk_aws_entry FOREIGN KEY (entry_mark_id)
        REFERENCES attendance_marks (id) ON DELETE RESTRICT,
    CONSTRAINT fk_aws_exit FOREIGN KEY (exit_mark_id)
        REFERENCES attendance_marks (id) ON DELETE RESTRICT,
    CONSTRAINT fk_aws_worker FOREIGN KEY (worker_id)
        REFERENCES workers (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS attendance_work_segment_marks (
    mark_id INT UNSIGNED NOT NULL,
    entry_mark_id INT UNSIGNED NOT NULL,
    event_kind ENUM('entry', 'movement', 'exit') NOT NULL,
    PRIMARY KEY (mark_id),
    KEY idx_awsm_segment (entry_mark_id, mark_id),
    CONSTRAINT fk_awsm_mark FOREIGN KEY (mark_id)
        REFERENCES attendance_marks (id) ON DELETE RESTRICT,
    CONSTRAINT fk_awsm_segment FOREIGN KEY (entry_mark_id)
        REFERENCES attendance_work_segments (entry_mark_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
