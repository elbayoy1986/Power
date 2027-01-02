# Power POS 🍔

Plataforma web para **comidas rápidas en Honduras**: caja con armado de combos, promociones *mix & match*,
descuentos de ley (tercera edad, cuarta edad, discapacidad), **facturación con CAI (SAR)** y un **mini ERP** que centraliza todas las tiendas.
Hecha en **PHP + MySQL** y responsive (pensada primero para el teléfono).

📄 Propuesta completa y análisis de procesos: [`docs/PROPUESTA.md`](docs/PROPUESTA.md)
🧭 Menú administrativo, menú de tienda y Configuración: [`docs/MENUS.md`](docs/MENUS.md)
🏗️ Arquitectura, diagrama entidad-relación, flujos y seguridad: [`docs/ARQUITECTURA.md`](docs/ARQUITECTURA.md)
🍔 Recetas, ingredientes y costo de los platos: [`docs/RECETAS.md`](docs/RECETAS.md)
📘 Manual interactivo (guías por rol, simulador de caja, validador de CAI, autoevaluación): [`docs/manual/manual.html`](docs/manual/manual.html)

![Arquitectura](docs/diagramas/1-arquitectura.png)

| Caja (móvil) | Armar combo | Orden + descuento de ley | Tablero ERP |
|---|---|---|---|
| ![](docs/capturas/movil-1-pos.png) | ![](docs/capturas/movil-2-combo.png) | ![](docs/capturas/movil-3-orden.png) | ![](docs/capturas/movil-4-erp.png) |

| Abrir turno | Arqueo | Cierre Z | Compra | Inventario y kárdex |
|---|---|---|---|---|
| ![](docs/capturas/movil-5-abrir-turno.png) | ![](docs/capturas/movil-6-arqueo.png) | ![](docs/capturas/movil-7-cierre-z.png) | ![](docs/capturas/escritorio-compra.png) | ![](docs/capturas/escritorio-inventario-kardex.png) |

| Menú administrativo | Configuración | Sucursales | CAI por caja |
|---|---|---|---|
| ![](docs/capturas/menu-administrativo.png) | ![](docs/capturas/config-resumen.png) | ![](docs/capturas/config-sucursales.png) | ![](docs/capturas/config-cai.png) |

| Menú de tienda (cajero) | Menú del gerente de tienda | Elegir caja al abrir turno | Facturas |
|---|---|---|---|
| ![](docs/capturas/menu-tienda-movil.png) | ![](docs/capturas/menu-gerente-tienda.png) | ![](docs/capturas/movil-9-abrir-turno-caja.png) | ![](docs/capturas/movil-8-facturas.png) |

### Mesas y división de cuentas

| Mesas de la sucursal | Dividir la cuenta | Cobrar |
|---|---|---|
| ![](docs/capturas/mesas.png) | ![](docs/capturas/movil-dividir-cuenta.png) | ![](docs/capturas/movil-cobrar-mesa.png) |

### Recetas y costo de los platos

| Recetas | Editor con costo al momento | Costo de la comida |
|---|---|---|
| ![](docs/capturas/recetas-lista.png) | ![](docs/capturas/recetas-editor.png) | ![](docs/capturas/recetas-tablero.png) |

## Instalación

**En su computadora (demostración o desarrollo):** instale XAMPP y abra `iniciar.bat` (Windows) o `./iniciar.sh` (Mac y Linux).
Crea la base de datos la primera vez, la actualiza si es de una versión anterior y abre el sistema. Pasos en [`LEEME-PRIMERO.txt`](LEEME-PRIMERO.txt).

**En un servidor**, con PHP 8.1+ (`pdo_mysql`, `mbstring`) y MySQL 8 o MariaDB 10.4+ (la de XAMPP):

```bash
mysql -u root -p < database/schema.sql
mysql -u root -p < database/seed.sql          # datos de demostración
# o, en lugar de los dos anteriores, un restaurante completo con ventas: mysql -u root -p < database/power_pos_con_datos.sql
cp config/config.example.php config/config.php # ajuste usuario y clave de la BD
php -S localhost:8080 -t public                # o apunte Apache/Nginx a /public
```

