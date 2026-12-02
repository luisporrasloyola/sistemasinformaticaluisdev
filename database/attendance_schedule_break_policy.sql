-- Migración histórica de la fase 4. El descuento fijo actual no requiere esta columna.
ALTER TABLE attendance_schedule_days
    ADD COLUMN break_policy ENUM('legacy', 'window', 'none') NOT NULL DEFAULT 'legacy' AFTER break_end;

UPDATE attendance_schedule_days
SET break_policy = 'window'
WHERE break_start IS NOT NULL AND break_end IS NOT NULL AND break_start <> break_end;
