-- Ejecutar una vez si ya se instaló attendance_manual_field_highlights.sql
-- con la clave anterior de trabajador y fecha.
ALTER TABLE attendance_manual_field_highlights
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (worker_id, work_date, entry_mark_id);
