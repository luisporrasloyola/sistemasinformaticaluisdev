-- Incorpora al catálogo activo el tipo OK que ya existe en maquinaria.
-- No modifica ni elimina los demás tipos o sus configuraciones históricas.
INSERT INTO maquinaria_tipos_equipo (nombre, activo)
SELECT DISTINCT TRIM(equipo), 1
FROM maquinarias
WHERE TRIM(COALESCE(equipo, '')) = 'OK'
ON DUPLICATE KEY UPDATE activo = 1;
