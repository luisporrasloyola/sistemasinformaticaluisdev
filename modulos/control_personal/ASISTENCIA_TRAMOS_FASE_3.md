# Fase 3: Control de asistencia por tramos

Revisión local: 30/11/2026.

## Alcance implementado

- Una salida cierra el tramo abierto; se puede marcar otra entrada el mismo día y en el mismo lugar.
- Una entrada mientras el tramo está abierto se admite como cambio de lugar solo si el lugar cambia.
- La salida exige un tramo abierto y conserva su lugar, horario y cliente actuales.
- El bloqueo del trabajador y la versión de las marcaciones evitan guardar dos veces una solicitud con el estado anterior.
- No se usa la jornada base para bloquear entradas posteriores.
- Cada marca conserva fotografía, GPS, horario, cliente y fecha de trabajo. Los tramos capturados ahora se identifican con `capture_mode='live'`.
- Los tramos nocturnos abiertos continúan visibles al día siguiente. Una salida histórica anterior no oculta un reingreso nocturno posterior.

## Instalación y pruebas

En cada instalación se ejecutan, en este orden y una sola vez, `database/attendance_work_segments.sql` y `database/attendance_work_segments_live.sql`. El entorno local tiene ambas migraciones; la instalación del hosting no se ha comprobado desde este repositorio.

Pruebas locales con datos ficticios y reversión de transacción:

```text
php tests/attendance_multisegment_phase1_test.php   # 48 verificaciones
php tests/attendance_work_segments_test.php          # 40 verificaciones
php tests/attendance_quick_marking_phase3_test.php    # 20 verificaciones
```

La prueba de fase 3 comprueba entrada, movimiento, salida, reingreso en el mismo lugar, nueva entrada después de superar la jornada base, solicitudes repetidas, salida sin tramo, conservación de vínculos y cierre nocturno. No crea archivos de fotografía.

## Límite antes de habilitar el flujo completo

`includes/attendance_report_data.php` todavía reduce las marcaciones de cada fecha a la primera entrada y la última salida. Por ejemplo, 08:00–11:00 y 15:00–18:00 se interpretarían como un intervalo continuo. La fase 4 debe leer y sumar los tramos, excluir las pausas y repartir el trabajo entre fechas antes de usar este flujo para reportes, extras o descuentos definitivos.
