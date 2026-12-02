# Fase 6: reportes y correcciones por tramos

## Reportes

- El detalle diario muestra las parejas entrada/salida numeradas en el mismo orden. Una pareja abierta muestra la salida pendiente.
- Un tramo que cruza medianoche aparece en ambas fechas reales: la salida se identifica como «día siguiente» en la fecha de origen y la entrada como «día anterior» en la receptora. El tiempo trabajado se reparte entre los dos días.
- La celda «Horas trabajadas» conserva el acumulado diario; PDF y Excel usan las mismas parejas del reporte. La actividad reciente identifica a qué tramo pertenece cada marcación.
- Control de horas extras incluye fechas receptoras de trabajo nocturno en sus recuentos, sin duplicar trabajador ni día.

## Correcciones administrativas

- Cuando una jornada contiene varios tramos, el administrador selecciona la pareja que desea corregir. Se usan los identificadores originales de entrada y salida, no la primera marcación de la fecha.
- El horario y la asignación se toman de la pareja elegida. Las modificaciones de horario o proyecto se limitan a esa pareja. Una corrección que invierta o superponga intervalos se rechaza.
- La marcación administrativa de hoy permite registrar otra entrada después de cerrar un tramo. Una salida exige un tramo abierto.
- Si la corrección afecta una salida después de medianoche, se reabren y auditan los cierres de los dos meses afectados, inclusive cuando cambia el año.

## Verificación

`C:\xampp\php\php.exe tests\attendance_report_phase6_integration_test.php`

La prueba crea marcaciones ficticias, comprueba parejas alineadas y acumulados al cruzar diciembre/enero, detecta superposiciones y verifica la reapertura de ambos cierres. Todos los datos se revierten al finalizar.
