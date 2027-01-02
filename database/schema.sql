-- =====================================================================
-- Power POS · Plataforma de comidas rápidas + mini ERP multi-tienda
-- MySQL 8.0+ · utf8mb4 · Montos en CENTAVOS (INT) para evitar redondeos
-- =====================================================================
SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS power_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE power_pos;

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
  activa                  TINYINT(1)   NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE usuarios (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id      INT UNSIGNED NULL COMMENT 'NULL = acceso a todas las tiendas',
  nombre         VARCHAR(100) NOT NULL,
  email          VARCHAR(120) NOT NULL UNIQUE,
  password_hash  VARCHAR(255) NOT NULL,
  rol            ENUM('ADMIN','GERENTE','CAJERO') NOT NULL DEFAULT 'CAJERO',
  activo         TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (tienda_id) REFERENCES tiendas(id)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Catálogo central (precio base) + precio por tienda (opcional)
-- ---------------------------------------------------------------------
CREATE TABLE categorias (
  id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre VARCHAR(80) NOT NULL,
  orden  SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE productos (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  categoria_id     INT UNSIGNED NULL COMMENT 'NULL en ingredientes y preparaciones: no salen en el menú',
  sku              VARCHAR(30)  NOT NULL UNIQUE,
  nombre           VARCHAR(120) NOT NULL,
  tipo             ENUM('VENTA','INGREDIENTE','PREPARACION') NOT NULL DEFAULT 'VENTA'
                   COMMENT 'Solo VENTA aparece en la caja, los combos y las promociones',
  unidad_base      ENUM('UNIDAD','G','ML') NOT NULL DEFAULT 'UNIDAD' COMMENT 'En qué se guarda su existencia',
  unidad_ver       VARCHAR(6) NOT NULL DEFAULT 'u' COMMENT 'En qué se muestra y se cuenta: u, lb, oz, kg, litro, galón...',
  precio_centavos  INT UNSIGNED NOT NULL COMMENT 'Precio de venta CON ISV',
  tipo_impuesto    ENUM('G15','G18','EXE') NOT NULL DEFAULT 'G15'
                   COMMENT 'G15 = ISV 15%, G18 = ISV 18% (bebidas alcohólicas), EXE = exento',
  vendible_solo    TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = solo como opción de combo',
  controla_stock   TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1 = al vender baja este mismo producto; 0 = baja su receta',
  sin_material     TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = al vender no baja nada (servicio, propina); no pide receta',
  activo           TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (categoria_id) REFERENCES categorias(id)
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
  punto_emision      CHAR(3) NULL COMMENT 'Caja (punto de emisión SAR) del turno: de su CAI salen las facturas',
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
-- Ventas / facturas (snapshot inmutable de lo emitido)
-- ---------------------------------------------------------------------
CREATE TABLE ventas (
  id                      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id               INT UNSIGNED NOT NULL,
  usuario_id              INT UNSIGNED NOT NULL,
  turno_id                INT UNSIGNED NULL COMMENT 'Turno de caja en que se cobró',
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
  estado                  ENUM('EMITIDA','ANULADA') NOT NULL DEFAULT 'EMITIDA',
  FOREIGN KEY (tienda_id)          REFERENCES tiendas(id),
  FOREIGN KEY (usuario_id)         REFERENCES usuarios(id),
  FOREIGN KEY (turno_id)           REFERENCES turnos_caja(id),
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
  costo            INT UNSIGNED NULL COMMENT 'Costo del material de toda la línea al vender (centavos); NULL = falta una receta o un costo',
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
  pidio_en     DATETIME NULL COMMENT 'Cuándo pidió la cuenta; se borra si pide algo más',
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
  preparado    TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = ya se había cocinado o servido: salió como merma',
  costo        INT UNSIGNED NULL COMMENT 'Costo del material perdido (centavos)',
  usuario_id   INT UNSIGNED NOT NULL,
  fecha        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (cuenta_id)  REFERENCES cuentas(id),
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id),
  INDEX idx_retiros_fecha (fecha)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Mini ERP: inventario por tienda
-- ---------------------------------------------------------------------
CREATE TABLE inventario (
  tienda_id    INT UNSIGNED NOT NULL,
  producto_id  INT UNSIGNED NOT NULL,
  existencia   DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT 'En unidad base: unidades, gramos o mililitros',
  minimo       DECIMAL(12,3) NOT NULL DEFAULT 0,
  costo_promedio DECIMAL(16,6) UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Centavos por unidad base, promedio ponderado SIN ISV',
  PRIMARY KEY (tienda_id, producto_id),
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (producto_id) REFERENCES productos(id)
) ENGINE=InnoDB;

CREATE TABLE inventario_movimientos (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id    INT UNSIGNED NOT NULL,
  producto_id  INT UNSIGNED NOT NULL,
  tipo         ENUM('VENTA','COMPRA','ENTRADA','AJUSTE','TRASLADO_SALIDA','TRASLADO_ENTRADA','MERMA',
                    'PRODUCCION_SALIDA','PRODUCCION_ENTRADA') NOT NULL,
  cantidad     DECIMAL(12,3) NOT NULL COMMENT 'Negativo = salida',
  referencia   VARCHAR(60),
  costo_unitario DECIMAL(16,6) UNSIGNED NULL COMMENT 'Centavos por unidad base, sin ISV',
  usuario_id   INT UNSIGNED NULL,
  motivo       VARCHAR(150) NULL COMMENT 'Obligatorio en ajustes y mermas',
  fecha        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (producto_id) REFERENCES productos(id),
  INDEX idx_mov_tienda_fecha (tienda_id, fecha),
  INDEX idx_mov_kardex (tienda_id, producto_id, id)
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

-- Cómo se compra cada producto: Libra, Caja 24 lb, Bolsa de 8
CREATE TABLE presentaciones (
  id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  producto_id  INT UNSIGNED NOT NULL,
  nombre       VARCHAR(40) NOT NULL,
  factor       DECIMAL(14,4) NOT NULL COMMENT 'Unidades base que trae: Caja 24 lb = 10886.2169 g',
  activa       TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_presentacion (producto_id, nombre),
  FOREIGN KEY (producto_id) REFERENCES productos(id),
  CONSTRAINT chk_presentacion_factor CHECK (factor > 0)
) ENGINE=InnoDB;

CREATE TABLE compra_lineas (
  id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  compra_id       INT UNSIGNED NOT NULL,
  producto_id     INT UNSIGNED NOT NULL,
  presentacion_id INT UNSIGNED NULL,
  presentacion_nombre VARCHAR(40) NULL COMMENT 'Copia del nombre al comprar',
  cantidad        DECIMAL(12,3) NOT NULL COMMENT 'Presentaciones compradas',
  factor          DECIMAL(14,4) NOT NULL DEFAULT 1 COMMENT 'Entran cantidad x factor unidades base',
  costo_unitario  INT UNSIGNED NOT NULL COMMENT 'Por presentación, sin ISV (centavos)',
  tipo_impuesto   ENUM('G15','G18','EXE') NOT NULL DEFAULT 'G15',
  subtotal        INT NOT NULL,
  isv             INT NOT NULL,
  FOREIGN KEY (compra_id)   REFERENCES compras(id) ON DELETE CASCADE,
  FOREIGN KEY (producto_id) REFERENCES productos(id),
  CONSTRAINT fk_compra_presentacion FOREIGN KEY (presentacion_id) REFERENCES presentaciones(id),
  CONSTRAINT chk_compra_cantidad CHECK (cantidad > 0),
  CONSTRAINT chk_compra_factor CHECK (factor > 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Recetas: qué lleva cada plato y cada preparación
-- ---------------------------------------------------------------------
-- Al vender: controla_stock = 1 baja el mismo producto; si no, su receta; si no tiene, nada.
CREATE TABLE recetas (
  producto_id      INT UNSIGNED PRIMARY KEY COMMENT 'Plato o preparación; una receta por producto',
  rendimiento      DECIMAL(12,3) NOT NULL DEFAULT 1 COMMENT 'Platos que salen, o unidades base por tanda',
  notas            VARCHAR(500) NULL,
  actualizada_en   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  actualizada_por  INT UNSIGNED NULL,
  FOREIGN KEY (producto_id)     REFERENCES productos(id),
  FOREIGN KEY (actualizada_por) REFERENCES usuarios(id),
  CONSTRAINT chk_receta_rendimiento CHECK (rendimiento > 0)
) ENGINE=InnoDB;

CREATE TABLE receta_ingredientes (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receta_id       INT UNSIGNED NOT NULL,
  ingrediente_id  INT UNSIGNED NOT NULL,
  cantidad        DECIMAL(12,3) NOT NULL COMMENT 'Limpia, en unidad base: 4 oz = 113.398 g',
  unidad          VARCHAR(6) NOT NULL COMMENT 'Como se escribió (oz, lb, u); solo para mostrar',
  merma_pct       DECIMAL(5,2) NOT NULL DEFAULT 0 COMMENT 'Se pierde al limpiar; sale cantidad / (1 - merma)',
  UNIQUE KEY uq_receta_ingrediente (receta_id, ingrediente_id),
  FOREIGN KEY (receta_id)      REFERENCES recetas(producto_id) ON DELETE CASCADE,
  FOREIGN KEY (ingrediente_id) REFERENCES productos(id),
  CONSTRAINT chk_receta_cantidad CHECK (cantidad > 0),
  CONSTRAINT chk_receta_merma CHECK (merma_pct >= 0 AND merma_pct < 100)
) ENGINE=InnoDB;

-- Cada tanda preparada: baja sus ingredientes y sube la preparación
CREATE TABLE producciones (
  id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tienda_id    INT UNSIGNED NOT NULL,
  producto_id  INT UNSIGNED NOT NULL,
  cantidad     DECIMAL(12,3) NOT NULL COMMENT 'Lo que salió de verdad, en unidad base',
  costo_total  INT UNSIGNED NOT NULL COMMENT 'Suma del costo de sus ingredientes (centavos)',
  usuario_id   INT UNSIGNED NOT NULL,
  fecha        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  nota         VARCHAR(150) NULL,
  FOREIGN KEY (tienda_id)   REFERENCES tiendas(id),
  FOREIGN KEY (producto_id) REFERENCES productos(id),
  FOREIGN KEY (usuario_id)  REFERENCES usuarios(id),
  INDEX idx_producciones_tienda_fecha (tienda_id, fecha),
  CONSTRAINT chk_produccion_cantidad CHECK (cantidad > 0)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Parámetros generales (Configuración → Parámetros)
-- ---------------------------------------------------------------------
CREATE TABLE parametros (
  clave        VARCHAR(50) PRIMARY KEY,
  valor        VARCHAR(255) NOT NULL,
  descripcion  VARCHAR(255) NOT NULL,
  actualizado  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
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
