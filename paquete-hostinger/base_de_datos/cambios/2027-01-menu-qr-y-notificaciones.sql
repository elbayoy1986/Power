-- Power POS · Cambio: menú QR en la mesa, fotos de productos y notificaciones al personal
-- Ejecútelo en phpMyAdmin (pestaña SQL) sobre su base ANTES de subir los archivos.
-- Se puede ejecutar más de una vez: lo que ya existe no se toca. No borra ni cambia datos.

-- Menú QR: código por mesa, pausa de pedidos por tienda y fotos de productos y combos
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mesas' AND COLUMN_NAME = 'qr_token') = 0,
  'ALTER TABLE mesas ADD COLUMN qr_token CHAR(24) NULL COMMENT ''Código secreto del QR de la mesa (se puede regenerar)'' AFTER orden, ADD UNIQUE KEY uq_mesa_qr (qr_token)',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tiendas' AND COLUMN_NAME = 'qr_pedidos') = 0,
  'ALTER TABLE tiendas ADD COLUMN qr_pedidos TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''Menú QR: 0 = pedidos en pausa (solo se ve el menú)'' AFTER codigo_establecimiento',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'productos' AND COLUMN_NAME = 'imagen') = 0,
  'ALTER TABLE productos ADD COLUMN imagen VARCHAR(80) NULL COMMENT ''Foto para el menú QR (archivo en public/fotos)'' AFTER estacion_id',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'combos' AND COLUMN_NAME = 'imagen') = 0,
  'ALTER TABLE combos ADD COLUMN imagen VARCHAR(80) NULL COMMENT ''Foto para el menú QR (archivo en public/fotos)'' AFTER tipo_impuesto',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;

-- ---------------------------------------------------------------------
-- Menú QR en la mesa y avisos al personal
-- ---------------------------------------------------------------------
-- Lo que piden los clientes desde el QR de la mesa: un pedido (el mesero lo confirma y sale a cocina),
-- llamar al mesero o pedir la cuenta
CREATE TABLE IF NOT EXISTS solicitudes_mesa (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id     INT UNSIGNED NOT NULL,
  mesa_id       INT UNSIGNED NOT NULL,
  tipo          ENUM('PEDIDO','MESERO','CUENTA') NOT NULL,
  estado        ENUM('PENDIENTE','ATENDIDA','RECHAZADA') NOT NULL DEFAULT 'PENDIENTE',
  items         TEXT NULL COMMENT 'Pedido del cliente en formato del carrito (JSON)',
  personas      TINYINT UNSIGNED NULL,
  nombre        VARCHAR(40) NULL COMMENT 'Nombre que dejó el cliente (opcional)',
  creada_en     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  atendida_por  INT UNSIGNED NULL,
  atendida_en   DATETIME NULL,
  cuenta_id     BIGINT UNSIGNED NULL COMMENT 'Cuenta a la que se pasó el pedido',
  ronda         SMALLINT UNSIGNED NULL,
  motivo        VARCHAR(150) NULL COMMENT 'Por qué se rechazó',
  FOREIGN KEY (tienda_id)    REFERENCES tiendas(id),
  FOREIGN KEY (mesa_id)      REFERENCES mesas(id),
  FOREIGN KEY (atendida_por) REFERENCES usuarios(id),
  FOREIGN KEY (cuenta_id)    REFERENCES cuentas(id),
  INDEX idx_solicitudes_pendientes (tienda_id, estado, creada_en),
  INDEX idx_solicitudes_mesa (mesa_id, estado)
) ENGINE=InnoDB;

-- Teléfonos y equipos que reciben notificaciones con la pantalla apagada (Web Push)
CREATE TABLE IF NOT EXISTS push_suscripciones (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id     INT UNSIGNED NOT NULL,
  tienda_id      INT UNSIGNED NULL COMMENT 'Tienda en la que trabajaba al activarlas',
  clave          CHAR(32) NOT NULL UNIQUE COMMENT 'Con ella el teléfono lee sus avisos aunque la sesión haya vencido',
  endpoint       VARCHAR(600) NOT NULL,
  endpoint_hash  CHAR(64) NOT NULL UNIQUE,
  p256dh         VARCHAR(120) NOT NULL,
  auth           VARCHAR(40) NOT NULL,
  agente         VARCHAR(150) NULL COMMENT 'Navegador del equipo, para reconocerlo',
  creada_en      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ultimo_envio   DATETIME NULL,
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Ajustes internos del sistema (por ejemplo, las claves de las notificaciones)
CREATE TABLE IF NOT EXISTS ajustes (
  clave  VARCHAR(60) PRIMARY KEY,
  valor  TEXT NOT NULL
) ENGINE=InnoDB;

SELECT 'Listo: menú QR y notificaciones instalados.' AS resultado;
