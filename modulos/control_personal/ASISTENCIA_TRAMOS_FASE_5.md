# Fase 5: conciliación de horas y reglas existentes

## Cálculo diario con tramos configurados

El reporte usa la suma neta de los tramos cerrados por fecha real. La base ordinaria se aplica **una vez por trabajador y fecha**: 510 minutos de lunes a viernes, 300 los sábados y 0 los domingos. El exceso ordinario es `max(0, neto - base)`. Primero se consume cronológicamente la base; los minutos posteriores se clasifican, sin repetirlos, como entrada anticipada autorizada, salida elegible o acumulación. La salida conserva el umbral previo de más de 15 minutos después del horario. Una autorización de entrada no crea saldo si aún falta completar la base.

Para clasificar entrada y salida se usa el horario de cada tramo. Un reingreso no vuelve a generar tardanza; la primera entrada se compara con su horario. La última salida se elige por fecha y hora reales, no por la hora aislada, y se compara con su propio horario. Los componentes de entrada y salida se limitan a intervalos realmente trabajados: una pausa fuera del centro de trabajo no puede acreditarse como extra.

Las fechas de horarios `legacy`, sin franja de refrigerio confirmada, conservan el cálculo previo. No se recalculan saldos históricos de esas fechas por inferencia. La fase 4 muestra el aviso y permite configurar una franja o indicar que no aplica refrigerio. Los meses cerrados siguen protegidos frente a cambios de horario y a marcaciones que crucen el mes.

## Prioridad de excepciones

1. **DE:** sustituye las extras ordinarias por el tiempo neto trabajado de la fecha. Una madrugada procedente de un turno nocturno puede ser DE aunque sus marcaciones estén fechadas el día anterior.
2. **Feriado:** conserva el crédito especial histórico según horario y la configuración de duplicación. No se suma además el exceso ordinario. Los componentes de entrada/salida solo toman minutos efectivamente trabajados.
3. **21×7:** conserva el ciclo, la ausencia de tardanza ordinaria y los permisos separados de entrada/salida. No recibe automáticamente la nueva bolsa ordinaria por acumulación.
4. **×2 manual:** se aplica después de determinar la extra correspondiente a la fecha. Multiplica la extra, incluidos acumulación o DE, sin multiplicar horas trabajadas ni refrigerio. También admite fechas que solo recibieron un tramo nocturno cerrado.

Un **feriado que recibe horas desde la noche anterior**, tenga o no otras marcaciones ese día, queda señalado para revisión en pantalla, PDF y Excel. Las horas trabajadas se muestran en su fecha real. No se inventa automáticamente un crédito especial para la parte cruzada: la regla histórica vincula ese crédito a marcaciones del mismo día y no define cómo prorratearlo en este caso. Este punto requiere una decisión expresa antes de usar ese caso para liquidación.

## Saldos y diferencia del sábado

El libro mantiene `HEMP + extras - canjes - compras + descuentos`. La nueva categoría de acumulación entra en extras y, por esa vía, en el saldo vigente; no se agrega una segunda vez. Los canjes futuros mantienen la fecha de efecto existente.

La **base laboral del sábado es 5 horas** para determinar extras. El **canje de un sábado sigue descontando 6 horas**, como hoy figura en el libro, la pantalla, el PDF y el Excel. Son operaciones distintas. La diferencia de una hora queda identificada; no se cambió silenciosamente un canje ni saldos históricos.

## Comprobación

```text
C:\xampp\php\php.exe tests/attendance_segment_overtime_phase5_test.php
C:\xampp\php\php.exe tests/attendance_report_phase5_integration_test.php
```

Las pruebas cubren pausas, entrada autorizada antes de completar la base, umbral de salida, clasificación única de ventanas, sábado, domingo, el ejemplo del cliente (11 h y 17 h), HEMP, compra, descuento, canje del sábado, DE, ×2, feriado y 21×7. Las pruebas de integración crean marcas y horarios ficticios en una transacción y revierten todos los cambios. También se ejecutan las pruebas anteriores de fases 1 a 4 y las existentes de DE, ×2 y 21×7.

Esta fase concilia importes y saldos. La presentación de **todas las parejas de entrada y salida** en la tabla diaria es trabajo de la fase de interfaz siguiente; hoy se conserva la primera entrada y la última salida en sus columnas.
