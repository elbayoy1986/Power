# Datos de demostración

Llenan una base con dos meses de operación realista para presentar el sistema a un cliente. Incluyen ventas de mostrador
y de mesa, comandas a cocina, cuentas divididas, propinas, turnos con arqueo, remesas, compras semanales, mermas,
traslados y un CAI renovado.

Todo se registra con los **servicios del sistema** (los mismos que usan las pantallas), así que facturas, ISV,
promociones, correlativos de CAI, kárdex y arqueos cuadran entre sí.

## `datos_demo.sql.gz`

Generado sobre el respaldo de `u343389540_restaurante` del 31/12/2026 14:30 (hora de Honduras). Es solo para esa base.

1. phpMyAdmin → su base → **Exportar** (respaldo).
2. phpMyAdmin → su base → **Importar** → `datos_demo.sql.gz`.

Si la base cambió desde ese respaldo (alguien vendió, compró o agregó personal), el archivo se detiene al inicio con el
error `la_base_cambio_desde_el_respaldo` y no cambia nada. En ese caso hay que regenerarlo con un respaldo nuevo.

| Qué agrega | Detalle |
|---|---|
| Ventas | 4,317 facturas del 1/11 al 31/12/2026 (L 1,276,184), en las tres tiendas |
| Mesas | Salón (mesas 1–10) y Terraza (T1–T6) en Power Morazán; 778 mesas atendidas, 126 cuentas divididas, L 27,870 de propinas |
| Cocina | Estación Bar (bebidas y cervezas); 7,444 comandas despachadas y servidas, anulaciones con motivo |
| Caja | 183 turnos cerrados con arqueo por denominación, remesas a bóveda y pago de propinas |
| Compras | 72 compras a los 3 proveedores (una en borrador para recibir), mermas, conteos y traslados |
| Personal | Clave `Demo2026!`: María López, Carlos Mejía y Sofía Cruz (cajeros), Ana Rodríguez, Luis Martínez y Karla Pineda (meseros), Cocina Morazán y Roberto Andino (gerente) |

Además cambia tres cosas que ya existían:
- **Promociones:** extiende su vigencia hasta el 31/12/2027.
- **CAI de La Ceiba:** registra un CAI nuevo desde el 12/11 y desactiva el que venció el 15/11.
- **Rutas de cocina:** asigna a cada categoría su estación.

El CAI de Power Morazán queda **desactivado**, como estaba en el respaldo. Para vender en vivo en Morazán, actívelo en **CAI**.

## Volver a generarlo

Necesita en la máquina MariaDB o MySQL, `php` y `faketime`:

```bash
MYSQL_USER=root MYSQL_PWD=clave bash database/demo/generar.sh respaldo_de_phpmyadmin.sql 2026-11-01 2026-12-31
```

El script carga el respaldo en bases locales, simula cada día y exporta solo lo que cambió (`exportar_demo.php`).
Después importa el resultado sobre otra copia del respaldo y comprueba que quede idéntico y que una segunda importación
se detenga. Las fechas de la demostración deben ser anteriores al momento del respaldo.
