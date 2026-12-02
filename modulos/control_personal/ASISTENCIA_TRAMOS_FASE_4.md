# Fase 4: acumulación de tramos y reparto por fecha

## Cálculo

`includes/attendance_segment_time.php` suma los intervalos cerrados de cada trabajador. Une intervalos solapados, excluye el tiempo entre una salida y el siguiente ingreso y corta cada tramo en la medianoche real. El corte funciona también en cambios de mes y año. Los minutos se calculan a partir de las marcas originales, sin insertar marcas ficticias a las 00:00. Los segundos sobrantes pasan a la fecha siguiente para que el total del tramo conserve todos sus minutos.

La franja de refrigerio se configura en **Control de personal → Plantillas de horarios**, por día de la semana. Una ocurrencia del turno usa una sola franja aunque haya varios reingresos. Solo se resta la intersección de esa franja con el trabajo efectivo; si la pausa ya la excluyó, no hay segundo descuento. Un horario puede indicar explícitamente **Sin refrigerio**.

El reporte individual utiliza estos minutos netos para **Horas trabajadas** y su total mensual cuando el horario tiene una franja configurada o indica que no aplica refrigerio. Un tramo iniciado en el último día del mes puede aportar tiempo al primer día del mes siguiente, aunque la marca de salida conserve la fecha de trabajo original.

## Compatibilidad y activación

Ejecutar una vez `database/attendance_schedule_break_policy.sql` después de las migraciones de fases 2 y 3. El cambio agrega `break_policy` a `attendance_schedule_days`; los horarios existentes quedan con valor `legacy`. Las pantallas y cálculos anteriores continúan funcionando antes de ejecutar esta migración.

Un horario `legacy` conserva el cálculo anterior para evitar cambiar importes históricos sin conocer la franja real. El reporte avisa cuando existen tramos en fechas con esta configuración pendiente, incluso si el tramo empezó el mes anterior. El administrador debe elegir la franja o **Sin refrigerio** para activar el cálculo por tramos de ese horario. Los reportes cerrados mantienen la protección actual contra cambios de horario; si un horario ya está ligado a un mes cerrado, use una nueva plantilla para las fechas futuras. Las vacaciones, descansos y días no laborables del calendario mantienen su prioridad actual.

Esta fase cambia la medición de **Horas trabajadas**. La conciliación de extras ordinarias, autorizaciones, feriados, ×2, DE, 21×7 y descuentos con la acumulación diaria corresponde a la fase siguiente. No utilizar el nuevo total de horas como liquidación definitiva hasta validar esa conciliación.

## Pruebas

```text
php tests/attendance_segment_time_phase4_test.php
php tests/attendance_report_segments_phase4_test.php
```

La primera prueba cubre pausas, refrigerio parcial, turno nocturno, cruce de año, segundos en la medianoche, solapamientos y horarios sin refrigerio. La segunda crea marcaciones ficticias en una transacción, verifica el reporte de diciembre y enero, el resumen diario, las excepciones del calendario y el aviso de refrigerio pendiente; revierte todo al terminar.
