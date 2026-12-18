SET @pmi_has_catalog_order = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'requirements_catalog' AND COLUMN_NAME = 'pmi_sort_order'
);
SET @pmi_catalog_order_sql = IF(
    @pmi_has_catalog_order = 0,
    'ALTER TABLE requirements_catalog ADD COLUMN pmi_sort_order INT UNSIGNED NOT NULL DEFAULT 0',
    'SELECT 1'
);
PREPARE pmi_catalog_order_stmt FROM @pmi_catalog_order_sql;
EXECUTE pmi_catalog_order_stmt;
DEALLOCATE PREPARE pmi_catalog_order_stmt;

CREATE TABLE IF NOT EXISTS pmi_requirement_local_orders (
    worker_id INT UNSIGNED NOT NULL,
    position_id INT UNSIGNED NOT NULL,
    scope_id INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (worker_id, position_id, scope_id)
) ENGINE=InnoDB;
