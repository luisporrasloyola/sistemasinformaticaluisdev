-- Corrección puntual confirmada: Camila terminó el 05/12/2026 a las 13:00.
-- Ejecutar solo después de verificar que el respaldo y los IDs corresponden
-- a la misma instalación. Las condiciones evitan modificar otros registros.
START TRANSACTION;

UPDATE attendance_marks AS salida
JOIN attendance_work_segments AS tramo
  ON tramo.exit_mark_id = salida.id
JOIN attendance_marks AS entrada
  ON entrada.id = tramo.entry_mark_id
SET salida.marked_at = '2026-12-05 13:00:00'
WHERE salida.id = 2244
  AND salida.worker_id = 2
  AND salida.mark_type = 'salida'
  AND salida.mark_date = '2026-12-05'
  AND salida.mark_time = '13:00:00'
  AND salida.marked_at = '2026-12-10 13:00:00'
  AND tramo.worker_id = 2
  AND tramo.work_date = '2026-12-05'
  AND entrada.id = 2161
  AND entrada.worker_id = 2
  AND entrada.mark_type = 'entrada'
  AND entrada.marked_at = '2026-12-05 07:57:00';

SELECT ROW_COUNT() AS registros_corregidos;
SELECT id, worker_id, mark_type, mark_date, mark_time, marked_at
FROM attendance_marks
WHERE id IN (2161, 2244);

COMMIT;
