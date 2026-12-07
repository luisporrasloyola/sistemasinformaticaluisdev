# Historial de cambios de Gastos de personal

## Instalación

Ejecutar `database/finance_personal_expense_audit.sql` en la base del hosting
antes de publicar los guardados y el historial. La tabla ya está instalada localmente.
No se actualizan importes ni se reconstruyen cambios anteriores a esta instalación.
El historial solo muestra modificaciones registradas desde su instalación; cuando
no hay eventos, indica que las próximas modificaciones aparecerán allí.

## Alcance

El icono de historial de cada fecha abre un modal de consulta con usuario, rol,
fecha/hora y comparación Antes/Después. Las ediciones individuales y masivas de
la ficha guardan cambios de viáticos manuales, honorarios, gastos adicionales,
sus motivos, observaciones, ajustes de depósitos y motivos de transferencias
vinculadas. Los depósitos modificados desde otro módulo y el saldo inicial mensual
no son ediciones de esa fila y no se auditan aquí.

## Integridad y recursos

- Las instantáneas se toman desde la base, no desde valores enviados por el navegador.
- El trabajador se bloquea dentro de la transacción del guardado; la auditoría y
  los gastos se confirman o revierten juntos. Guardados sin cambios no generan eventos.
- Las listas usan consultas por lote de hasta 400 fechas, sin lecturas por fila.
- No se consulta el historial al renderizar cada fila. Se carga al abrir el modal,
  de 20 eventos en 20, usando el índice `(worker_id, mark_date, id)` y cursor por ID.
- El endpoint exige acceso al módulo y limita Personal a su propio trabajador.
- Las respuestas no se almacenan en caché. El modal cancela solicitudes antiguas
  y muestra los valores con `textContent`, sin interpretar HTML de observaciones o nombres.
- La tabla conserva nombre y rol del actor tal como eran al modificar el registro.
  No se expone ninguna función de modificación o eliminación de eventos.

Prueba: `C:/xampp/php/php.exe tests/finanzas_gastos_historial_test.php`.
