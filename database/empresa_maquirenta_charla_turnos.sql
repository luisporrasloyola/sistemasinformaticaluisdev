-- Ejecutar una vez. Los registros y maquinarias existentes quedan en Turno Dia.
ALTER TABLE empresa_maquirenta_charla_preoperacional_maquinarias
    ADD COLUMN turno ENUM('dia', 'noche') NOT NULL DEFAULT 'dia' AFTER nombre,
    DROP INDEX uq_emcp_maquinaria_nombre,
    ADD UNIQUE KEY uq_emcp_maquinaria_nombre_turno (nombre, turno);

ALTER TABLE empresa_maquirenta_santa_rosa_charla_preoperacional_maquinarias
    ADD COLUMN turno ENUM('dia', 'noche') NOT NULL DEFAULT 'dia' AFTER nombre,
    DROP INDEX uq_emsrcp_maquinaria_nombre,
    ADD UNIQUE KEY uq_emsrcp_maquinaria_nombre_turno (nombre, turno);

-- Los importes diarios se separan por turno para no mezclar dia y noche.
ALTER TABLE empresa_maquirenta_valorizacion_supervisor
    ADD COLUMN turno ENUM('dia', 'noche') NOT NULL DEFAULT 'dia' AFTER fecha,
    DROP PRIMARY KEY, ADD PRIMARY KEY (central, fecha, turno);
ALTER TABLE empresa_maquirenta_valorizacion_detalles
    ADD COLUMN turno ENUM('dia', 'noche') NOT NULL DEFAULT 'dia' AFTER fecha,
    DROP PRIMARY KEY, ADD PRIMARY KEY (central, fecha, turno);
ALTER TABLE empresa_maquirenta_valorizacion_ajustes_dia
    ADD COLUMN turno ENUM('dia', 'noche') NOT NULL DEFAULT 'dia' AFTER fecha,
    DROP PRIMARY KEY, ADD PRIMARY KEY (central, fecha, turno);
