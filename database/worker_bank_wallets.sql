-- Ejecutar una vez después de worker_bank_accounts.sql.
ALTER TABLE worker_bank_accounts ADD COLUMN wallets_json TEXT NULL;
