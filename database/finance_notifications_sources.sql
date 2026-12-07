CREATE TABLE IF NOT EXISTS finance_notification_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 category VARCHAR(24) NOT NULL, record_id INT UNSIGNED NOT NULL,
 subject VARCHAR(180) NOT NULL, event_date DATE NOT NULL, actor_name VARCHAR(180) NOT NULL,
 fields_json TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_finance_notification_category (category,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS finance_notification_source_reads (
 user_id INT UNSIGNED NOT NULL, category VARCHAR(24) NOT NULL, last_seen_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY(user_id,category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
