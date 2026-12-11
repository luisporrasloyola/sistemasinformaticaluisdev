-- Permite varias habilitaciones históricas por persona y cliente/proyecto.
-- Ejecutar una sola vez, después de instalar client_pmi_habilitations.
ALTER TABLE client_pmi_habilitations
    DROP INDEX uq_client_pmi_habilitation_project,
    ADD INDEX idx_client_pmi_habilitation_subject (client_id, project_id, area, subject_id);
