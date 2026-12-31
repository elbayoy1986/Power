-- Power POS · Cambio: dónde se imprimen las comandas de cada estación (en la estación, en la caja o solo pantalla)
-- Ejecútelo UNA vez en phpMyAdmin (pestaña SQL) sobre su base, ANTES de subir los archivos.
-- Se puede ejecutar más de una vez: si la columna ya existe, no hace nada. No borra ni cambia datos.
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'estaciones' AND COLUMN_NAME = 'impresion') = 0,
  'ALTER TABLE estaciones ADD COLUMN impresion ENUM(''ESTACION'',''CAJA'',''NINGUNA'') NOT NULL DEFAULT ''ESTACION'' COMMENT ''Dónde se imprimen sus comandas: equipo de la estación, impresora de la caja o solo pantalla'' AFTER orden',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SELECT id, nombre, impresion FROM estaciones;
