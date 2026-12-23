-- Ejecutar después de maquinaria_tipos_equipo.sql y client_pmi_equipos_requisitos.sql.
-- Conserva las tablas anteriores y reúne por tipo los documentos ya configurados.
CREATE TABLE IF NOT EXISTS client_pmi_general_equipment_types (
  client_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL DEFAULT 0,
  equipment_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (client_id, project_id, equipment_id),
  KEY (equipment_id),
  FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  FOREIGN KEY (equipment_id) REFERENCES maquinaria_tipos_equipo(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_pmi_general_equipment_type_requirements (
  client_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL DEFAULT 0,
  equipment_id INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (client_id, project_id, equipment_id, document_id),
  KEY (document_id),
  FOREIGN KEY (client_id, project_id, equipment_id) REFERENCES client_pmi_general_equipment_types(client_id, project_id, equipment_id) ON DELETE CASCADE,
  FOREIGN KEY (document_id) REFERENCES maquinaria_documentos_catalogo(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_pmi_equipment_type_migrations (
  migration_name VARCHAR(100) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

START TRANSACTION;
-- Los nombres históricos ausentes del catálogo se conservan como tipos inactivos.
INSERT IGNORE INTO maquinaria_tipos_equipo (nombre, activo)
SELECT DISTINCT TRIM(m.equipo), 0
FROM client_pmi_general_equipment ge JOIN maquinarias m ON m.id=ge.equipment_id
WHERE TRIM(COALESCE(m.equipo, '')) <> ''
  AND NOT EXISTS (SELECT 1 FROM client_pmi_equipment_type_migrations WHERE migration_name='initial_types_v1');

INSERT IGNORE INTO client_pmi_general_equipment_types (client_id, project_id, equipment_id)
SELECT DISTINCT ge.client_id, ge.project_id, t.id
FROM client_pmi_general_equipment ge JOIN maquinarias m ON m.id=ge.equipment_id
JOIN maquinaria_tipos_equipo t ON t.nombre COLLATE utf8mb4_unicode_ci=TRIM(m.equipo) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (SELECT 1 FROM client_pmi_equipment_type_migrations WHERE migration_name='initial_types_v1');

INSERT IGNORE INTO client_pmi_general_equipment_type_requirements (client_id, project_id, equipment_id, document_id, sort_order)
SELECT er.client_id, er.project_id, t.id, er.document_id, MIN(er.sort_order)
FROM client_pmi_general_equipment_requirements er JOIN maquinarias m ON m.id=er.equipment_id
JOIN maquinaria_tipos_equipo t ON t.nombre COLLATE utf8mb4_unicode_ci=TRIM(m.equipo) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (SELECT 1 FROM client_pmi_equipment_type_migrations WHERE migration_name='initial_types_v1')
GROUP BY er.client_id, er.project_id, t.id, er.document_id;
INSERT IGNORE INTO client_pmi_equipment_type_migrations (migration_name) VALUES ('initial_types_v1');
COMMIT;
