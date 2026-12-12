CREATE TABLE IF NOT EXISTS attendance_daily_result_overrides (
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    attendance_result ENUM('puntual','tardanza') NOT NULL,
    updated_by_user_id INT UNSIGNED DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id, work_date),
    KEY idx_attendance_daily_result_date (work_date, worker_id),
    CONSTRAINT fk_daily_result_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE CASCADE,
    CONSTRAINT fk_daily_result_user FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
