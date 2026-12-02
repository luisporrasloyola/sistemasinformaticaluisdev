# Registro de tramos: fase 2

Estado: estructura, asociaciones y pruebas preparadas. La habilitación de reingresos en la pantalla y su guardado público corresponde a la fase 3. Esta fase no cambia los cálculos del reporte ni modifica endpoints de marcación.

## Estructura mínima y evidencia

Migración: `database/attendance_work_segments.sql`. Agrega dos tablas InnoDB, compatibles con MySQL/MariaDB:

- `attendance_work_segments`: entrada original como identificador del tramo, trabajador, fecha de trabajo original y salida opcional. Una entrada inicia un solo tramo y una salida no se reutiliza.
- `attendance_work_segment_marks`: asocia cada marcación original, una sola vez, al tramo y a su papel: `entry` (inicio), `movement` (llegada a otro lugar) o `exit` (salida).

Se usan identificadores originales; no se copian ni se editan fotografías, GPS, horario, cliente, observaciones o tiempos. Las claves foráneas impiden borrar por accidente una marcación vinculada. Una eliminación administrativa futura deberá tratar explícitamente sus asociaciones y auditoría, no eliminar evidencia por cascada.

Una salida cierra el tramo correspondiente. Una entrada posterior, incluso en el mismo lugar, puede iniciar otro tramo. Mientras existe un tramo abierto, una llegada a otro lugar es un movimiento del mismo tramo: no tiene salida propia, no reinicia el turno y no debe generar otro refrigerio.

Las salidas faltantes permanecen `NULL`: no se inventan horas. No se guardan aquí minutos trabajados, refrigerios, extras ni cortes a medianoche; se calcularán posteriormente a partir de las evidencias originales.

## Biblioteca preparada

`includes/attendance_work_segments.php`:

- `attendance_segments_schema_available`: verifica las dos tablas, sin crearlas desde solicitudes web.
- `attendance_segments_plan_legacy`: previsualiza asociaciones históricas sin escribir.
- `attendance_segments_attach`: asocia una marcación existente a inicio, movimiento o salida dentro de una transacción.
- `attendance_segments_import_legacy_day`: vincula explícitamente una fecha histórica clara; si hay ambigüedades no importa esa fecha.
- `attendance_segments_marks_between`: consulta asociaciones y evidencias por rango de fechas de trabajo originales, en una sola consulta.

Las operaciones de asociación bloquean el registro del trabajador con `FOR UPDATE`, son idempotentes y validan pertenencia, tipo de evento, orden cronológico y salida única. El registro normal no permite iniciar otro tramo mientras quede alguno abierto, incluso de la fecha anterior. La reconstrucción histórica puede conservar días antiguos incompletos como tales, sin relacionarlos arbitrariamente con otras fechas.

La variante histórica es exclusivamente para reconstrucción explícita; no usarla para el guardado en vivo. El llamador controla `commit/rollback`. Ante cualquier error debe revertir la transacción completa, incluyendo el guardado de la nueva marcación.

## Históricos y ejecución

Herramienta CLI: `tools/attendance_segments_legacy.php`. Exige trabajador y fechas, con un máximo de 366 días por ejecución. Sin `--apply` solo previsualiza y muestra contadores, sin nombres, DNI, fotos ni coordenadas.

```powershell
# Sustituir ID por el identificador real al ejecutar; no usar literalmente ID.
php tools/attendance_segments_legacy.php --worker=ID --from=2026-11-01 --to=2026-11-30
# Añadir --apply únicamente para guardar los vínculos revisados.
```

La importación es por fecha y transaccional. Repetirla no duplica vínculos. Ante asociaciones existentes incompatibles se detiene, sin cambiarlas ni reasignar las marcaciones. Las fechas ya importadas permanecen intactas. Una salida sin entrada, una entrada repetida en el mismo lugar sin salida o una secuencia desconocida requieren revisión; no se corrigen automáticamente.

No basta con que las horas sean próximas para unir fechas: se conserva `mark_date` histórico como agrupación. En los nocturnos legados la hora real `marked_at` puede corresponder al día siguiente y se conserva. El reparto contable por fecha calendario se implementará en la fase 4, sin cambiar esas evidencias.

La migración se aplicó en la base local. La previsualización local examinó 103 marcaciones: 65 posibles tramos (34 sin salida), 7 movimientos y ninguna secuencia ambigua detectada por estas reglas. Son contadores de esa revisión, no una garantía sobre nuevos registros ni sobre el hosting. **No se guardaron vínculos de históricos reales**: las dos tablas quedaron vacías después de revertir las pruebas. La sincronización inicial se coordinará con la activación del guardado en la fase 3, evitando un histórico parcialmente vinculado mientras los endpoints antiguos siguen activos.

En el hosting ejecutar una vez `database/attendance_work_segments.sql` antes de activar la integración de la fase 3. No son necesarias modificaciones destructivas de tablas existentes ni copiar archivos de fotos.

## Integración posterior

Al conectar el registro público en la fase 3:

1. Verificar la migración y usar una transacción para marcar y asociar; tomar el bloqueo del trabajador antes de comprobar el estado y guardar.
2. Mantener las validaciones de permisos, GPS, cámara, horario, régimen y cierre mensual. La biblioteca no reemplaza esos controles ni habilita retroactivamente la pantalla.
3. Resolver el tramo abierto usando sus vínculos y tratar los históricos incompletos explícitamente; no usar simplemente «existe alguna salida del día».
4. Registrar inicio, movimiento o cierre con una intención explícita del servicio. Una llegada a otro lugar no es un nuevo tramo independiente.
5. Integrar también las marcaciones administrativas y las correcciones. Las correcciones deben respetar secuencias, trabajador y auditoría; las asociaciones existentes incompatibles nunca se deben sobrescribir silenciosamente.
6. Consultar fechas contiguas para nocturnos. La lectura por `work_date` de esta fase no pretende ser todavía una consulta contable de minutos por fecha calendario.

## Pruebas

```powershell
C:\xampp\php\php.exe tests/attendance_work_segments_test.php
C:\xampp\php\php.exe tests/attendance_multisegment_phase1_test.php
```

La fase 2 crea trabajadores, lugares, horario, cliente, asignaciones y marcaciones completamente ficticios dentro de una transacción, y revierte todo al terminar, incluso ante error. Los campos de foto contienen rutas ficticias: no se crean archivos. Se comprueban:

- Dos tramos del mismo día y reingreso al mismo lugar.
- Movimiento dentro del tramo, salida única y reintentos idempotentes.
- Rechazo de dos tramos abiertos, eventos fuera de orden y asociaciones entre trabajadores distintos.
- Conservación de fotos/GPS/cliente/horario y de todos los campos de las marcaciones de prueba.
- Nocturno con fecha de trabajo original y hora real del día siguiente.
- Importación histórica idempotente, rechazo de huérfanos y conservación de días incompletos.
- Reversión de asociaciones y ausencia de trabajadores/marcaciones ficticias después del rollback.

Estas pruebas verifican persistencia y asociaciones. Las peticiones simultáneas HTTP, el uso de GPS/cámara en navegador y la integración completa con reportes se comprobarán en sus respectivas fases; no se presentan aquí como ya verificadas.
