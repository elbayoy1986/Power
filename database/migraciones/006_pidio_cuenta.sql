-- Migración 006: marca de "Pidió la cuenta" para ver en Mesas quién está esperando pagar.
-- Para bases creadas antes de este cambio (las instalaciones nuevas ya la traen en schema.sql).
-- iniciar.bat / iniciar.sh la aplican solos; a mano:
--   mysql -u usuario -p --default-character-set=utf8mb4 power_pos < database/migraciones/006_pidio_cuenta.sql
--
-- Solo agrega una columna vacía: cuentas y ventas quedan iguales.
USE power_pos;
SET NAMES utf8mb4;

ALTER TABLE cuentas
  ADD COLUMN pidio_en DATETIME NULL COMMENT 'Cuándo pidió la cuenta; se borra si pide algo más' AFTER abierta_en;
