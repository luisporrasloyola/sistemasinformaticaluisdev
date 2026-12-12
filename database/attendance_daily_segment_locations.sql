-- Lugares corregidos por trabajador, fecha, tramo y tipo de marcación.
CREATE TABLE IF NOT EXISTS attendance_daily_segment_locations (
    worker_id INT UNSIGNED NOT NULL,
    work_date DATE NOT NULL,
    entry_mark_id INT UNSIGNED NOT NULL,
    mark_type ENUM('entrada','salida') NOT NULL,
    location_id INT UNSIGNED NOT NULL,
    updated_by_user_id INT UNSIGNED DEFAULT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (worker_id, work_date, entry_mark_id, mark_type),
    KEY idx_daily_segment_location_date (work_date, worker_id),
    CONSTRAINT fk_daily_seg_loc_worker FOREIGN KEY (worker_id) REFERENCES workers(id) ON DELETE CASCADE,
    CONSTRAINT fk_daily_seg_loc_entry FOREIGN KEY (entry_mark_id) REFERENCES attendance_marks(id) ON DELETE CASCADE,
    CONSTRAINT fk_daily_seg_loc_location FOREIGN KEY (location_id) REFERENCES attendance_locations(id),
    CONSTRAINT fk_daily_seg_loc_user FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
