# Asistencia por tramos: reglas y aceptación, fase 1

## Cambio confirmado el 01/12/2026

Se conserva el descuento histórico de **hasta 60 minutos de almuerzo por turno con salida**, incluso si tiene varios tramos. No se configura una franja ni se descuenta otra hora por cada reingreso. El descuento se limita al tiempo efectivamente registrado; un turno de 26 minutos queda en 0 minutos netos. Las pausas entre tramos no se suman como trabajo. El reparto contable del descuento entre fechas se hace en la parte central de los intervalos del turno, sin atribuir a esa posición una hora real de almuerzo. Las reglas de franjas de R1 y sus ejemplos más abajo describen la decisión anterior y quedan reemplazadas por este cambio; la base diaria y las demás operaciones se mantienen.

Fecha de revisión: 30/11/2026. Alcance: especificación y comprobaciones con datos ficticios. Este documento no cambia la marcación ni los cálculos en producción.

Estado: **fase 1 cerrada**. El usuario confirmó configurar el refrigerio en la plantilla de horario y generar extras ordinarias únicamente al superar la base neta diaria. Esta aprobación resuelve R1 y R2; su implementación corresponde a fases posteriores.

## 1. Reglas confirmadas

| Concepto | Regla acordada |
|---|---|
| Jornada neta de lunes a viernes | 510 minutos: 8 h 30 min por fecha |
| Jornada neta del sábado | 300 minutos: 5 h por fecha |
| Jornada neta del domingo | 0 minutos por fecha |
| Nueva entrada después de salir | Permitida el mismo día, incluso en el mismo lugar |
| Alcanzar la jornada base | No bloquea nuevas entradas; puede haber horas extras |
| Operación del trabajador | Entrada y salida con los controles habituales, sin formularios adicionales de tramos ni refrigerio |
| Tiempo sin trabajar entre tramos | No se suma como trabajo |
| Refrigerio | Una hora por turno completo diurno o nocturno; no una hora por cada reingreso parcial |
| Configuración del refrigerio | En la plantilla de horario: aplica/no aplica, duración y franja; operación automática para el trabajador |
| Extras ordinarias | Únicamente después de superar la base neta diaria; las autorizaciones no generan otro saldo sobre los mismos minutos |
| Cruce de medianoche | El tiempo trabajado se reparte entre las fechas calendario reales |
| Reporte | Todas las parejas entrada/salida deben quedar visibles y alineadas por fecha, con su acumulado |
| Otras reglas | Conservar autorizaciones, DE, ×2, feriados, 21×7, saldos y controles; las incompatibilidades se resuelven expresamente |

Una salida cierra un tramo, no impide iniciar otro. Una nueva entrada real requiere que el tramo anterior esté cerrado. El cambio de lugar dentro de un tramo abierto debe seguir disponible y no genera por sí solo otra jornada ni otro refrigerio.

Se deben conservar las evidencias originales: hora real, trabajador, horario, lugar, cliente, régimen, GPS y foto. Los cortes a medianoche son segmentos de cálculo: no se deben inventar fotografías o marcaciones reales a las 00:00.

## 2. Vocabulario y cálculo

- **Marcación:** evento real de entrada, salida o llegada a otro lugar durante un tramo abierto.
- **Tramo:** intervalo real de trabajo entre una entrada y su salida; puede contener cambios de lugar.
- **Turno:** ocurrencia fechada del horario efectivo del trabajador; agrupa los tramos y movimientos que corresponden a ese horario. Si cruza medianoche continúa siendo una sola ocurrencia, aunque sus horas se repartan entre dos fechas. Su franja de refrigerio se aplica una sola vez, según R1.
- **Horas brutas por fecha:** suma de intervalos trabajados de esa fecha, excluyendo pausas. El mismo minuto no puede contarse dos veces.
- **Horas netas por fecha:** horas brutas menos el refrigerio que corresponda a esa fecha. Nunca negativas.
- **Extras ordinarias por fecha:** `max(0, minutos netos de la fecha − base de la fecha)`. Es el total ordinario antes de multiplicadores. No añadirle otra vez los componentes por entrada/salida; ver R2.

