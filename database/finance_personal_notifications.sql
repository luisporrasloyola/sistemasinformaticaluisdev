CREATE TABLE IF NOT EXISTS finance_personal_notification_reads (
    user_id INT UNSIGNED NOT NULL PRIMARY KEY,
    last_seen_id BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
