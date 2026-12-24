CREATE TABLE IF NOT EXISTS empresa_maquirenta_valorizacion_campos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    UNIQUE KEY uq_valorizacion_campo_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS empresa_maquirenta_valorizacion_campo_valores (
    campo_id INT UNSIGNED NOT NULL,
    central VARCHAR(20) NOT NULL,
    charla_id INT UNSIGNED NOT NULL,
    valor DECIMAL(12,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (campo_id, central, charla_id),
    KEY idx_valorizacion_campo_registro (central, charla_id),
    CONSTRAINT fk_valorizacion_campo FOREIGN KEY (campo_id) REFERENCES empresa_maquirenta_valorizacion_campos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
