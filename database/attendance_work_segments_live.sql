-- Fase 3. Ejecutar una vez DESPUÉS de attendance_work_segments.sql.
-- Distingue tramos capturados en vivo de reconstrucciones históricas incompletas.
ALTER TABLE attendance_work_segments
    ADD COLUMN capture_mode ENUM('legacy', 'live') NOT NULL DEFAULT 'legacy' AFTER work_date,
    ADD KEY idx_aws_live_open (worker_id, capture_mode, exit_mark_id);
