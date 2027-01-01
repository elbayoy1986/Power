-- =====================================================================
-- Power POS · ACTUALIZAR una instalación que ya está en uso a la versión actual
--
-- Úselo en lugar de instalar.sql cuando la base ya tiene sus tablas y sus datos.
--   * Sirve desde cualquier versión anterior: agrega solo lo que le falta a su base.
--   * No borra ni cambia sus datos: ventas, facturas, productos, usuarios y CAI quedan igual.
--   * Se puede ejecutar más de una vez: si se corta a medias, vuelva a importarlo.
--   * No crea datos de demostración (ni mesas, ni usuarios de prueba). Solo crea la
--     estación de cocina "Cocina" si su base no tiene ninguna.
--
-- Antes de importarlo, saque un respaldo: phpMyAdmin → su base → Exportar → Continuar.
-- Hostinger: phpMyAdmin → seleccione su base (u123…_…) → Importar → este archivo.
-- Servidor propio: mysql -u USUARIO -p NOMBRE_DE_LA_BASE < database/actualizar.sql
-- Mantenimiento: cada cambio futuro al esquema se agrega al final, siempre condicional.
-- =====================================================================
SET NAMES utf8mb4;

-- Comprobación: si esta consulta da error "Table ... empresa doesn't exist", eligió otra base
-- o la base está vacía (para una instalación nueva use instalar.sql). No se cambió nada.
SELECT COUNT(*) AS base_de_power_pos_encontrada FROM empresa;

-- ---------------------------------------------------------------------
-- Versión 2: turnos de caja con arqueo, compras a proveedores y costo de inventario
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS turnos_caja (
  id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id          INT UNSIGNED NOT NULL,
  usuario_id         INT UNSIGNED NOT NULL COMMENT 'Cajero responsable del efectivo',
  apertura           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  fondo_inicial      INT UNSIGNED NOT NULL COMMENT 'Efectivo con que abre (centavos)',
  cierre             DATETIME NULL,
  cerrado_por        INT UNSIGNED NULL,
  efectivo_esperado  INT NULL COMMENT 'fondo + ventas en efectivo + ingresos - retiros',
  efectivo_contado   INT NULL,
  diferencia         INT NULL COMMENT 'contado - esperado (negativo = faltante)',
  conteo             TEXT NULL COMMENT 'JSON de denominaciones contadas',
  notas              VARCHAR(255) NULL,
  estado             ENUM('ABIERTO','CERRADO') NOT NULL DEFAULT 'ABIERTO',
  -- Solo un turno ABIERTO por usuario: la columna vale 1 si está abierto y NULL si no (NULL no choca en UNIQUE)
  abierto            TINYINT GENERATED ALWAYS AS (CASE WHEN estado = 'ABIERTO' THEN 1 END) STORED,
  UNIQUE KEY uq_un_turno_abierto (usuario_id, abierto),
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (usuario_id)  REFERENCES usuarios(id),
  FOREIGN KEY (cerrado_por) REFERENCES usuarios(id),
  INDEX idx_turnos_tienda (tienda_id, apertura)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS caja_movimientos (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  turno_id    INT UNSIGNED NOT NULL,
  usuario_id  INT UNSIGNED NOT NULL,
  tipo        ENUM('INGRESO','RETIRO') NOT NULL COMMENT 'RETIRO = remesa a bóveda, pago menor...',
  monto       INT UNSIGNED NOT NULL,
  motivo      VARCHAR(150) NOT NULL,
  fecha       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (turno_id)   REFERENCES turnos_caja(id),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id)
) ENGINE=InnoDB;

-- Ventas: turno en que se cobraron
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'turno_id') = 0,
  'ALTER TABLE ventas ADD COLUMN turno_id INT UNSIGNED NULL COMMENT ''Turno de caja en que se cobró'' AFTER usuario_id, ADD FOREIGN KEY (turno_id) REFERENCES turnos_caja(id)',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
