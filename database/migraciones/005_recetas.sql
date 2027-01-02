-- Migración 005: recetas, ingredientes, presentaciones de compra y producción por tandas.
-- Para bases creadas antes de este cambio (las instalaciones nuevas ya lo traen en schema.sql).
-- Haga un respaldo antes. iniciar.bat / iniciar.sh la aplican solos; a mano:
--   mysql -u usuario -p --default-character-set=utf8mb4 power_pos < database/migraciones/005_recetas.sql
--
-- No borra ni recalcula nada: ventas, compras, existencias y kárdex quedan iguales.
-- receta_ingredientes se crea al final a propósito: local/preparar.php detecta cada migración por
-- una tabla, y si algo fallara a medio camino no debe darla por aplicada.
USE power_pos;
SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Tablas que cambian
-- ---------------------------------------------------------------------
ALTER TABLE productos
  MODIFY categoria_id INT UNSIGNED NULL COMMENT 'NULL en ingredientes y preparaciones: no salen en el menú',
  ADD COLUMN tipo ENUM('VENTA','INGREDIENTE','PREPARACION') NOT NULL DEFAULT 'VENTA'
    COMMENT 'Solo VENTA aparece en la caja, los combos y las promociones' AFTER nombre,
  ADD COLUMN unidad_base ENUM('UNIDAD','G','ML') NOT NULL DEFAULT 'UNIDAD'
    COMMENT 'En qué se guarda su existencia' AFTER tipo,
  ADD COLUMN unidad_ver VARCHAR(6) NOT NULL DEFAULT 'u'
    COMMENT 'En qué se muestra y se cuenta: u, lb, oz, kg, litro, galón...' AFTER unidad_base,
  ADD COLUMN sin_material TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = al vender no baja nada (servicio, propina); no pide receta' AFTER controla_stock;

-- Un gramo de sal cuesta 1.76 centavos: con enteros se guardaría 2 (13 % de error)
ALTER TABLE inventario
  MODIFY costo_promedio DECIMAL(16,6) UNSIGNED NOT NULL DEFAULT 0
    COMMENT 'Centavos por unidad base, promedio ponderado SIN ISV';

ALTER TABLE inventario_movimientos
  MODIFY tipo ENUM('VENTA','COMPRA','ENTRADA','AJUSTE','TRASLADO_SALIDA','TRASLADO_ENTRADA','MERMA',
                   'PRODUCCION_SALIDA','PRODUCCION_ENTRADA') NOT NULL,
  MODIFY costo_unitario DECIMAL(16,6) UNSIGNED NULL COMMENT 'Centavos por unidad base, sin ISV',
  ADD INDEX idx_mov_kardex (tienda_id, producto_id, id);

ALTER TABLE venta_lineas
  ADD COLUMN costo INT UNSIGNED NULL
    COMMENT 'Costo del material de toda la línea al vender (centavos); NULL = falta una receta o un costo' AFTER total;

ALTER TABLE cuenta_retiros
  ADD COLUMN preparado TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = ya se había cocinado o servido: salió como merma' AFTER motivo,
  ADD COLUMN costo INT UNSIGNED NULL COMMENT 'Costo del material perdido (centavos)' AFTER preparado;

-- ---------------------------------------------------------------------
-- Tablas nuevas
-- ---------------------------------------------------------------------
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

ALTER TABLE compra_lineas
  ADD COLUMN presentacion_id INT UNSIGNED NULL AFTER producto_id,
  ADD COLUMN presentacion_nombre VARCHAR(40) NULL COMMENT 'Copia del nombre al comprar' AFTER presentacion_id,
  ADD COLUMN factor DECIMAL(14,4) NOT NULL DEFAULT 1 COMMENT 'Entran cantidad x factor unidades base' AFTER cantidad,
  ADD CONSTRAINT fk_compra_presentacion FOREIGN KEY (presentacion_id) REFERENCES presentaciones(id),
  ADD CONSTRAINT chk_compra_factor CHECK (factor > 0);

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
