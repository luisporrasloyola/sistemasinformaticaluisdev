-- Proyecto corregido para un tramo y una fecha, sin alterar sus marcaciones originales.
CREATE TABLE IF NOT EXISTS attendance_daily_segment_projects (
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    entry_mark_id INT UNSIGNED NOT NULL,
    project_id INT UNSIGNED NOT NULL,
    updated_by_user_id INT UNSIGNED DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id, work_date, entry_mark_id),
    KEY idx_daily_segment_project_date (work_date, worker_id),
    CONSTRAINT fk_daily_seg_proj_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE CASCADE,
    CONSTRAINT fk_daily_seg_proj_entry FOREIGN KEY (entry_mark_id) REFERENCES attendance_marks(id) ON DELETE CASCADE,
    CONSTRAINT fk_daily_seg_proj_project FOREIGN KEY (project_id) REFERENCES attendance_projects(id),
    CONSTRAINT fk_daily_seg_proj_user FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
