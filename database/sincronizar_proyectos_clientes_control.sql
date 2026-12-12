-- Incorpora los proyectos existentes de Clientes al catálogo de Control de personal.
-- No reemplaza proyectos existentes ni modifica las asociaciones de PMI.
INSERT INTO attendance_projects (name, status)
SELECT c.name, 1 FROM client_project_catalog c
LEFT JOIN attendance_projects a ON a.name = c.name
WHERE a.id IS NULL
ON DUPLICATE KEY UPDATE id = attendance_projects.id;
