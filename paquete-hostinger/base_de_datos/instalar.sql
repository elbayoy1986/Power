-- Power POS 3533525 · instalación nueva para Hostinger (phpMyAdmin > su base > Importar)
-- Incluye la estructura y los datos de demostración. Usuario: admin@power.hn / Power2026!

-- =====================================================================
-- Power POS · Comidas rápidas y restaurantes (mesas y cocina) + mini ERP multi-tienda
-- MySQL 8.0+ · utf8mb4 · Montos en CENTAVOS (INT) para evitar redondeos
-- =====================================================================
SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Organización
-- ---------------------------------------------------------------------
CREATE TABLE empresa (
  id               TINYINT UNSIGNED PRIMARY KEY DEFAULT 1,
  razon_social     VARCHAR(150) NOT NULL,
  nombre_comercial VARCHAR(150) NOT NULL,
  rtn              CHAR(14)     NOT NULL,
  direccion        VARCHAR(255) NOT NULL,
  telefono         VARCHAR(30),
  email            VARCHAR(120),
  CONSTRAINT chk_empresa_unica CHECK (id = 1)
) ENGINE=InnoDB;

CREATE TABLE tiendas (
  id                      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  codigo                  VARCHAR(10)  NOT NULL UNIQUE,
  nombre                  VARCHAR(100) NOT NULL,
  direccion               VARCHAR(255) NOT NULL,
  telefono                VARCHAR(30),
  codigo_establecimiento  CHAR(3)      NOT NULL COMMENT 'Código SAR del establecimiento (000)',
  qr_pedidos              TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'Menú QR: 0 = pedidos en pausa (solo se ve el menú)',
  activa                  TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE usuarios (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id      INT UNSIGNED NULL COMMENT 'NULL = acceso a todas las tiendas',
  nombre         VARCHAR(100) NOT NULL,
  email          VARCHAR(120) NOT NULL UNIQUE,
  password_hash  VARCHAR(255) NOT NULL,
  rol            ENUM('ADMIN','GERENTE','CAJERO','MESERO','COCINA') NOT NULL DEFAULT 'CAJERO'
                 COMMENT 'MESERO = toma pedidos en mesa sin cobrar; COCINA = solo ve la pantalla de su estación',
  activo         TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Estaciones de preparación (Cocina, Bar, Postres...). Cada una recibe sus
-- comandas en pantalla y/o impresora. Un producto va a la estación de su
-- categoría, salvo que el producto indique otra.
-- ---------------------------------------------------------------------
CREATE TABLE estaciones (
  id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre  VARCHAR(60) NOT NULL UNIQUE,
  orden   SMALLINT NOT NULL DEFAULT 0,
  impresion ENUM('ESTACION','CAJA','NINGUNA') NOT NULL DEFAULT 'ESTACION'
          COMMENT 'Dónde se imprimen sus comandas: equipo de la estación, impresora de la caja o solo pantalla',
  activa  TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Catálogo central (precio base) + precio por tienda (opcional)
-- ---------------------------------------------------------------------
CREATE TABLE categorias (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre      VARCHAR(80) NOT NULL,
  orden       SMALLINT NOT NULL DEFAULT 0,
  estacion_id INT UNSIGNED NULL COMMENT 'Dónde se prepara; NULL = primera estación activa',
  FOREIGN KEY (estacion_id) REFERENCES estaciones(id)
) ENGINE=InnoDB;

CREATE TABLE productos (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  categoria_id     INT UNSIGNED NOT NULL,
  sku              VARCHAR(30)  NOT NULL UNIQUE,
  nombre           VARCHAR(120) NOT NULL,
  precio_centavos  INT UNSIGNED NOT NULL COMMENT 'Precio de venta CON ISV',
  tipo_impuesto    ENUM('G15','G18','EXE') NOT NULL DEFAULT 'G15'
                   COMMENT 'G15 = ISV 15%, G18 = ISV 18% (bebidas alcohólicas), EXE = exento',
  vendible_solo    TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = solo como opción de combo',
  controla_stock   TINYINT(1) NOT NULL DEFAULT 1,
  estacion_id      INT UNSIGNED NULL COMMENT 'NULL = la estación de su categoría',
  imagen           VARCHAR(80) NULL COMMENT 'Foto para el menú QR (archivo en public/fotos)',
  activo           TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (categoria_id) REFERENCES categorias(id),
  FOREIGN KEY (estacion_id)  REFERENCES estaciones(id)
) ENGINE=InnoDB;

CREATE TABLE precios_tienda (
  tienda_id        INT UNSIGNED NOT NULL,
  producto_id      INT UNSIGNED NOT NULL,
  precio_centavos  INT UNSIGNED NOT NULL,
  PRIMARY KEY (tienda_id, producto_id),
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Combos: precio fijo + grupos de selección ("Elige tu bebida")
-- ---------------------------------------------------------------------
CREATE TABLE combos (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  categoria_id     INT UNSIGNED NOT NULL,
  nombre           VARCHAR(120) NOT NULL,
  descripcion      VARCHAR(255),
  precio_centavos  INT UNSIGNED NOT NULL COMMENT 'Precio CON ISV',
  tipo_impuesto    ENUM('G15','G18','EXE') NOT NULL DEFAULT 'G15',
  imagen           VARCHAR(80) NULL COMMENT 'Foto para el menú QR (archivo en public/fotos)',
  activo           TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (categoria_id) REFERENCES categorias(id)
) ENGINE=InnoDB;

CREATE TABLE combo_grupos (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  combo_id  INT UNSIGNED NOT NULL,
  nombre    VARCHAR(80)  NOT NULL,
  min_sel   TINYINT UNSIGNED NOT NULL DEFAULT 1,
  max_sel   TINYINT UNSIGNED NOT NULL DEFAULT 1,
  orden     SMALLINT NOT NULL DEFAULT 0,
  FOREIGN KEY (combo_id) REFERENCES combos(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE combo_opciones (
  id                INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  grupo_id          INT UNSIGNED NOT NULL,
  producto_id       INT UNSIGNED NOT NULL,
  recargo_centavos  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Ej. agrandar papas +L 15',
  por_defecto       TINYINT(1) NOT NULL DEFAULT 0,
  FOREIGN KEY (grupo_id)    REFERENCES combo_grupos(id) ON DELETE CASCADE,
  FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Promociones mix & match
-- ---------------------------------------------------------------------
CREATE TABLE promociones (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre           VARCHAR(120) NOT NULL,
  tipo             ENUM('MIX_PRECIO','NXM','PORCENTAJE','X_LLEVA_Y') NOT NULL,
  cantidad_n       TINYINT UNSIGNED NULL COMMENT 'MIX_PRECIO / NXM: cuántos lleva',
  cantidad_m       TINYINT UNSIGNED NULL COMMENT 'NXM: cuántos paga',
  precio_centavos  INT UNSIGNED NULL     COMMENT 'MIX_PRECIO: precio del grupo',
  porcentaje       DECIMAL(5,2) NULL     COMMENT 'PORCENTAJE / X_LLEVA_Y (100 = gratis)',
  prioridad        SMALLINT NOT NULL DEFAULT 100 COMMENT 'Menor = se evalúa primero',
  fecha_inicio     DATE NOT NULL,
  fecha_fin        DATE NOT NULL,
  dias_semana      VARCHAR(7) NOT NULL DEFAULT '1234567' COMMENT 'ISO: 1=lunes ... 7=domingo',
  hora_inicio      TIME NOT NULL DEFAULT '00:00:00',
  hora_fin         TIME NOT NULL DEFAULT '23:59:59',
  activa           TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE promocion_items (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  promocion_id  INT UNSIGNED NOT NULL,
  grupo         ENUM('A','B') NOT NULL DEFAULT 'A' COMMENT 'B = artículos premio en X_LLEVA_Y',
  producto_id   INT UNSIGNED NULL,
  combo_id      INT UNSIGNED NULL,
  categoria_id  INT UNSIGNED NULL,
  FOREIGN KEY (promocion_id) REFERENCES promociones(id) ON DELETE CASCADE,
  FOREIGN KEY (producto_id)  REFERENCES productos(id),
  FOREIGN KEY (combo_id)     REFERENCES combos(id),
  FOREIGN KEY (categoria_id) REFERENCES categorias(id)
) ENGINE=InnoDB;

CREATE TABLE promocion_tiendas (
  promocion_id INT UNSIGNED NOT NULL,
  tienda_id    INT UNSIGNED NOT NULL,
  PRIMARY KEY (promocion_id, tienda_id),
  FOREIGN KEY (promocion_id) REFERENCES promociones(id) ON DELETE CASCADE,
  FOREIGN KEY (tienda_id)    REFERENCES tiendas(id)
) ENGINE=InnoDB COMMENT='Sin filas = aplica a todas las tiendas';

-- ---------------------------------------------------------------------
-- Descuentos de ley (Honduras) — PARAMETRIZABLES, validar con asesor legal
-- ---------------------------------------------------------------------
CREATE TABLE descuentos_legales (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  codigo              VARCHAR(20)  NOT NULL UNIQUE,
  nombre              VARCHAR(100) NOT NULL,
  porcentaje          DECIMAL(5,2) NOT NULL,
  tope_centavos       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = sin tope de consumo',
  edad_minima         TINYINT UNSIGNED NULL,
  acumulable_promos   TINYINT(1) NOT NULL DEFAULT 0 COMMENT '0 = se otorga el mayor beneficio',
  exento_isv          TINYINT(1) NOT NULL DEFAULT 0,
  requiere_documento  TINYINT(1) NOT NULL DEFAULT 1,
  base_legal          VARCHAR(255),
  activo              TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Facturación SAR: CAI por establecimiento + punto de emisión
-- Número de factura: EEE-PPP-TT-NNNNNNNN  (ej. 001-001-01-00000001)
-- ---------------------------------------------------------------------
CREATE TABLE cai (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id           INT UNSIGNED NOT NULL,
  cai                 CHAR(37) NOT NULL UNIQUE COMMENT 'XXXXXX-XXXXXX-XXXXXX-XXXXXX-XXXXXX-XX',
  punto_emision       CHAR(3)  NOT NULL DEFAULT '001',
  tipo_documento      CHAR(2)  NOT NULL DEFAULT '01' COMMENT '01 = factura',
  rango_inicial       INT UNSIGNED NOT NULL,
  rango_final         INT UNSIGNED NOT NULL,
  correlativo_actual  INT UNSIGNED NOT NULL COMMENT 'Último número emitido (inicia en rango_inicial - 1)',
  fecha_limite        DATE NOT NULL COMMENT 'Fecha límite de emisión',
  activo              TINYINT(1) NOT NULL DEFAULT 1,
  creado_en           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id),
  CONSTRAINT chk_rango CHECK (rango_final >= rango_inicial),
  INDEX idx_cai_tienda (tienda_id, activo, fecha_limite)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Caja: turnos (apertura / cierre con arqueo) y movimientos de efectivo
-- ---------------------------------------------------------------------
CREATE TABLE turnos_caja (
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

CREATE TABLE caja_movimientos (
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

-- ---------------------------------------------------------------------
-- Restaurante: salón por zonas, mesas y cuentas abiertas por mesa
-- ---------------------------------------------------------------------
CREATE TABLE zonas (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id  INT UNSIGNED NOT NULL,
  nombre     VARCHAR(60) NOT NULL COMMENT 'Salón, Terraza, VIP...',
  orden      SMALLINT NOT NULL DEFAULT 0,
  activa     TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_zona (tienda_id, nombre),
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id)
) ENGINE=InnoDB;

CREATE TABLE mesas (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id  INT UNSIGNED NOT NULL,
  zona_id    INT UNSIGNED NOT NULL,
  nombre     VARCHAR(20) NOT NULL COMMENT 'Ej. 12, T3, Barra 1',
  capacidad  TINYINT UNSIGNED NOT NULL DEFAULT 4,
  orden      SMALLINT NOT NULL DEFAULT 0,
  qr_token   CHAR(24) NULL COMMENT 'Código secreto del QR de la mesa (se puede regenerar)',
  activa     TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_mesa (tienda_id, nombre),
  UNIQUE KEY uq_mesa_qr (qr_token),
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id),
  FOREIGN KEY (zona_id)   REFERENCES zonas(id)
) ENGINE=InnoDB;

CREATE TABLE cuentas (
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

-- ---------------------------------------------------------------------
-- Ventas / facturas (snapshot inmutable de lo emitido)
-- ---------------------------------------------------------------------
CREATE TABLE ventas (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id               INT UNSIGNED NOT NULL,
  usuario_id              INT UNSIGNED NOT NULL,
  turno_id                INT UNSIGNED NULL COMMENT 'Turno de caja en que se cobró',
  cuenta_id               BIGINT UNSIGNED NULL COMMENT 'Cuenta de mesa cobrada (NULL = venta de mostrador)',
  cai_id                  INT UNSIGNED NOT NULL,
  cai                     CHAR(37) NOT NULL,
  numero_factura          CHAR(19) NOT NULL UNIQUE,
  rango_autorizado        VARCHAR(45) NOT NULL,
  fecha_limite_emision    DATE NOT NULL,
  fecha                   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  cliente_rtn             CHAR(14) NULL,
  cliente_nombre          VARCHAR(150) NOT NULL DEFAULT 'CONSUMIDOR FINAL',
  descuento_legal_id      INT UNSIGNED NULL,
  beneficiario_nombre     VARCHAR(150) NULL,
  beneficiario_documento  VARCHAR(30)  NULL COMMENT 'DNI / carné adulto mayor',
  subtotal                INT NOT NULL,
  descuento_promos        INT NOT NULL DEFAULT 0,
  descuento_legal         INT NOT NULL DEFAULT 0,
  importe_exonerado       INT NOT NULL DEFAULT 0,
  importe_exento          INT NOT NULL DEFAULT 0,
  importe_gravado_15      INT NOT NULL DEFAULT 0,
  importe_gravado_18      INT NOT NULL DEFAULT 0,
  isv_15                  INT NOT NULL DEFAULT 0,
  isv_18                  INT NOT NULL DEFAULT 0,
  total                   INT NOT NULL,
  total_letras            VARCHAR(255) NOT NULL,
  forma_pago              ENUM('EFECTIVO','TARJETA','TRANSFERENCIA','MIXTO') NOT NULL DEFAULT 'EFECTIVO',
  monto_efectivo          INT NOT NULL DEFAULT 0 COMMENT 'Parte del total cobrada en efectivo (arqueo)',
  propina                 INT NOT NULL DEFAULT 0 COMMENT 'Voluntaria: fuera del total facturado y de la base del ISV',
  propina_efectivo        INT NOT NULL DEFAULT 0 COMMENT 'Parte de la propina recibida en efectivo (arqueo)',
  estado                  ENUM('EMITIDA','ANULADA') NOT NULL DEFAULT 'EMITIDA',
  FOREIGN KEY (tienda_id)          REFERENCES tiendas(id),
  FOREIGN KEY (usuario_id)         REFERENCES usuarios(id),
  FOREIGN KEY (turno_id)           REFERENCES turnos_caja(id),
  FOREIGN KEY (cuenta_id)          REFERENCES cuentas(id),
  FOREIGN KEY (cai_id)             REFERENCES cai(id),
  FOREIGN KEY (descuento_legal_id) REFERENCES descuentos_legales(id),
  INDEX idx_ventas_tienda_fecha (tienda_id, fecha)
) ENGINE=InnoDB;

CREATE TABLE venta_lineas (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_id         BIGINT UNSIGNED NOT NULL,
  tipo             ENUM('PRODUCTO','COMBO') NOT NULL,
  producto_id      INT UNSIGNED NULL,
  combo_id         INT UNSIGNED NULL,
  descripcion      VARCHAR(255) NOT NULL,
  cantidad         SMALLINT UNSIGNED NOT NULL,
  precio_unitario  INT NOT NULL,
  descuento_promo  INT NOT NULL DEFAULT 0,
  descuento_legal  INT NOT NULL DEFAULT 0,
  tipo_impuesto    ENUM('G15','G18','EXE') NOT NULL,
  total            INT NOT NULL,
  FOREIGN KEY (venta_id) REFERENCES ventas(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE venta_linea_opciones (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  venta_linea_id  BIGINT UNSIGNED NOT NULL,
  producto_id     INT UNSIGNED NOT NULL,
  descripcion     VARCHAR(150) NOT NULL,
  recargo         INT NOT NULL DEFAULT 0,
  FOREIGN KEY (venta_linea_id) REFERENCES venta_lineas(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Pedidos de mesa y comandas a cocina
--   cuenta_items: lo que se pidió en la mesa, ronda por ronda (snapshot del nombre)
--   comandas:     lo que recibe cada estación; un combo se reparte entre estaciones
--                 (la hamburguesa a Cocina, el refresco a Bar)
-- ---------------------------------------------------------------------
CREATE TABLE cuenta_items (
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

CREATE TABLE comandas (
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

CREATE TABLE comanda_items (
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

-- ---------------------------------------------------------------------
-- Mini ERP: inventario por tienda
-- ---------------------------------------------------------------------
CREATE TABLE inventario (
  tienda_id    INT UNSIGNED NOT NULL,
  producto_id  INT UNSIGNED NOT NULL,
  existencia   DECIMAL(12,3) NOT NULL DEFAULT 0,
  minimo       DECIMAL(12,3) NOT NULL DEFAULT 0,
  costo_promedio INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Costo unitario promedio ponderado SIN ISV (centavos)',
  PRIMARY KEY (tienda_id, producto_id),
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB;

CREATE TABLE inventario_movimientos (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id    INT UNSIGNED NOT NULL,
  producto_id  INT UNSIGNED NOT NULL,
  tipo         ENUM('VENTA','COMPRA','ENTRADA','AJUSTE','TRASLADO_SALIDA','TRASLADO_ENTRADA','MERMA') NOT NULL,
  cantidad     DECIMAL(12,3) NOT NULL COMMENT 'Negativo = salida',
  referencia   VARCHAR(60),
  costo_unitario INT UNSIGNED NULL COMMENT 'Costo sin ISV en compras y traslados',
  usuario_id   INT UNSIGNED NULL,
  motivo       VARCHAR(150) NULL COMMENT 'Obligatorio en ajustes y mermas',
  fecha        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (producto_id) REFERENCES productos(id),
  INDEX idx_mov_tienda_fecha (tienda_id, fecha)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Compras a proveedores (entran al inventario al RECIBIR)
-- ---------------------------------------------------------------------
CREATE TABLE proveedores (
  id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  rtn       CHAR(14) NULL UNIQUE,
  nombre    VARCHAR(150) NOT NULL,
  telefono  VARCHAR(30),
  email     VARCHAR(120),
  activo    TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE compras (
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

CREATE TABLE compra_lineas (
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
-- Menú QR en la mesa y avisos al personal
-- ---------------------------------------------------------------------
-- Lo que piden los clientes desde el QR de la mesa: un pedido (el mesero lo confirma y sale a cocina),
-- llamar al mesero o pedir la cuenta
CREATE TABLE solicitudes_mesa (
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
CREATE TABLE push_suscripciones (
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
CREATE TABLE ajustes (
  clave  VARCHAR(60) PRIMARY KEY,
  valor  TEXT NOT NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Vistas para el tablero central (ERP)
-- ---------------------------------------------------------------------
CREATE OR REPLACE VIEW v_ventas_diarias AS
SELECT v.tienda_id, t.nombre AS tienda, DATE(v.fecha) AS dia,
       COUNT(*) AS facturas, SUM(v.total) AS total, AVG(v.total) AS ticket_promedio,
       SUM(v.descuento_promos) AS descuento_promos, SUM(v.descuento_legal) AS descuento_legal,
       SUM(v.isv_15 + v.isv_18) AS isv
FROM ventas v JOIN tiendas t ON t.id = v.tienda_id
WHERE v.estado = 'EMITIDA'
GROUP BY v.tienda_id, t.nombre, DATE(v.fecha);

CREATE OR REPLACE VIEW v_estado_cai AS
SELECT c.id, t.nombre AS tienda, c.cai, c.punto_emision, c.fecha_limite,
       c.rango_final - c.correlativo_actual AS disponibles,
       DATEDIFF(c.fecha_limite, CURDATE()) AS dias_restantes
FROM cai c JOIN tiendas t ON t.id = c.tienda_id
WHERE c.activo = 1;

-- Datos de demostración. Usuario: admin@power.hn / Power2026!  (cámbielo en producción)
SET NAMES utf8mb4;

INSERT INTO empresa (id, razon_social, nombre_comercial, rtn, direccion, telefono, email) VALUES
(1, 'Inversiones Power S. de R.L.', 'Power Burgers', '08019999999999',
 'Blvd. Morazán, Tegucigalpa, Honduras', '+504 2222-0000', 'facturacion@power.hn');

INSERT INTO tiendas (codigo, nombre, direccion, telefono, codigo_establecimiento) VALUES
('TGU-01', 'Power Morazán',      'Blvd. Morazán, Tegucigalpa',         '+504 2222-0001', '001'),
('SPS-01', 'Power Circunvalación','Av. Circunvalación, San Pedro Sula', '+504 2550-0001', '002'),
('CEI-01', 'Power La Ceiba',     'Av. San Isidro, La Ceiba',           '+504 2440-0001', '003');

INSERT INTO usuarios (tienda_id, nombre, email, password_hash, rol) VALUES
(NULL, 'Administrador', 'admin@power.hn', '$2y$10$av9mu7uADXyy211p7zApduHwsmQuENH8Ep1gdEvQ7uwhyr363B99i', 'ADMIN'),
(1,    'Cajero Morazán', 'caja1@power.hn', '$2y$10$av9mu7uADXyy211p7zApduHwsmQuENH8Ep1gdEvQ7uwhyr363B99i', 'CAJERO'),
(1,    'Ana (mesera)',   'mesero1@power.hn', '$2y$10$av9mu7uADXyy211p7zApduHwsmQuENH8Ep1gdEvQ7uwhyr363B99i', 'MESERO'),
(1,    'Luis (mesero)',  'mesero2@power.hn', '$2y$10$av9mu7uADXyy211p7zApduHwsmQuENH8Ep1gdEvQ7uwhyr363B99i', 'MESERO'),
(1,    'Cocina Morazán', 'cocina1@power.hn', '$2y$10$av9mu7uADXyy211p7zApduHwsmQuENH8Ep1gdEvQ7uwhyr363B99i', 'COCINA');

-- Estaciones de preparación: cada categoría manda sus comandas a una
INSERT INTO estaciones (id, nombre, orden) VALUES (1, 'Cocina', 1), (2, 'Bar', 2);

INSERT INTO categorias (id, nombre, orden, estacion_id) VALUES
(1, 'Combos', 1, 1), (2, 'Hamburguesas', 2, 1), (3, 'Pollo', 3, 1), (4, 'Acompañantes', 4, 1),
(5, 'Bebidas', 5, 2), (6, 'Postres', 6, 1), (7, 'Cervezas', 7, 2);

INSERT INTO productos (id, categoria_id, sku, nombre, precio_centavos, tipo_impuesto, vendible_solo) VALUES
(1,  2, 'HAM-CLA', 'Hamburguesa Clásica',     12000, 'G15', 1),
(2,  2, 'HAM-DOB', 'Hamburguesa Doble',       16500, 'G15', 1),
(3,  2, 'HAM-POL', 'Hamburguesa de Pollo',    13000, 'G15', 1),
(4,  3, 'POL-2PZ', 'Pollo Frito 2 piezas',    13500, 'G15', 1),
(5,  3, 'ALI-6',   'Alitas BBQ (6)',          15000, 'G15', 1),
(6,  4, 'PAP-MED', 'Papas Medianas',           4500, 'G15', 1),
(7,  4, 'PAP-GRA', 'Papas Grandes',            6000, 'G15', 1),
(8,  4, 'ARO-CEB', 'Aros de Cebolla',          5500, 'G15', 1),
(9,  5, 'REF-MED', 'Refresco Mediano',         3500, 'G15', 1),
(10, 5, 'REF-GRA', 'Refresco Grande',          4500, 'G15', 1),
(11, 5, 'AGU-500', 'Agua 500 ml',              2500, 'G15', 1),
(12, 6, 'HEL-VAI', 'Helado de Vainilla',       3000, 'G15', 1),
(13, 6, 'PIE-MAN', 'Pie de Manzana',           3500, 'G15', 1),
(14, 7, 'CER-NAC', 'Cerveza Nacional',         5500, 'G18', 1);

INSERT INTO combos (id, categoria_id, nombre, descripcion, precio_centavos, tipo_impuesto) VALUES
(1, 1, 'Combo Clásico', 'Hamburguesa + papas + refresco', 17500, 'G15'),
(2, 1, 'Combo Pollo',   '2 piezas + acompañante + refresco', 18500, 'G15'),
(3, 1, 'Combo Pareja',  '2 hamburguesas + 2 papas + 2 refrescos', 32900, 'G15');

INSERT INTO combo_grupos (id, combo_id, nombre, min_sel, max_sel, orden) VALUES
(1, 1, 'Hamburguesa',  1, 1, 1), (2, 1, 'Acompañante', 1, 1, 2), (3, 1, 'Bebida', 1, 1, 3),
(4, 2, 'Acompañante',  1, 1, 1), (5, 2, 'Bebida', 1, 1, 2),
(6, 3, 'Hamburguesas', 2, 2, 1), (7, 3, 'Acompañantes', 2, 2, 2), (8, 3, 'Bebidas', 2, 2, 3);

INSERT INTO combo_opciones (grupo_id, producto_id, recargo_centavos, por_defecto) VALUES
(1, 1, 0, 1), (1, 3, 0, 0), (1, 2, 3500, 0),
(2, 6, 0, 1), (2, 7, 1500, 0), (2, 8, 1500, 0),
(3, 9, 0, 1), (3, 10, 1000, 0), (3, 11, 0, 0),
(4, 6, 0, 1), (4, 8, 1000, 0),
(5, 9, 0, 1), (5, 10, 1000, 0),
(6, 1, 0, 1), (6, 3, 0, 0),
(7, 6, 0, 1), (7, 7, 1500, 0),
(8, 9, 0, 1), (8, 10, 1000, 0);

-- Promociones mix & match de ejemplo
INSERT INTO promociones (id, nombre, tipo, cantidad_n, cantidad_m, precio_centavos, porcentaje, prioridad, fecha_inicio, fecha_fin, dias_semana) VALUES
(1, '2 hamburguesas (cualquiera) por L 199', 'MIX_PRECIO', 2, NULL, 19900, NULL, 10, '2026-01-01', '2026-12-31', '1234567'),
(2, 'Martes 2x1 en postres',                 'NXM',        2, 1,    NULL,  NULL, 20, '2026-01-01', '2026-12-31', '2'),
(3, 'Combo + postre al 50%',                 'X_LLEVA_Y',  NULL, NULL, NULL, 50.00, 30, '2026-01-01', '2026-12-31', '1234567');

INSERT INTO promocion_items (promocion_id, grupo, producto_id, combo_id, categoria_id) VALUES
(1, 'A', NULL, NULL, 2),       -- cualquier producto de la categoría Hamburguesas
(2, 'A', NULL, NULL, 6),       -- cualquier postre
(3, 'A', NULL, NULL, 1),       -- cualquier combo dispara...
(3, 'B', NULL, NULL, 6);       -- ...un postre al 50%

-- Descuentos de ley. Los porcentajes y topes son PARÁMETROS: valídelos con su
-- asesor legal/contable y la normativa vigente de la SAR antes de producción.
INSERT INTO descuentos_legales (codigo, nombre, porcentaje, tope_centavos, edad_minima, acumulable_promos, exento_isv, base_legal) VALUES
('TERCERA_EDAD', 'Tercera edad (60+ años)', 25.00, 0, 60, 0, 0,
 'Ley Integral de Protección al Adulto Mayor y Jubilados (Decreto 199-2006) — VALIDAR'),
('CUARTA_EDAD',  'Cuarta edad (80+ años)',  30.00, 0, 80, 0, 0,
 'Reforma a la Ley del Adulto Mayor (cuarta edad) — VALIDAR porcentaje vigente'),
('DISCAPACIDAD', 'Persona con discapacidad', 25.00, 0, NULL, 0, 0,
 'Ley de Equidad y Desarrollo Integral para Personas con Discapacidad — VALIDAR');

-- CAI de ejemplo (ficticios). correlativo_actual = rango_inicial - 1
INSERT INTO cai (tienda_id, cai, punto_emision, tipo_documento, rango_inicial, rango_final, correlativo_actual, fecha_limite) VALUES
(1, '35D3B5-F1A9C2-4B8E9A-D3E6F0-A1B2C3-7F', '001', '01', 1, 5000, 0, '2027-06-30'),
(2, '8C1E44-0B7D2A-9F3C61-E2A4B8-55D0C7-1A', '001', '01', 1, 5000, 0, '2027-06-30'),
(3, 'F07A2B-6D9E13-C4B850-1A7F3E-90D2B6-3C', '001', '01', 1, 5000, 0, '2026-11-15');

-- Inventario inicial: 200 unidades por tienda, costo de ejemplo = 35% del precio sin ISV
INSERT INTO inventario (tienda_id, producto_id, existencia, minimo, costo_promedio)
SELECT t.id, p.id, 200, 30, ROUND(p.precio_centavos / 1.15 * 0.35) FROM tiendas t CROSS JOIN productos p;

INSERT INTO inventario_movimientos (tienda_id, producto_id, tipo, cantidad, referencia, costo_unitario, usuario_id, motivo)
SELECT i.tienda_id, i.producto_id, 'AJUSTE', i.existencia, 'INICIAL', i.costo_promedio, 1, 'Inventario inicial'
FROM inventario i;

INSERT INTO proveedores (rtn, nombre, telefono, email) VALUES
('08019000000011', 'Distribuidora de Carnes del Valle', '+504 2234-1100', 'ventas@carnesdelvalle.hn'),
('05019000000022', 'Embotelladora Nacional',           '+504 2556-2200', 'pedidos@embotelladora.hn'),
('08019000000033', 'Panificadora La Espiga',           '+504 2238-3300', 'pedidos@laespiga.hn');

-- Salón de Power Morazán: zonas y mesas (las otras tiendas trabajan solo mostrador)
INSERT INTO zonas (id, tienda_id, nombre, orden) VALUES (1, 1, 'Salón', 1), (2, 1, 'Terraza', 2);
INSERT INTO mesas (tienda_id, zona_id, nombre, capacidad, orden) VALUES
(1, 1, '1', 4, 1), (1, 1, '2', 4, 2), (1, 1, '3', 2, 3), (1, 1, '4', 2, 4),
(1, 1, '5', 6, 5), (1, 1, '6', 6, 6), (1, 1, '7', 4, 7), (1, 1, '8', 8, 8),
(1, 2, 'T1', 4, 1), (1, 2, 'T2', 4, 2), (1, 2, 'T3', 2, 3), (1, 2, 'T4', 2, 4);
