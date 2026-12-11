CREATE TABLE IF NOT EXISTS attendance_manual_field_highlights (
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    entry_mark_id INT UNSIGNED NOT NULL DEFAULT 0,
    exit_mark_id INT UNSIGNED NOT NULL DEFAULT 0,
    fields_json TEXT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id, work_date, entry_mark_id),
    KEY idx_manual_highlights_date (work_date, worker_id),
    CONSTRAINT fk_manual_highlight_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
