CREATE TABLE IF NOT EXISTS empresa_maquirenta_valorizaciones_aprobaciones (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    central VARCHAR(20) NOT NULL,
    turno VARCHAR(10) NOT NULL,
    periodo_tipo VARCHAR(10) NOT NULL,
    fecha_inicio DATE NOT NULL,
    fecha_fin DATE NOT NULL,
    approved_by_user_id INT NULL,
    approved_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_maquirenta_aprobacion (central, turno, periodo_tipo, fecha_inicio, fecha_fin),
    KEY idx_maquirenta_aprobacion_fecha (approved_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