Calcular internamente en minutos enteros usando marcas con fecha, hora y zona horaria de la aplicación. La precisión y el redondeo de segundos deben compararse con los actuales; no redondear cada pequeño segmento de modo que se creen minutos.

## 3. Ejemplo del cliente: resultados obligatorios

Nombre ficticio de prueba: Trabajador Fase 1. No se crean trabajadores reales.

| Turno del ejemplo | Reparto bruto | Refrigerio confirmado por los resultados | Reparto neto |
|---|---|---|---|
| 25/11/2026 08:00–15:00 | 25/11: 7 h | 25/11: 1 h | 25/11: 6 h |
| 25/11/2026 19:00–26/11/2026 07:00 | 25/11: 5 h; 26/11: 7 h | 26/11: 1 h | 25/11: 5 h; 26/11: 6 h |
| 26/11/2026 08:00–15:00 | 26/11: 7 h | 26/11: 1 h | 26/11: 6 h |
| 26/11/2026 19:00–27/11/2026 07:00 | 26/11: 5 h; 27/11: 7 h | 27/11: 1 h | 26/11: 5 h; 27/11: 6 h |

| Fecha | Neto acumulado | Base | Exceso por acumulación sin multiplicadores |
|---|---|---|---|
| Miércoles 25/11 | 6 + 5 = 11 h | 8 h 30 min | **2 h 30 min** |
| Jueves 26/11 | 6 + 6 + 5 = 17 h | 8 h 30 min | **8 h 30 min** |
| Viernes 27/11, solo la madrugada aportada | 6 h | 8 h 30 min | 0 h; faltan 2 h 30 min |

Corrección aritmética del archivo del cliente: `11:00 − 08:30 = 02:30`, no 03:30.

El reparto del descuento nocturno a la segunda fecha se deduce de las cifras expresas del ejemplo (5 h antes de medianoche y 6 h después). Esto **no identifica una hora concreta de refrigerio**. Para las pruebas se usa una franja ficticia 01:00–02:00, y para la operación se usará la franja configurada en el horario correspondiente; no convertir esa hora de prueba en un valor global.

Otro ejemplo: 08:00–11:00 y 15:00–18:00 suman 6 h brutas; las cuatro horas de pausa se excluyen. Con refrigerio configurado 12:00–13:00, esa franja ya está fuera del trabajo registrado: quedan 6 h netas y 2 h 30 min restantes. No descontar otra hora. Véase R1.

## 4. Diferencias verificadas con el código actual

| Área | Comportamiento actual | Necesidad del nuevo flujo |
|---|---|---|
| Guardado y pantalla | Una salida del día bloquea nuevas entradas | Estado basado en el último tramo abierto/cerrado |
| Reporte diario | Reduce las marcaciones a primera entrada y última salida | Conservar parejas y sumar intervalos, excluyendo pausas |
| Refrigerio | Con una pareja entrada/salida descuenta hasta 60 min, aunque sea muy corta | Un descuento por turno completo; no por reingreso |
| Nocturno | La salida puede guardarse con la fecha de trabajo del inicio; depende del horario nocturno | Distinguir fecha original y reparto contable por fecha real |
| Extras de entrada | Con autorización, minutos anteriores a entrada programada | Conservar autorización y elegibilidad; el total ordinario requiere superar la base diaria |
| Extras de salida | Solo si supera 15 minutos; entonces incluye el tiempo desde la salida programada | Conservar la condición del componente de salida; no sumarlo al exceso diario como otro crédito |
| Tardanzas | Se calculan con horario y tolerancia efectivos | No considerar automáticamente cada reingreso como una nueva tardanza; especificar la referencia del turno |
| Canjes de descanso | Sábado 360 min; resto 510 min | Diferencia con base de trabajo de sábado 300 min: no modificar canjes sin acuerdo específico |
| Compras/descuentos por días y equivalencia visual | 1 día equivale a 510 min | No confundir esa unidad con la base del sábado; conservar salvo nueva instrucción |

