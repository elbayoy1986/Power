-- Migración 004: mesas y cuentas en espera.
USE power_pos;
SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Mesas y cuentas en espera: se consume primero y se factura al final
-- ---------------------------------------------------------------------
CREATE TABLE mesas (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id  INT UNSIGNED NOT NULL,
  nombre     VARCHAR(40) NOT NULL,
  zona       VARCHAR(40) NOT NULL DEFAULT 'Salón',
  orden      SMALLINT NOT NULL DEFAULT 0,
  activa     TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_mesa_tienda (tienda_id, nombre),
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id)
) ENGINE=InnoDB;

CREATE TABLE cuentas (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id    INT UNSIGNED NOT NULL,
  mesa_id      INT UNSIGNED NULL COMMENT 'NULL = en espera sin mesa (para llevar)',
  nombre       VARCHAR(60) NULL COMMENT 'Cliente o referencia; distingue varias cuentas en una mesa',
  usuario_id   INT UNSIGNED NOT NULL COMMENT 'Quien la abrió',
  estado       ENUM('ABIERTA','COBRADA','CANCELADA') NOT NULL DEFAULT 'ABIERTA',
  abierta_en   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  cerrada_en   DATETIME NULL,
  cerrada_por  INT UNSIGNED NULL,
  venta_id     BIGINT UNSIGNED NULL COMMENT 'Factura con que se cobró',
  motivo       VARCHAR(150) NULL COMMENT 'Por qué se canceló',
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (mesa_id)     REFERENCES mesas(id),
  FOREIGN KEY (usuario_id)  REFERENCES usuarios(id),
  FOREIGN KEY (cerrada_por) REFERENCES usuarios(id),
  FOREIGN KEY (venta_id)    REFERENCES ventas(id),
  INDEX idx_cuentas_abiertas (tienda_id, estado)
) ENGINE=InnoDB;

CREATE TABLE cuenta_lineas (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_id        BIGINT UNSIGNED NOT NULL,
  tipo             ENUM('PRODUCTO','COMBO') NOT NULL,
  ref_id           INT UNSIGNED NOT NULL COMMENT 'producto o combo',
  categoria_id     INT UNSIGNED NOT NULL,
  descripcion      VARCHAR(255) NOT NULL,
  cantidad         SMALLINT UNSIGNED NOT NULL COMMENT '0 = retirada por completo',
  precio_unitario  INT NOT NULL COMMENT 'Precio al momento de pedir (con ISV y recargos)',
  tipo_impuesto    ENUM('G15','G18','EXE') NOT NULL,
  opciones         TEXT NULL COMMENT 'JSON con las opciones elegidas del combo',
  usuario_id       INT UNSIGNED NOT NULL COMMENT 'Quien tomó el pedido',
  pedida_en        DATETIME NOT NULL COMMENT 'Define qué promociones le aplican',
  FOREIGN KEY (cuenta_id)  REFERENCES cuentas(id),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
) ENGINE=InnoDB;

-- Lo que se quita de una cuenta ya guardada queda registrado: quién, qué, cuánto y por qué
CREATE TABLE cuenta_retiros (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_id    BIGINT UNSIGNED NOT NULL,
  descripcion  VARCHAR(255) NOT NULL,
  cantidad     SMALLINT UNSIGNED NOT NULL,
  monto        INT NOT NULL,
  motivo       VARCHAR(150) NOT NULL,
  usuario_id   INT UNSIGNED NOT NULL,
  fecha        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cuenta_id)  REFERENCES cuentas(id),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id),
  INDEX idx_retiros_fecha (fecha)
) ENGINE=InnoDB;

