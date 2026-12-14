CREATE TABLE IF NOT EXISTS maquinaria_tipos_equipo (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nombre VARCHAR(150) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_maquinaria_tipo_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