Las tablas de horario locales tienen configuraciones diferentes y de prueba. No prueban que todo el sistema ya aplique la nueva base. La tabla de bases de esta especificación expresa la regla solicitada para el cálculo por acumulación.

## 5. Compatibilidad de extras y saldos

1. Calcular intervalos reales, reparto por fecha y refrigerio antes de los multiplicadores.
2. En días regulares calcular un único total ordinario por fecha conforme a R2. Conservar los controles de autorización, horario y tolerancia para la elegibilidad y el desglose de los componentes que ya existen.
3. No sumar extras por entrada/salida sobre ese total. Ningún minuto ordinario se acredita dos veces. El desglose debe explicar el mismo total, sin volver a generar horas por cada reingreso.
4. En DE, la regla existente acredita el neto trabajado completo como extras, en sustitución de los componentes ordinarios; no añadir además el exceso sobre la base. Actualmente se consolida para fechas anteriores a hoy.
5. El ×2 manual afecta las extras elegibles, nunca el neto trabajado ni el refrigerio. Aplicarlo una sola vez al resultado elegible del día.
6. El feriado tiene un mecanismo distinto: con marcaciones completas y duplicación habilitada acredita `2 × max(0, horario bruto − 60)` como componente de feriado y multiplica sus componentes de entrada/salida. Sin marcaciones existen créditos de calendario. No sustituirlo silenciosamente por la regla de domingo o la base ordinaria.
7. En 21×7 se conservan el ciclo A1…A21, M y D1…D7, así como permisos específicos de extras y ausencia de tardanza ordinaria. No reiniciar el ciclo por cada reingreso. Sus reglas especiales tienen precedencia sobre la fórmula ordinaria; adaptar únicamente la medición real por tramos y evitar duplicaciones.
8. El saldo sigue siendo `HEMP + extras − canjes − compras + descuentos`. Las programaciones futuras solo afectan al saldo cuando corresponde su fecha.
9. El informe mensual cerrado por ambas partes no puede cambiar indirectamente por una marcación del mes contiguo. El cruce de mes requiere revisar todas las fechas afectadas y el flujo existente de reapertura.

### R1. Resuelta: identificación y descuento del turno

El usuario aceptó definir en la **plantilla de horario** si corresponde refrigerio, su duración y su franja. Este es el criterio automático, sin pedir elecciones al trabajador ni inventar un mínimo de 6, 7 u 8 horas.

- Cada ocurrencia del horario lleva fechas reales, incluso si termina al día siguiente. Una misma ocurrencia comparte el refrigerio entre todos sus tramos, sin reiniciarlo por cambiar de lugar, salir/reingresar o pasar medianoche.
- La duración ordinaria del refrigerio es 60 minutos por turno completo. Su franja fechada permite saber qué minutos se descuentan y a qué fecha corresponden. La configuración debe ser válida y no contener franjas solapadas para el mismo turno.
- Para el descuento, un turno completo es el que cubre toda su franja de refrigerio. Si el trabajo registrado atraviesa toda la franja sin pausas registradas, descontar sus 60 minutos una vez.
- Si una salida/reingreso ya excluye parte o toda esa franja del trabajo bruto, descontar únicamente la parte de la franja que todavía figura dentro de los tramos trabajados. Así el refrigerio automático más el tiempo de pausa coincidente no elimina dos veces el mismo minuto.
- Un tramo parcial que no alcanza la franja no recibe un descuento completo. Si cubre solo parte de ella, únicamente esa intersección es deducible. Nunca producir minutos netos negativos.
- Las demás pausas fuera de la franja siguen excluidas del trabajo; no sirven para inventar otro descuento ni se convierten automáticamente en refrigerio.
- Un tramo sin salida permanece abierto. Su acumulado definitivo y el descuento correspondiente se consolidan al cerrar; no inventar una salida a las 00:00 ni al final del horario.
- Si el horario no lleva refrigerio, el descuento es cero. Para horarios antiguos sin franja, preparar su configuración antes de activar este flujo; no convertir un dato ausente en exención ni en una hora arbitraria. Esta preparación pertenece a la implementación, no requiere otra decisión del trabajador.
- Si hay varios horarios aplicables, usar la programación efectiva y el horario asociado a la entrada. No inferir dos turnos simultáneos ni duplicar el mismo trabajo. Las ventanas concretas se configurarán por horario en las fases de implementación.

