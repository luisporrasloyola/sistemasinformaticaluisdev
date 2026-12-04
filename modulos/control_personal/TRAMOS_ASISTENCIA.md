# Tramos en el dashboard y el reporte de asistencia

## Uso de la matriz

Una celda con parejas de marcaciones vinculadas muestra un botón con el icono de
tramos y su cantidad. Aparece también para una sola pareja y para un tramo abierto;
la cantidad indica tramos, no marcaciones ni días. El estado A/T/ASA/ATSA se mantiene
visible. Los eventos del calendario y las faltas administrativas conservan su prioridad.

El botón abre **Tramos de asistencia**, un modal de consulta independiente. Cada
tarjeta muestra entrada y salida con fecha `dd/mm/aaaa` y hora, lugares, estado
abierto/cerrado y minutos netos correspondientes a la fecha consultada. Un tramo
abierto no inventa una salida ni acredita tiempo futuro. Las tarjetas indican si
el tramo abarca otras fechas y no muestran advertencias por su duración.

El encabezado muestra **Total de horas en este día**, acumulado bruto y almuerzo
descontado. Usa el total diario del servidor: no suma los minutos ya redondeados
de cada tarjeta. Si hay tramos abiertos, advierte que solo incluye los cerrados.
Las tarjetas se organizan en tres columnas desde 1200 px, dos desde 768 px y una
en móviles; el modal tiene desplazamiento interno para mantener accesible el cierre.

Si un tramo cerrado atraviesa varias fechas, aparece en cada fecha a la que aporta
tiempo, identificado como continuidad. Esto no crea nuevas marcaciones. El neto
presentado es el de esa fecha, no la duración completa del tramo.

El botón y el estado tienen acciones distintas: el botón consulta los tramos; pulsar
la celda abre el detalle de asistencia y sus controles de corrección según permisos.
Una continuación abre para corrección su jornada de origen, selecciona la pareja
correspondiente y advierte que los cambios afectan todas las fechas atravesadas.
Las salidas que abarcan más de un día usan una fecha explícita para no reducirlas
accidentalmente a «día siguiente».

## Cálculo vigente confirmado

- Se unen los intervalos solapados para no duplicar tiempo.
- Los tramos cerrados se distribuyen por fecha real; no se cuentan las pausas entre ellos.
- De lunes a viernes, al acumular 8 h 30 min brutas en una fecha se descuenta
  una sola hora de almuerzo, aunque haya distintos horarios o reingresos.
- La base para extras es de 8 h 30 min netas de lunes a viernes y 5 h los sábados.
- Los sábados no se descuenta almuerzo. El tratamiento existente de domingos
  y las reglas especiales de feriados, DE y régimen 21×7 se conservan.
- Ejemplo: 9 h 02 min brutas de un martes → 8 h 02 min netas → sin extras.

El descuento se distribuye en los intervalos efectivos para clasificar las extras;
esa distribución contable no representa una marcación real de almuerzo.

## Recursos y seguridad del hosting compartido

- `dashboard_asistencia.php` reutiliza los datos calculados para continuidad y totales.
  No ejecuta una consulta por celda ni por icono.
- `attendance_segment_records_for_period()` consulta trabajadores en lotes de hasta
  400 y selecciona intervalos que cruzan el período, incluso si comenzaron antes.
- La matriz pagina 20 trabajadores. Solo las celdas renderizadas llevan el detalle
  necesario: ocho campos por pareja; se excluyen estados y horarios internos.
- Abrir el modal de consulta no usa `fetch`: lee los datos que ya están en la celda.
  Hay una sola instancia del modal para toda la matriz y las tarjetas se crean al abrirlo.
- La actualización de la matriz vuelve a enlazar los botones de las celdas nuevas
  sin duplicar manejadores en las que ya estaban inicializadas.
- PHP escapa el JSON de los atributos; JavaScript presenta los textos con
  `textContent`, sin interpretar nombres o lugares como HTML.
- La corrección mantiene las comprobaciones de rol, CSRF, trabajador, fechas,
  cierres y cronología del servidor. El modal de consulta no guarda datos.

## Archivos y verificación

- `modulos/control_personal/dashboard_asistencia.php`: permisos, consultas, estado,
  JSON reducido, botón y estructura única del modal.
- `includes/attendance_segment_time.php`: intervalos, almuerzo diario y parejas por fecha.
- `recursos/js/sistema.js`: apertura del modal, teclado, propagación de eventos y corrección.
- `recursos/css/sistema.css`: indicador compacto y foco visible del botón.
- `tests/attendance_phase7_end_to_end_test.php`: continuidad, totales, icono, tamaño
  del detalle y modal único, además de pantalla, PDF y Excel. Usa datos ficticios
  dentro de una transacción que se revierte.
- `tests/attendance_daily_lunch_test.php`: umbrales y extras, sin escrituras.
- `tests/attendance_report_pair_display_test.php`: fechas reales y continuidad.

Ejecutar con PHP CLI de XAMPP. Las pruebas de integración requieren la base local
con los esquemas de tramos instalados. No publicar los archivos temporales de pruebas.
