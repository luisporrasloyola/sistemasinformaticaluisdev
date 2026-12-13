-- Equipos seleccionados por cliente y proyecto y sus documentos requeridos.
-- La configuración anterior de documentos generales se conserva sin cambios.
CREATE TABLE IF NOT EXISTS client_pmi_general_equipment (
  client_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL DEFAULT 0,
  equipment_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (client_id, project_id, equipment_id),
  KEY (equipment_id),
  FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  FOREIGN KEY (equipment_id) REFERENCES maquinarias(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_pmi_general_equipment_requirements (
  client_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL DEFAULT 0,
  equipment_id INT UNSIGNED NOT NULL,
  document_id INT UNSIGNED NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (client_id, project_id, equipment_id, document_id),
  KEY (document_id),
  FOREIGN KEY (client_id, project_id, equipment_id) REFERENCES client_pmi_general_equipment(client_id, project_id, equipment_id) ON DELETE CASCADE,
  FOREIGN KEY (document_id) REFERENCES maquinaria_documentos_catalogo(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
