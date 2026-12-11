-- Proyecto corregido para una fecha concreta, sin alterar el tramo completo.
CREATE TABLE IF NOT EXISTS attendance_daily_project_overrides (
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    project_id INT UNSIGNED DEFAULT NULL,
    updated_by_user_id INT UNSIGNED DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id, work_date),
    KEY idx_daily_project_date (work_date, worker_id),
    CONSTRAINT fk_daily_project_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE CASCADE,
    CONSTRAINT fk_daily_project_project FOREIGN KEY (project_id) REFERENCES attendance_projects(id) ON DELETE SET NULL,
    CONSTRAINT fk_daily_project_user FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
