-- Ejecutar una vez antes de publicar la edición de depósitos en Gastos de personal.
-- El monto original de finance_personal_deposits se conserva; este importe se suma por día.
ALTER TABLE finance_personal_per_diem_edits
    ADD COLUMN deposit_adjustment DECIMAL(11,2) NOT NULL DEFAULT 0.00 AFTER honorarios;