Ejemplos ficticios de aceptación:

| Registro | Franja configurada | Bruto | Descuento adicional | Neto |
|---|---|---|---|---|
| 08:00–15:00 continuo | 12:00–13:00 | 7 h | 1 h | 6 h |
| 08:00–11:00 y 15:00–18:00 | 12:00–13:00 | 6 h | 0 h | 6 h |
| 08:00–12:30 y 13:00–15:00 | 12:00–13:00 | 6 h 30 min | 30 min | 6 h |
| 08:00–11:00 únicamente | 12:00–13:00 | 3 h | 0 h | 3 h |
| 19:00–07:00 continuo | 01:00–02:00 del día siguiente | 12 h | 1 h en la segunda fecha | 11 h |

### R2. Resuelta: prioridad de acumulación en días regulares

El usuario confirmó que primero se completa la base neta diaria para generar extras ordinarias. Ejemplo: con horario 08:00–17:30, entrada anticipada autorizada 07:30 y salida 14:30, el neto con refrigerio es 6 h; las extras ordinarias son **cero**, aunque antes se acreditaran 30 minutos autorizados de entrada.

- `extras ordinarias base = max(0, neto diario − base diaria)`.
- La base se consume una sola vez por trabajador/fecha, entre todos los tramos, horarios, lugares y clientes. La madrugada pertenece a su fecha real.
- Las autorizaciones conservan su información, permisos y operación; no anulan la condición de completar la base ni crean otro crédito sumable al total ordinario.
- Los minutos elegibles por entrada anticipada o salida tardía se usan para el desglose dentro del mismo total. Conservar las condiciones de cada componente; los minutos restantes corresponden a acumulación. La suma de los componentes ordinarios debe ser exactamente el total ordinario, nunca este total más entrada y salida.
- Al clasificar el exceso, consumir cronológicamente los minutos netos hasta completar la base; los posteriores constituyen el exceso. Un mismo minuto pertenece a un solo componente. El orden de clasificación será entrada anticipada autorizada, salida elegible y acumulación para los demás, sin solapamientos.
- Las condiciones de entrada/salida no bloquean el exceso por acumulación confirmado por el usuario: por ejemplo, superar la base en 10 minutos produce 10 minutos de acumulación aunque no se alcance el umbral del componente de salida.
- Un domingo regular tiene base cero; su trabajo neto es exceso ordinario. Un feriado, DE o régimen 21×7 conserva su tratamiento específico, sin sumar encima otra bolsa de exceso ordinario.
- Aplicar después el ×2 manual cuando proceda; nunca duplicar trabajo ni refrigerio. En los casos especiales conservar la precedencia y condiciones actuales de sus multiplicadores.

Este es un ajuste explícito a la condición de generación de extras ordinarias. Se mantiene el resto del sistema y sus operaciones; no prometer que los resultados de todos los históricos serán idénticos. Compararlos y preparar la activación sin recalcular saldos cerrados silenciosamente.

## 6. Pruebas y criterios de aceptación

Comprobación de fase 1: `C:\xampp\php\php.exe tests/attendance_multisegment_phase1_test.php`.

