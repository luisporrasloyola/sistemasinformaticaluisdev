-- Los registros anteriores permanecen sin rango; no se infieren fechas históricas.
ALTER TABLE attendance_hour_purchases ADD COLUMN purchase_end_date DATE NULL AFTER purchase_date;
CREATE INDEX idx_purchase_worker_range ON attendance_hour_purchases (worker_id, purchase_date, purchase_end_date);
