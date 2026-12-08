CREATE TABLE IF NOT EXISTS attendance_worked_hour_adjustments (
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    enabled_by_user_id INT UNSIGNED DEFAULT NULL,
    enabled_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id, work_date),
    KEY idx_attendance_hour_adjust_date (work_date, worker_id),
    CONSTRAINT fk_attendance_hour_adjust_worker FOREIGN KEY (worker_id) REFERENCES workers (id) ON DELETE CASCADE,
    CONSTRAINT fk_attendance_hour_adjust_user FOREIGN KEY (enabled_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
