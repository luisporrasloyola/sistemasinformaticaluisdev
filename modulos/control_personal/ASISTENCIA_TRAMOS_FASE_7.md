# Fase 7: verificación integral local antes de publicar

## Datos ficticios y aislamiento

La prueba `tests/attendance_phase7_end_to_end_test.php` crea un trabajador, dos horarios, un lugar, un proyecto, tres parejas de marcaciones, una compra y un descuento de horas. Usa una transacción de la base local y la revierte incluso si alguna comprobación falla. No crea fotos ni modifica marcaciones reales. Requiere PHP CLI, la base local y las tablas de tramos instaladas.

## Comparación realizada

| Resultado | 30/11/2026 | 01/12/2026 |
| --- | ---: | ---: |
| Tramos visibles | 08:00–11:00; 15:00–18:00; 20:00–05:00 | 20:00–05:00, iniciado el día anterior |
| Tiempo neto del día | 10 h | 4 h, tras 1 h de refrigerio nocturno |
| Extra por acumulación | 1 h 30 min | 0 h |
| Saldo mensual | 1 h tras compra de 1 h y descuento de 30 min | 1 h, trasladada del mes anterior |

La prueba contrasta esos resultados en el cálculo diario y el libro mensual. Renderiza la pantalla de ambos meses, genera los dos PDF y los dos XLSX con el mismo trabajador ficticio, comprueba el contenido enviado al generador PDF y lee las celdas del Excel generado. También verifica que ambos archivos PDF sean válidos a nivel de cabecera y que los XLSX contengan XML legible. La comprobación visual del PDF en un lector queda como revisión manual si se cambia el diseño.

La prueba de fase 6 complementa este caso con un cruce de diciembre a enero: verifica que una corrección reabre y audita **ambos** cierres mensuales, y rechaza tramos superpuestos.

## Ejecución

```powershell
& 'C:\xampp\php\php.exe' tests/attendance_phase7_end_to_end_test.php
```

Antes de publicar, ejecutar también de forma secuencial las pruebas de asistencia de las fases 1 a 6 y las existentes de DE, ×2, 21×7 y exportación de horas compradas. Las pruebas de integración revierten sus datos ficticios. Se ejecutaron localmente y pasaron.

## Punto identificado que conserva revisión manual

La regla histórica del feriado que recibe trabajo de un turno iniciado el día anterior no define el crédito de feriado para esa fracción. La fase 5 mantiene el tiempo trabajado en la fecha real y señala el caso para revisión, sin crear un crédito automático. Esta fase no modifica esa regla.
