-- Requisitos propios del cliente y proyecto, sin modificar PMI Individual.
CREATE TABLE IF NOT EXISTS client_pmi_custom_requirements (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id INT UNSIGNED NOT NULL,
  project_id INT UNSIGNED NOT NULL DEFAULT 0,
  name VARCHAR(180) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_custom_requirement (client_id,project_id,name),
  FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS client_pmi_custom_requirement_positions (
  requirement_id INT UNSIGNED NOT NULL,
  position_id INT UNSIGNED NOT NULL,
  sort_order INT UNSIGNED NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (requirement_id,position_id),
  KEY (position_id),
  FOREIGN KEY (requirement_id) REFERENCES client_pmi_custom_requirements(id) ON DELETE CASCADE,
  FOREIGN KEY (position_id) REFERENCES positions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS client_pmi_custom_requirement_records (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  habilitation_id INT UNSIGNED NOT NULL,
  position_id INT UNSIGNED NOT NULL,
  requirement_id INT UNSIGNED NOT NULL,
  registration_date DATE NOT NULL,
  start_date DATE DEFAULT NULL,
  end_date DATE DEFAULT NULL,
  file_path VARCHAR(255) DEFAULT NULL,
  registered_by_user_id INT UNSIGNED DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_custom_habilitation_position (habilitation_id,position_id,requirement_id),
  KEY (requirement_id,position_id),
  FOREIGN KEY (habilitation_id) REFERENCES client_pmi_habilitations(id) ON DELETE CASCADE,
  FOREIGN KEY (requirement_id,position_id) REFERENCES client_pmi_custom_requirement_positions(requirement_id,position_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
