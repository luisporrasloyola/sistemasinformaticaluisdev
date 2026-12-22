-- Catálogo independiente; las marcas desactivadas se conservan en las maquinarias existentes.
CREATE TABLE IF NOT EXISTS maquinaria_marcas (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(150) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_maquinaria_marca_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @marca_columna_existe = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maquinarias' AND COLUMN_NAME = 'marca');
SET @marca_sql = IF(@marca_columna_existe = 0, 'ALTER TABLE maquinarias ADD COLUMN marca VARCHAR(150) NOT NULL DEFAULT '''' AFTER equipo', 'SELECT 1');
PREPARE maquinaria_marca_stmt FROM @marca_sql;
EXECUTE maquinaria_marca_stmt;
DEALLOCATE PREPARE maquinaria_marca_stmt;