Esta comprobación usa intervalos ficticios y franjas de refrigerio de referencia. Verifica el ejemplo confirmado, descuentos sin duplicar pausas, acumulación, ausencia de extras antes de completar la base, reparto a medianoche y diferencias con funciones actuales. Los auxiliares de prueba son referencias de la especificación: no son el motor productivo. No prueban todavía el guardado, navegador, asignación automática del horario ni la integración futura. No conecta a la base de datos ni escribe archivos de marcación.

| Caso de aceptación para fases siguientes | Verificación |
|---|---|
| Primera salida y nueva entrada, mismo lugar | Permitida sin formulario adicional |
| Reingreso tras completar la base | Permitido; puede generar extras |
| Dos tramos con pausa | Solo sumar los intervalos, no primera entrada a última salida |
| Cambio de lugar con tramo abierto | Preservar movimiento sin crear turno/refrigerio adicional |
| Turno partido con varios reingresos | Aplicar la franja una sola vez, descontando solo su parte aún incluida en el trabajo según R1 |
| Ejemplo del cliente | 25/11: 11 h netas y 2 h 30 min extra; 26/11: 17 h y 8 h 30 min |
| Sábado y domingo regulares | Bases 300 y 0 min; no alterar automáticamente feriados ni regímenes especiales |
| Fin de mes/año | Repartir minutos y verificar cierres en ambas fechas |
| Entrada sin salida | No inventar cierre; conservar el estado pendiente |
| Doble clic o dos dispositivos | Impedir duplicados y dos tramos de trabajo simultáneos |
| Autorización y exceso diario coincidentes | Primero completar base; ningún minuto extra contado dos veces, conforme a R2 |
| DE y ×2 | DE reemplaza componentes ordinarios; ×2 no duplica trabajo ni refrigerio |
| Feriado y 21×7 | Comparación explícita con la lógica anterior y resolución de diferencias |
| Corrección administrativa | Modifica el tramo correcto, con auditoría; no reemplaza todo el día por una pareja |
| Históricos | Conservar evidencia; identificar y resolver cambios de cálculo antes de recalcular saldos |
| Pantalla/PDF/Excel/Control de horas extras | Mismas parejas, minutos y saldos |

No quedan decisiones P1/P2 pendientes: se sustituyen por R1/R2 con la confirmación del usuario. Las franjas concretas de cada horario se configuran al implementar; no son horarios globales deducidos de los ejemplos. Las fases siguientes implementarán y comprobarán estas reglas antes de activar el cambio.

## 7. Archivos revisados y puntos de integración

- `modulos/control_personal/control_asistencia.php` y `recursos/js/control_asistencia_marcacion.js`: botones, selección y estado de jornada.
- `servicios/control_personal/contexto_marcacion.php` y `registrar_marcacion.php`: estado, validaciones, hora del servidor y guardado.
- `includes/attendance_overnight.php`: jornada abierta del día anterior.
- `includes/attendance_report_data.php`: primera/última marca, horario efectivo, minutos, extras y libro histórico.
- `includes/attendance_report_daily.php`: una clasificación por trabajador/fecha; no contar cada tramo como un día trabajado.
- `includes/attendance_report_hours.php`: base de canjes y arrastre mensual.
- `includes/attendance_holiday_double.php`, `attendance_labor_cycle.php` y `attendance_extra_day_dates.php`: excepciones vigentes.
- `includes/attendance_report_closure.php`: bloqueo y reapertura.
- `servicios/control_personal/listar_marcaciones_recientes.php`: actualmente reconoce presencia de entrada/salida por fecha.
- `servicios/control_personal/registrar_marcacion_administrativa.php`: compatibilidad con varias parejas y auditoría.
- `modulos/control_personal/reporte_asistencias.php`, exportadores PDF/Excel y `control_horas_extras.php`: presentación y totales compartidos.

La implementación posterior debe mantener compatibilidad MySQL/MariaDB y el hosting compartido: consultas por rangos indexados, procesamiento agrupado y sin consultas por cada tramo cuando puedan resolverse en una sola lectura.