Ingrese en http://localhost:8080 con **admin@power.hn / Power2026!**. Usuarios de ejemplo con la misma clave:
`caja1@power.hn` (cajero) y `gerente1@power.hn` (gerente de tienda), ambos de Power Morazán.
Para cobrar, cada cajero **abre su turno** con el fondo inicial; tomar pedidos de mesa no lo requiere.
**Cambie estas claves antes de producción.**

También puede configurar la BD con las variables de entorno `DB_DSN`, `DB_USER` y `DB_PASS`.

## Pruebas

```bash
php tests/run.php          # motor de precios, promos, ley, ISV y montos en letras (sin BD)

# Integración: caja, ventas, compras, inventario y CSV (use una BD de PRUEBA recién cargada)
DB_DSN='mysql:host=127.0.0.1;dbname=power_pos;charset=utf8mb4' DB_USER=root DB_PASS= php tests/integracion.php
```

### Actualizar una instalación existente

```bash
mysql -u root -p < database/migraciones/002_caja_compras_inventario.sql   # desde la versión 1
mysql -u root -p < database/migraciones/003_configuracion.sql             # desde la versión 2
mysql -u root -p < database/migraciones/004_mesas_cuentas.sql             # desde la versión 3
mysql -u root -p < database/migraciones/005_recetas.sql                   # desde la versión 4
mysql -u root -p < database/migraciones/006_pidio_cuenta.sql              # desde la versión 5
```

## Módulos

Hay dos menús: el **de tienda** (usuarios con sucursal asignada) y el **administrativo** (oficina central).

| Pantalla | Menú | Quién | Qué hace |
|---|---|---|---|
| Vender | Ambos | Todos | Catálogo con buscador, armado de combos, descuento de ley, cobro con cambio, factura y venta en espera |
| Mesas | Ambos | Todos | Cuentas abiertas por mesa o para llevar: agregar rondas, quitar con motivo, mover, dividir, unir, pre-cuenta, aviso de "pidió la cuenta" y cobro |
| Turno de caja | Ambos | Todos | Apertura con fondo y caja, retiros e ingresos, corte X, arqueo y cierre Z |
| Facturas | Ambos | Todos | Consulta y reimpresión (el cajero ve las suyas) |
| Mi cuenta | Ambos | Todos | Cambio de contraseña |
| Inventario | Ambos | Gerentes y administrador | Existencias, mínimos, ajustes, mermas, traslados y kárdex |
| Producción | Ambos | Gerentes y administrador | Tandas de salsas y masas: bajan ingredientes, sube la preparación |
| Conteo físico | Ambos | Gerentes y administrador | Contar sin ver lo esperado, revisar diferencias en lempiras y ajustar |
| Costo de la comida | Ambos | Gerentes y administrador | Costo % por plato, merma y faltantes |
| Compras | Ambos | Gerentes y administrador | Proveedores, compras por caja o libra, en borrador o recibidas, costo promedio |
| Tablero / Reporte de la tienda | Ambos | Gerentes y administrador | KPIs, compras, diferencias de caja, ranking y alertas de CAI |
| Productos | Administrativo | Oficina central | Alta, edición, qué baja al vender y carga masiva CSV |
| Recetas | Administrativo | Oficina central | Qué lleva cada plato, cuánto cuesta y para cuántos alcanza |
| Ingredientes | Administrativo | Oficina central | Qué se compra, cómo viene y su mínimo |
| Combos | Administrativo | Oficina central | Grupos de selección (mín./máx.), recargos, opción por defecto y costo |
| Promociones | Administrativo | Oficina central | Mix & match, NxM, %, compra X lleva Y, por día, hora y sucursal |
| Configuración | Administrativo | Administrador | Empresa, sucursales, CAI por caja, usuarios, descuentos de ley, categorías, proveedores y parámetros |

> ⚠️ Los porcentajes de los descuentos de ley y el tratamiento del ISV vienen como **valores por defecto parametrizables**.
> Valídelos con su asesor legal/contable y la normativa vigente de la SAR antes de usar el sistema en producción.
> Los CAI del seed son ficticios.
