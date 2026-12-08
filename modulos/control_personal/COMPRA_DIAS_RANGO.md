# Compras por días y estado DC

Ejecutar `database/attendance_hour_purchase_ranges.sql` una sola vez antes de
publicar el cambio. Las compras anteriores conservan su cantidad y su fecha;
no se inventa un rango para ellas. Si se editan como días, el administrador
debe seleccionar inicio y fin.

- El rango incluye ambos extremos, todos los días calendario, y admite hasta
  366 días. El inicio debe pertenecer al mes abierto en el reporte; el fin puede
  pertenecer a otro mes.
- Cada día representa 510 minutos. El precio total es días × precio por día.
  Como en las compras anteriores, el importe y la deducción íntegros se aplican
  en la fecha de inicio; los días del rango no generan cargos adicionales.
- En la matriz, DC tiene prioridad visual sobre los estados de la celda. Las
  marcaciones y eventos subyacentes no se eliminan y los cálculos de asistencia
  conservan su comportamiento. Las compras históricas sin rango no generan DC.
- Al crear, editar o eliminar se comprueban los cierres de todos los meses
  afectados por el rango anterior y nuevo, además de la regla de saldo posterior.
- La matriz consulta rangos por lotes de hasta 400 trabajadores y solo expande
  los días que se cruzan con el intervalo visible.
