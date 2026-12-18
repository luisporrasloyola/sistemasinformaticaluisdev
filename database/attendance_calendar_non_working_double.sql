-- NULL conserva la regla de los días no laborables existentes.
-- 0 y 1 identifican una corrección individual del Dashboard y su multiplicador.
ALTER TABLE attendance_calendar_days
    ADD COLUMN non_working_double_enabled TINYINT(1) NULL DEFAULT NULL;