-- Ventas: parte cobrada en efectivo. Las ventas viejas en efectivo se marcan como todo efectivo,
-- solo la primera vez (si la columna ya existía no se toca nada)
SET @nuevo_monto_efectivo = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'monto_efectivo') = 0;
SET @paso = IF(@nuevo_monto_efectivo,
  'ALTER TABLE ventas ADD COLUMN monto_efectivo INT NOT NULL DEFAULT 0 COMMENT ''Parte del total cobrada en efectivo (arqueo)'' AFTER forma_pago',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF(@nuevo_monto_efectivo,
  'UPDATE ventas SET monto_efectivo = total WHERE forma_pago = ''EFECTIVO''',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;

-- Inventario: costo promedio
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventario' AND COLUMN_NAME = 'costo_promedio') = 0,
  'ALTER TABLE inventario ADD COLUMN costo_promedio INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''Costo unitario promedio ponderado SIN ISV (centavos)'' AFTER minimo',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
-- Kárdex: tipos de movimiento, costo, usuario y motivo
SET @paso = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventario_movimientos' AND COLUMN_NAME = 'tipo') <> 'enum(''VENTA'',''COMPRA'',''ENTRADA'',''AJUSTE'',''TRASLADO_SALIDA'',''TRASLADO_ENTRADA'',''MERMA'')',
  'ALTER TABLE inventario_movimientos MODIFY tipo ENUM(''VENTA'',''COMPRA'',''ENTRADA'',''AJUSTE'',''TRASLADO_SALIDA'',''TRASLADO_ENTRADA'',''MERMA'') NOT NULL',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventario_movimientos' AND COLUMN_NAME = 'costo_unitario') = 0,
  'ALTER TABLE inventario_movimientos ADD COLUMN costo_unitario INT UNSIGNED NULL COMMENT ''Costo sin ISV en compras y traslados'' AFTER referencia',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventario_movimientos' AND COLUMN_NAME = 'usuario_id') = 0,
  'ALTER TABLE inventario_movimientos ADD COLUMN usuario_id INT UNSIGNED NULL AFTER costo_unitario',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'inventario_movimientos' AND COLUMN_NAME = 'motivo') = 0,
  'ALTER TABLE inventario_movimientos ADD COLUMN motivo VARCHAR(150) NULL COMMENT ''Obligatorio en ajustes y mermas'' AFTER usuario_id',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;

CREATE TABLE IF NOT EXISTS proveedores (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rtn       CHAR(14) NULL UNIQUE,
  nombre    VARCHAR(150) NOT NULL,
  telefono  VARCHAR(30),
  email     VARCHAR(120),
  activo    TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS compras (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id         INT UNSIGNED NOT NULL,
  proveedor_id      INT UNSIGNED NOT NULL,
  usuario_id        INT UNSIGNED NOT NULL,
  numero_documento  VARCHAR(40) NOT NULL COMMENT 'No. de factura del proveedor',
  fecha_documento   DATE NOT NULL,
  estado            ENUM('BORRADOR','RECIBIDA','ANULADA') NOT NULL DEFAULT 'BORRADOR',
  subtotal          INT NOT NULL DEFAULT 0,
  isv               INT NOT NULL DEFAULT 0,
  total             INT NOT NULL DEFAULT 0,
  notas             VARCHAR(255),
  creada_en         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  recibida_en       DATETIME NULL,
  recibida_por      INT UNSIGNED NULL,
  UNIQUE KEY uq_doc_proveedor (proveedor_id, numero_documento) COMMENT 'Evita cargar dos veces la misma factura',
  FOREIGN KEY (tienda_id)    REFERENCES tiendas(id),
  FOREIGN KEY (proveedor_id) REFERENCES proveedores(id),
  FOREIGN KEY (usuario_id)   REFERENCES usuarios(id),
  FOREIGN KEY (recibida_por) REFERENCES usuarios(id),
  INDEX idx_compras_tienda_fecha (tienda_id, fecha_documento)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS compra_lineas (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  compra_id       INT UNSIGNED NOT NULL,
  producto_id     INT UNSIGNED NOT NULL,
  cantidad        DECIMAL(12,3) NOT NULL,
  costo_unitario  INT UNSIGNED NOT NULL COMMENT 'Sin ISV (centavos)',
  tipo_impuesto   ENUM('G15','G18','EXE') NOT NULL DEFAULT 'G15',
  subtotal        INT NOT NULL,
  isv             INT NOT NULL,
  FOREIGN KEY (compra_id)   REFERENCES compras(id) ON DELETE CASCADE,
  FOREIGN KEY (producto_id) REFERENCES productos(id),
  CONSTRAINT chk_compra_cantidad CHECK (cantidad > 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Versión 3: restaurante (mesas, meseros, comandas a cocina) y propina
-- ---------------------------------------------------------------------
-- Roles de mesero y cocina
SET @paso = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'rol') <> 'enum(''ADMIN'',''GERENTE'',''CAJERO'',''MESERO'',''COCINA'')',
  'ALTER TABLE usuarios MODIFY rol ENUM(''ADMIN'',''GERENTE'',''CAJERO'',''MESERO'',''COCINA'') NOT NULL DEFAULT ''CAJERO'' COMMENT ''MESERO = toma pedidos en mesa sin cobrar; COCINA = solo ve la pantalla de su estación''',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;

CREATE TABLE IF NOT EXISTS estaciones (
  id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre  VARCHAR(60) NOT NULL UNIQUE,
  orden   SMALLINT NOT NULL DEFAULT 0,
  activa  TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;
-- Todo va a "Cocina" hasta que configure otras estaciones (Bar, Postres...) en Mesas → Configurar salón y cocina
INSERT INTO estaciones (nombre, orden) SELECT 'Cocina', 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM estaciones);

-- Ruta de cocina por categoría y por producto
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categorias' AND COLUMN_NAME = 'estacion_id') = 0,
  'ALTER TABLE categorias ADD COLUMN estacion_id INT UNSIGNED NULL COMMENT ''Dónde se prepara; NULL = primera estación activa'', ADD FOREIGN KEY (estacion_id) REFERENCES estaciones(id)',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'productos' AND COLUMN_NAME = 'estacion_id') = 0,
  'ALTER TABLE productos ADD COLUMN estacion_id INT UNSIGNED NULL COMMENT ''NULL = la estación de su categoría'' AFTER controla_stock, ADD FOREIGN KEY (estacion_id) REFERENCES estaciones(id)',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;

CREATE TABLE IF NOT EXISTS zonas (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id  INT UNSIGNED NOT NULL,
  nombre     VARCHAR(60) NOT NULL COMMENT 'Salón, Terraza, VIP...',
  orden      SMALLINT NOT NULL DEFAULT 0,
  activa     TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_zona (tienda_id, nombre),
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mesas (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id  INT UNSIGNED NOT NULL,
  zona_id    INT UNSIGNED NOT NULL,
  nombre     VARCHAR(20) NOT NULL COMMENT 'Ej. 12, T3, Barra 1',
  capacidad  TINYINT UNSIGNED NOT NULL DEFAULT 4,
  orden      SMALLINT NOT NULL DEFAULT 0,
  activa     TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_mesa (tienda_id, nombre),
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id),
  FOREIGN KEY (zona_id)   REFERENCES zonas(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS cuentas (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id         INT UNSIGNED NOT NULL,
  mesa_id           INT UNSIGNED NOT NULL,
  mesero_id         INT UNSIGNED NOT NULL,
  comensales        TINYINT UNSIGNED NOT NULL DEFAULT 1,
  estado            ENUM('ABIERTA','POR_COBRAR','COBRADA','ANULADA') NOT NULL DEFAULT 'ABIERTA'
                    COMMENT 'POR_COBRAR = el cliente pidió la cuenta',
  abierta_en        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  cerrada_en        DATETIME NULL,
  cerrada_por       INT UNSIGNED NULL,
  motivo_anulacion  VARCHAR(150) NULL,
  -- Una sola cuenta activa por mesa: vale mesa_id mientras está activa y NULL después (NULL no choca en UNIQUE)
  mesa_activa       INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN estado IN ('ABIERTA','POR_COBRAR') THEN mesa_id END) STORED,
  UNIQUE KEY uq_mesa_activa (mesa_activa),
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (mesa_id)     REFERENCES mesas(id),
  FOREIGN KEY (mesero_id)   REFERENCES usuarios(id),
  FOREIGN KEY (cerrada_por) REFERENCES usuarios(id),
  INDEX idx_cuentas_tienda (tienda_id, estado)
) ENGINE=InnoDB;

-- Ventas: cuenta de mesa y propina (fuera del total facturado)
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'cuenta_id') = 0,
  'ALTER TABLE ventas ADD COLUMN cuenta_id BIGINT UNSIGNED NULL COMMENT ''Cuenta de mesa cobrada (NULL = venta de mostrador)'' AFTER turno_id, ADD FOREIGN KEY (cuenta_id) REFERENCES cuentas(id)',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'propina') = 0,
  'ALTER TABLE ventas ADD COLUMN propina INT NOT NULL DEFAULT 0 COMMENT ''Voluntaria: fuera del total facturado y de la base del ISV'' AFTER monto_efectivo',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ventas' AND COLUMN_NAME = 'propina_efectivo') = 0,
  'ALTER TABLE ventas ADD COLUMN propina_efectivo INT NOT NULL DEFAULT 0 COMMENT ''Parte de la propina recibida en efectivo (arqueo)'' AFTER propina',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;

CREATE TABLE IF NOT EXISTS cuenta_items (
  id                BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  cuenta_id         BIGINT UNSIGNED NOT NULL,
  ronda             SMALLINT UNSIGNED NOT NULL COMMENT '1 = primer envío a cocina, 2 = segundo...',
  tipo              ENUM('PRODUCTO','COMBO') NOT NULL,
  producto_id       INT UNSIGNED NULL,
  combo_id          INT UNSIGNED NULL,
  descripcion       VARCHAR(150) NOT NULL,
  opciones          VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'IDs de producto elegidos en el combo, separados por coma',
  detalle           VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Opciones del combo en texto',
  cantidad          SMALLINT UNSIGNED NOT NULL,
  nota              VARCHAR(150) NULL COMMENT 'Sin cebolla, término medio...',
  estado            ENUM('ACTIVO','ANULADO') NOT NULL DEFAULT 'ACTIVO',
  venta_id          BIGINT UNSIGNED NULL COMMENT 'Factura con que se cobró; permite dividir la cuenta',
  agregado_por      INT UNSIGNED NOT NULL,
  agregado_en       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  anulado_por       INT UNSIGNED NULL,
  anulado_en        DATETIME NULL,
  motivo_anulacion  VARCHAR(150) NULL,
  FOREIGN KEY (cuenta_id)    REFERENCES cuentas(id),
  FOREIGN KEY (producto_id)  REFERENCES productos(id),
  FOREIGN KEY (combo_id)     REFERENCES combos(id),
  FOREIGN KEY (venta_id)     REFERENCES ventas(id),
  FOREIGN KEY (agregado_por) REFERENCES usuarios(id),
  FOREIGN KEY (anulado_por)  REFERENCES usuarios(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS comandas (
  id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id     INT UNSIGNED NOT NULL,
  estacion_id   INT UNSIGNED NOT NULL,
  cuenta_id     BIGINT UNSIGNED NULL COMMENT 'Pedido de mesa',
  venta_id      BIGINT UNSIGNED NULL COMMENT 'Pedido de mostrador (caja rápida)',
  referencia    VARCHAR(60) NOT NULL COMMENT 'Mesa 5 / Mostrador 00000012',
  tipo          ENUM('PEDIDO','ANULACION') NOT NULL DEFAULT 'PEDIDO',
  estado        ENUM('EN_COCINA','LISTA','ENTREGADA') NOT NULL DEFAULT 'EN_COCINA',
  enviada_por   INT UNSIGNED NOT NULL,
  creada_en     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  lista_en      DATETIME NULL,
  entregada_en  DATETIME NULL,
  impresa_en    DATETIME NULL COMMENT 'La primera impresora que la toma la marca: nunca sale dos veces',
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (estacion_id) REFERENCES estaciones(id),
  FOREIGN KEY (cuenta_id)   REFERENCES cuentas(id),
  FOREIGN KEY (venta_id)    REFERENCES ventas(id),
  FOREIGN KEY (enviada_por) REFERENCES usuarios(id),
  INDEX idx_comandas_pantalla (tienda_id, estado, estacion_id, creada_en)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS comanda_items (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  comanda_id      BIGINT UNSIGNED NOT NULL,
  cuenta_item_id  BIGINT UNSIGNED NULL,
  cantidad        SMALLINT UNSIGNED NOT NULL,
  descripcion     VARCHAR(150) NOT NULL,
  detalle         VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Componentes del combo que prepara esta estación',
  nota            VARCHAR(150) NULL,
  listo           TINYINT(1) NOT NULL DEFAULT 0,
  anulado         TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Se anuló después de enviarlo: no se prepara',
  FOREIGN KEY (comanda_id)     REFERENCES comandas(id) ON DELETE CASCADE,
  FOREIGN KEY (cuenta_item_id) REFERENCES cuenta_items(id)
) ENGINE=InnoDB;

-- Estaciones: dónde se imprimen sus comandas (en la estación, en la caja o solo pantalla)
SET @paso = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'estaciones' AND COLUMN_NAME = 'impresion') = 0,
  'ALTER TABLE estaciones ADD COLUMN impresion ENUM(''ESTACION'',''CAJA'',''NINGUNA'') NOT NULL DEFAULT ''ESTACION'' COMMENT ''Dónde se imprimen sus comandas: equipo de la estación, impresora de la caja o solo pantalla'' AFTER orden',
  'DO 0');
PREPARE paso FROM @paso; EXECUTE paso; DEALLOCATE PREPARE paso;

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

SELECT 'Listo: Power POS quedó actualizado (caja, compras, mesas, cocina, impresión en caja, menú QR y notificaciones).' AS resultado;
