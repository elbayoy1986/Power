<?php
declare(strict_types=1);

/*
 * Pruebas de integración contra MySQL/MariaDB: caja (apertura/cierre), ventas, compras e inventario.
 * ¡Usa una base de PRUEBA! Cargue schema.sql + seed.sql en una BD vacía y ejecute:
 *   DB_DSN='mysql:host=127.0.0.1;dbname=power_pos;charset=utf8mb4' DB_USER=... DB_PASS=... php tests/integracion.php
 */
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Caja\CajaService;
use App\Catalogo\CatalogoRepository;
use App\Catalogo\CombosService;
use App\Catalogo\ProductosService;
use App\Compras\ComprasService;
use App\Configuracion\CaiService;
use App\Configuracion\TiendasService;
use App\Configuracion\UsuariosService;
use App\Support\Menu;
use App\Support\Parametros;
use App\Inventario\CostosReporte;
use App\Inventario\IngredientesService;
use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Inventario\Unidades;
use App\Support\Database;
use App\Catalogo\PromocionesService;
use App\Ventas\CarritoService;
use App\Ventas\CuentasService;
use App\Ventas\FacturacionService;

$db = Database::pdo();
if ((int) $db->query('SELECT COUNT(*) FROM ventas')->fetchColumn() > 0 || (int) $db->query('SELECT COUNT(*) FROM turnos_caja')->fetchColumn() > 0) {
    fwrite(STDERR, "La base ya tiene ventas o turnos. Ejecute las pruebas sobre una base recién cargada con schema.sql + seed.sql.\n");
    exit(2);
}

$ok = 0;
$fallos = 0;
function prueba(string $nombre, callable $fn): void
{
    global $ok, $fallos;
    try {
        $fn();
        $ok++;
        echo "  ✔ $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "  ✘ $nombre\n    " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}
function igual(mixed $esperado, mixed $real, string $que = ''): void
{
    if ($esperado != $real) {
        throw new RuntimeException("$que esperado " . var_export($esperado, true) . ', obtenido ' . var_export($real, true));
    }
}
/** La operación debe fallar con un mensaje que contenga $texto. */
function rechaza(string $texto, callable $fn): void
{
    try {
        $fn();
    } catch (DomainException | InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(), $texto)) {
            throw new RuntimeException('Rechazó con otro mensaje: ' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException("Debía rechazarse ($texto) y se aceptó.");
}
function existencia(int $tienda, int $producto): float
{
    global $db;
    return (float) $db->query("SELECT existencia FROM inventario WHERE tienda_id = $tienda AND producto_id = $producto")->fetchColumn();
}
/** Costo promedio en centavos por unidad base (con 6 decimales). */
function costo(int $tienda, int $producto): float
{
    global $db;
    return (float) $db->query("SELECT costo_promedio FROM inventario WHERE tienda_id = $tienda AND producto_id = $producto")->fetchColumn();
}
/** Conteo de billetes/monedas que suma exactamente $centavos. */
function conteoExacto(int $centavos): array
{
    $c = [];
    foreach (array_merge(...array_values(CajaService::DENOMINACIONES)) as $d) {
        if ($n = intdiv($centavos, $d)) {
            $c[$d] = $n;
            $centavos -= $n * $d;
        }
    }
    return $c;
}

$T = 1;   // Power Morazán
$T2 = 2;  // Power Circunvalación
$CAJERO = 2;
$ADMIN = 1;
$caja = new CajaService($db);
$inv = new InventarioService($db);
$fact = new FacturacionService($db, new CarritoService(new CatalogoRepository($db)), $inv);
$compras = new ComprasService($db, $inv);
$combo = ['tipo' => 'COMBO', 'combo_id' => 1, 'cantidad' => 1, 'opciones' => [1, 6, 9]]; // L 175
$hamb = ['tipo' => 'PRODUCTO', 'producto_id' => 2, 'cantidad' => 2];                      // 2 × L 165 (promo 2 por L 199)
$turnoId = 0;

echo "Caja: apertura\n";
prueba('abrir turno con fondo L 1,000', function () use ($caja, $T, $CAJERO, &$turnoId) {
    $turnoId = $caja->abrir($T, $CAJERO, 100000);
    igual('ABIERTO', $caja->turnoAbierto($CAJERO)['estado']);
});
prueba('no permite dos turnos abiertos al mismo cajero', fn () => rechaza('Ya tiene un turno abierto', fn () => $caja->abrir($T, $CAJERO, 0)));
prueba('rechaza fondo negativo', fn () => rechaza('negativo', fn () => $caja->abrir($T, $ADMIN, -1)));
prueba('no factura con un turno que no es suyo', fn () => rechaza('no está abierto', fn () => $fact->emitir($T, $ADMIN, $turnoId, ['items' => [$combo]])));
prueba('no factura en otra tienda con su turno', fn () => rechaza('no está abierto en esta tienda', fn () => $fact->emitir($T2, $CAJERO, $turnoId, ['items' => [$combo]])));

echo "Ventas y forma de pago\n";
$antesHamb = existencia($T, 1);
$antesDoble = existencia($T, 2);
prueba('efectivo insuficiente se rechaza', fn () => rechaza('no cubre', fn () => $fact->emitir($T, $CAJERO, $turnoId, ['items' => [$combo], 'forma_pago' => 'EFECTIVO', 'efectivo_recibido' => 10000])));
prueba('efectivo con cambio: recibe L 200 por L 175 → cambio L 25', function () use ($fact, $T, $CAJERO, &$turnoId, $combo) {
    $r = $fact->emitir($T, $CAJERO, $turnoId, ['items' => [$combo], 'forma_pago' => 'EFECTIVO', 'efectivo_recibido' => 20000]);
    igual(17500, $r['total'], 'total');
    igual(2500, $r['cambio'], 'cambio');
});
prueba('tarjeta: no suma efectivo', function () use ($fact, $T, $CAJERO, &$turnoId, $hamb, $db) {
    $r = $fact->emitir($T, $CAJERO, $turnoId, ['items' => [$hamb], 'forma_pago' => 'TARJETA']);
    igual(19900, $r['total'], 'total con promo');
    igual(0, (int) $db->query('SELECT monto_efectivo FROM ventas WHERE id = ' . $r['venta_id'])->fetchColumn(), 'efectivo');
});
prueba('mixto sin parte en efectivo válida se rechaza', fn () => rechaza('pago mixto', fn () => $fact->emitir($T, $CAJERO, $turnoId, ['items' => [$combo], 'forma_pago' => 'MIXTO', 'monto_efectivo' => 17500])));
prueba('mixto: L 100 en efectivo y el resto con tarjeta', function () use ($fact, $T, $CAJERO, &$turnoId, $combo, $db) {
    $r = $fact->emitir($T, $CAJERO, $turnoId, ['items' => [$combo], 'forma_pago' => 'MIXTO', 'monto_efectivo' => 10000]);
    igual(10000, (int) $db->query('SELECT monto_efectivo FROM ventas WHERE id = ' . $r['venta_id'])->fetchColumn());
});
prueba('la venta descarga inventario (componentes del combo y producto)', function () use ($T, $antesHamb, $antesDoble) {
    igual($antesHamb - 2, existencia($T, 1), 'hamburguesa clásica (2 combos)');
    igual($antesDoble - 2, existencia($T, 2), 'hamburguesa doble');
});

echo "Caja: movimientos y cierre\n";
prueba('retiro mayor al efectivo en caja se rechaza', fn () => rechaza('más efectivo', fn () => $caja->movimiento($turnoId, $CAJERO, 'RETIRO', 9999999, 'Remesa')));
prueba('retiro sin motivo se rechaza', fn () => rechaza('motivo', fn () => $caja->movimiento($turnoId, $CAJERO, 'RETIRO', 1000, ' ')));
prueba('retiro de L 500 a bóveda', fn () => $caja->movimiento($turnoId, $CAJERO, 'RETIRO', 50000, 'Remesa a bóveda'));
prueba('efectivo esperado = 1000 + 175 + 100 − 500 = L 775', fn () => igual(77500, $caja->resumen($turnoId)['efectivo_esperado']));
prueba('cierre con faltante y sin notas se rechaza', fn () => rechaza('faltante', fn () => $caja->cerrar($turnoId, $CAJERO, conteoExacto(77000), '')));
prueba('cierre con arqueo exacto: diferencia 0', function () use ($caja, $turnoId, $CAJERO) {
    $r = $caja->cerrar($turnoId, $CAJERO, conteoExacto(77500), '');
    igual(0, $r['diferencia']);
    igual(null, $caja->turnoAbierto($CAJERO));
});
prueba('no cierra dos veces', fn () => rechaza('ya está cerrado', fn () => $caja->cerrar($turnoId, $CAJERO, [], '')));
prueba('después del cierre no puede facturar', fn () => rechaza('no está abierto', fn () => $fact->emitir($T, $CAJERO, $turnoId, ['items' => [$combo]])));
prueba('cierre con sobrante y notas queda registrado', function () use ($caja, $T, $CAJERO) {
    $id = $caja->abrir($T, $CAJERO, 50000);
    $r = $caja->cerrar($id, $CAJERO, conteoExacto(52000), 'Cliente dejó propina');
    igual(2000, $r['diferencia']);
});

echo "Compras\n";
$datosCompra = fn (string $doc, array $lineas, string $fecha = '') => [
    'proveedor_id' => 1, 'numero_documento' => $doc, 'fecha_documento' => $fecha ?: date('Y-m-d'), 'lineas' => $lineas,
];
$antes = existencia($T, 1);
$costoAntes = costo($T, 1);
$compraId = 0;
prueba('compra sin líneas se rechaza', fn () => rechaza('al menos un producto', fn () => $compras->crear($T, $ADMIN, $datosCompra('F-1', []))));
prueba('cantidad cero se rechaza', fn () => rechaza('cantidad', fn () => $compras->crear($T, $ADMIN, $datosCompra('F-1', [['producto_id' => 1, 'cantidad' => 0, 'costo' => 3000]]))));
prueba('fecha futura se rechaza', fn () => rechaza('futuro', fn () => $compras->crear($T, $ADMIN, $datosCompra('F-1', [['producto_id' => 1, 'cantidad' => 1, 'costo' => 3000]], date('Y-m-d', strtotime('+2 days'))))));
prueba('borrador no mueve inventario', function () use ($compras, $T, $ADMIN, $datosCompra, &$compraId, $antes) {
    $compraId = $compras->crear($T, $ADMIN, $datosCompra('F-100', [['producto_id' => 1, 'cantidad' => 100, 'costo' => 5000, 'tipo_impuesto' => 'G15']]));
    igual($antes, existencia($T, 1));
});
prueba('total con ISV 15%: 100 × L 50 = 5,000 + 750', fn () => igual(575000, (int) $GLOBALS['db']->query("SELECT total FROM compras WHERE id = $compraId")->fetchColumn()));
prueba('misma factura del mismo proveedor se rechaza', fn () => rechaza('ya está registrada', fn () => $compras->crear($T, $ADMIN, $datosCompra('F-100', [['producto_id' => 1, 'cantidad' => 1, 'costo' => 1]]))));
prueba('recibir suma existencia y recalcula costo promedio', function () use ($compras, &$compraId, $ADMIN, $T, $antes, $costoAntes) {
    $compras->recibir($compraId, $ADMIN);
    igual($antes + 100, existencia($T, 1), 'existencia');
    igual(round(($antes * $costoAntes + 100 * 5000) / ($antes + 100), 6), costo($T, 1), 'costo promedio');
});
prueba('no se recibe dos veces', fn () => rechaza('ya fue recibida', fn () => $compras->recibir($compraId, $ADMIN)));
prueba('una compra recibida no se anula', fn () => rechaza('Solo se anulan compras en borrador', fn () => $compras->anular($compraId)));
prueba('anular borrador y reutilizar el número', function () use ($compras, $T, $ADMIN, $datosCompra) {
    $id = $compras->crear($T, $ADMIN, $datosCompra('F-200', [['producto_id' => 9, 'cantidad' => 24, 'costo' => 1200]]));
    $compras->anular($id);
    $compras->crear($T, $ADMIN, $datosCompra('F-200', [['producto_id' => 9, 'cantidad' => 24, 'costo' => 1200]]), true);
});

echo "Inventario: ajustes, mermas y traslados\n";
$enTx = function (callable $fn) use ($db) {
    $db->beginTransaction();
    try {
        $fn();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
};
prueba('merma sin motivo se rechaza', fn () => rechaza('motivo', fn () => $enTx(fn () => $inv->ajustar($T, 12, 'MERMA', 5, '', $ADMIN))));
prueba('merma mayor a la existencia se rechaza', fn () => rechaza('existencia suficiente', fn () => $enTx(fn () => $inv->ajustar($T, 12, 'MERMA', 99999, 'Vencido', $ADMIN))));
prueba('merma de 5 helados vencidos', function () use ($enTx, $inv, $T, $ADMIN) {
    $a = existencia($T, 12);
    $enTx(fn () => $inv->ajustar($T, 12, 'MERMA', 5, 'Vencido', $ADMIN));
    igual($a - 5, existencia($T, 12));
});
prueba('ajuste positivo por conteo físico', function () use ($enTx, $inv, $T, $ADMIN) {
    $a = existencia($T, 13);
    $enTx(fn () => $inv->ajustar($T, 13, 'AJUSTE', 3, 'Conteo físico', $ADMIN));
    igual($a + 3, existencia($T, 13));
});
prueba('traslado a la misma tienda se rechaza', fn () => rechaza('distinta', fn () => $enTx(fn () => $inv->trasladar($T, $T, 1, 1, $ADMIN))));
prueba('traslado mayor a la existencia se rechaza', fn () => rechaza('insuficiente', fn () => $enTx(fn () => $inv->trasladar($T, $T2, 1, 999999, $ADMIN))));
prueba('traslado de 10: sale de origen y entra al destino con costo promedio', function () use ($enTx, $inv, $T, $T2, $ADMIN) {
    [$o, $d, $co, $cd] = [existencia($T, 1), existencia($T2, 1), costo($T, 1), costo($T2, 1)];
    $enTx(fn () => $inv->trasladar($T, $T2, 1, 10, $ADMIN));
    igual($o - 10, existencia($T, 1), 'origen');
    igual($d + 10, existencia($T2, 1), 'destino');
    igual(round(($d * $cd + 10 * $co) / ($d + 10), 6), costo($T2, 1), 'costo destino');
});
prueba('kárdex cuadra: el saldo reconstruido parte de 0', function () use ($inv, $T) {
    foreach ([1, 2, 12, 13] as $pid) {
        $k = $inv->kardex($T, $pid, 1000);
        igual(existencia($T, $pid), $k[0]['saldo'], "saldo actual producto $pid");
        $ultimo = end($k);
        igual(0.0, round($ultimo['saldo'] - (float) $ultimo['cantidad'], 3), "saldo inicial producto $pid");
    }
});

echo "Productos y carga masiva\n";
$prod = new ProductosService($db, $inv);
prueba('SKU duplicado se rechaza', fn () => rechaza('ya existe', fn () => $prod->guardar(['sku' => 'HAM-CLA', 'nombre' => 'X', 'categoria_id' => 2, 'precio' => '10'])));
prueba('precio inválido se rechaza', fn () => rechaza('Precio inválido', fn () => $prod->guardar(['sku' => 'NUEVO-1', 'nombre' => 'X', 'categoria_id' => 2, 'precio' => 'abc'])));
prueba('producto nuevo crea su fila de inventario en todas las tiendas', function () use ($prod, $db) {
    $id = $prod->guardar(['sku' => 'NUEVO-1', 'nombre' => 'Wrap de pollo', 'categoria_id' => 3, 'precio' => '95.50', 'impuesto' => 'G15']);
    igual((int) $db->query('SELECT COUNT(*) FROM tiendas')->fetchColumn(), (int) $db->query("SELECT COUNT(*) FROM inventario WHERE producto_id = $id")->fetchColumn());
});
prueba('CSV con una fila mala no importa nada', function () use ($prod, $db) {
    $antes = (int) $db->query('SELECT COUNT(*) FROM productos')->fetchColumn();
    rechaza('Fila 3', fn () => $prod->importarCsv("sku,nombre,categoria,precio,impuesto\nCSV-1,Té frío,Bebidas,30.00,G15\nCSV-2,Malo,Bebidas,xx,G15\n"));
    igual($antes, (int) $db->query('SELECT COUNT(*) FROM productos')->fetchColumn());
});
prueba('CSV con ; (Excel en español): crea, actualiza y crea categoría', function () use ($prod, $db) {
    $r = $prod->importarCsv("sku;nombre;categoria;precio;impuesto;vendible_solo;controla_stock;minimo\nCSV-1;Té frío;Bebidas;30,00;G15;1;1;12\nHAM-CLA;Hamburguesa Clásica;Hamburguesas;125.00;15;;;\nENS-CES;Ensalada César;Ensaladas;89.00;G15;1;1;5\n");
    igual(['creados' => 2, 'actualizados' => 1], $r);
    igual(12500, (int) $db->query("SELECT precio_centavos FROM productos WHERE sku = 'HAM-CLA'")->fetchColumn(), 'precio actualizado');
    igual(1, (int) $db->query("SELECT COUNT(*) FROM categorias WHERE nombre = 'Ensaladas'")->fetchColumn(), 'categoría nueva');
    igual(12.0, (float) $db->query("SELECT minimo FROM inventario i JOIN productos p ON p.id = i.producto_id WHERE p.sku = 'CSV-1' LIMIT 1")->fetchColumn(), 'mínimo');
});

echo "Configuración: sucursales y CAI por caja\n";
$tiendas = new TiendasService($db);
$cais = new CaiService($db);
$T4 = 0;
$suc = fn (array $d = []) => $d + ['codigo' => 'CHO-01', 'nombre' => 'Power Choluteca', 'direccion' => 'Blvd. Enrique Weddle', 'telefono' => '', 'codigo_establecimiento' => '004'];
$enUnAnio = date('Y-m-d', strtotime('+1 year'));
// Closure con referencia: $T4 se conoce hasta que se crea la sucursal
$cai = function (array $d = []) use (&$T4, $enUnAnio): array {
    return $d + ['tienda_id' => $T4, 'cai' => 'AAAAAA-000001-BBBBBB-000001-CCCCCC-01', 'punto_emision' => '001',
        'rango_inicial' => 1, 'rango_final' => 500, 'fecha_limite' => $enUnAnio];
};
$numero = fn (int $ventaId) => $db->query("SELECT numero_factura FROM ventas WHERE id = $ventaId")->fetchColumn();

prueba('establecimiento SAR repetido se rechaza', fn () => rechaza('ya lo usa', fn () => $tiendas->guardar($suc(['codigo_establecimiento' => '001']))));
prueba('establecimiento que no tiene 3 dígitos se rechaza', fn () => rechaza('3 dígitos', fn () => $tiendas->guardar($suc(['codigo_establecimiento' => '12']))));
prueba('sucursal sin dirección se rechaza', fn () => rechaza('dirección', fn () => $tiendas->guardar($suc(['direccion' => ' ']))));
prueba('crear sucursal: inventario en cero para todos los productos y mínimos copiados', function () use ($tiendas, $suc, $db, &$T4) {
    $T4 = $tiendas->guardar($suc(['copiar_de' => 1]));
    igual((int) $db->query('SELECT COUNT(*) FROM productos')->fetchColumn(), (int) $db->query("SELECT COUNT(*) FROM inventario WHERE tienda_id = $T4")->fetchColumn(), 'filas de inventario');
    igual(0.0, (float) $db->query("SELECT SUM(existencia) FROM inventario WHERE tienda_id = $T4")->fetchColumn(), 'existencia');
    igual((float) $db->query('SELECT minimo FROM inventario WHERE tienda_id = 1 AND producto_id = 2')->fetchColumn(),
        (float) $db->query("SELECT minimo FROM inventario WHERE tienda_id = $T4 AND producto_id = 2")->fetchColumn(), 'mínimo copiado');
});
prueba('sucursal nueva sin CAI: alerta roja y no puede facturar', function () use ($cais, $caja, $fact, $combo, $ADMIN, &$T4) {
    igual(['error'], array_column($cais->alertas($T4, 30, 200), 'nivel'));
    $t = $caja->abrir($T4, $ADMIN, 0);
    rechaza('No hay CAI vigente', fn () => $fact->emitir($T4, $ADMIN, $t, ['items' => [$combo], 'forma_pago' => 'TARJETA']));
    $caja->cerrar($t, $ADMIN, [], '');
});
prueba('CAI con formato inválido se rechaza', fn () => rechaza('formato', fn () => $cais->registrar($cai(['cai' => 'ABC-123']))));
prueba('CAI con fecha límite vencida se rechaza', fn () => rechaza('ya pasó', fn () => $cais->registrar($cai(['fecha_limite' => date('Y-m-d', strtotime('-1 day'))]))));
prueba('CAI con rango invertido se rechaza', fn () => rechaza('Rango inválido', fn () => $cais->registrar($cai(['rango_inicial' => 500, 'rango_final' => 1]))));
prueba('registrar CAI para la caja 001 y la caja 002 (mismo rango, distinto punto de emisión)', function () use ($cais, $cai, $caja, &$T4) {
    $cais->registrar($cai());
    $cais->registrar($cai(['cai' => 'AAAAAA-000002-BBBBBB-000002-CCCCCC-02', 'punto_emision' => '002']));
    igual(['001', '002'], array_column($caja->puntosEmision($T4), 'punto_emision'));
    igual([], $cais->alertas($T4, 30, 200), 'sin alertas');
});
prueba('rango que se cruza con otro CAI de la misma caja se rechaza', fn () => rechaza('se cruza', fn () => $cais->registrar($cai(['cai' => 'AAAAAA-000003-BBBBBB-000003-CCCCCC-03', 'rango_inicial' => 400, 'rango_final' => 900]))));
prueba('el mismo CAI no se registra dos veces', fn () => rechaza('ya está registrado', fn () => $cais->registrar($cai(['punto_emision' => '003']))));
prueba('con varias cajas hay que elegir punto de emisión al abrir turno', fn () => rechaza('varias cajas', fn () => $caja->abrir($T4, $ADMIN, 0)));
prueba('abrir en una caja sin CAI se rechaza', fn () => rechaza('no tiene un CAI vigente', fn () => $caja->abrir($T4, $ADMIN, 0, '009')));
prueba('el turno de la caja 002 factura con el prefijo 004-002', function () use ($caja, $fact, $combo, $numero, $ADMIN, &$T4) {
    $t = $caja->abrir($T4, $ADMIN, 0, '002');
    $r = $fact->emitir($T4, $ADMIN, $t, ['items' => [$combo], 'forma_pago' => 'TARJETA']);
    igual('004-002-01-00000001', $numero($r['venta_id']));
    $caja->cerrar($t, $ADMIN, [], '');
});
prueba('el turno de la caja 001 usa su propio correlativo', function () use ($caja, $fact, $combo, $numero, $ADMIN, &$T4) {
    $t = $caja->abrir($T4, $ADMIN, 0, '001');
    $r = $fact->emitir($T4, $ADMIN, $t, ['items' => [$combo], 'forma_pago' => 'TARJETA']);
    igual('004-001-01-00000001', $numero($r['venta_id']));
    $caja->cerrar($t, $ADMIN, [], '');
});
prueba('no se cambia el establecimiento de una sucursal que ya facturó', fn () => rechaza('ya emitió facturas', fn () => $tiendas->guardar($suc(['id' => $T4, 'codigo_establecimiento' => '009']))));
prueba('sí se pueden editar nombre y dirección', function () use ($tiendas, $suc, $db, &$T4) {
    $tiendas->guardar($suc(['id' => $T4, 'nombre' => 'Power Choluteca Centro']));
    igual('Power Choluteca Centro', $db->query("SELECT nombre FROM tiendas WHERE id = $T4")->fetchColumn());
});
prueba('no se desactiva una sucursal con turno abierto; sin turnos sí', function () use ($tiendas, $caja, $cais, $cai, $ADMIN, &$T4) {
    $t = $caja->abrir($T4, $ADMIN, 0, '001');
    rechaza('turnos de caja abiertos', fn () => $tiendas->alternarActiva($T4));
    $caja->cerrar($t, $ADMIN, [], '');
    igual(false, $tiendas->alternarActiva($T4), 'queda inactiva');
    rechaza('sucursal activa', fn () => $cais->registrar($cai(['cai' => 'AAAAAA-000009-BBBBBB-000009-CCCCCC-09', 'punto_emision' => '005'])));
    igual(true, $tiendas->alternarActiva($T4), 'queda activa');
});
prueba('alerta de CAI por agotarse; desaparece al registrar el siguiente rango de esa caja', function () use ($cais, $cai, $db, &$T4) {
    $db->exec("UPDATE cai SET correlativo_actual = 450 WHERE tienda_id = $T4 AND punto_emision = '001'");
    $a = $cais->alertas($T4, 30, 200);
    igual(['alerta'], array_column($a, 'nivel'));
    igual('001', $a[0]['punto_emision']);
    $cais->registrar($cai(['cai' => 'AAAAAA-000004-BBBBBB-000004-CCCCCC-04', 'rango_inicial' => 501, 'rango_final' => 5000]));
    igual([], $cais->alertas($T4, 30, 200));
});
prueba('al agotarse un CAI la caja sigue con el siguiente rango registrado', function () use ($caja, $fact, $combo, $numero, $db, $ADMIN, &$T4) {
    $db->exec("UPDATE cai SET correlativo_actual = 500 WHERE tienda_id = $T4 AND punto_emision = '001' AND rango_final = 500");
    $t = $caja->abrir($T4, $ADMIN, 0, '001');
    $r = $fact->emitir($T4, $ADMIN, $t, ['items' => [$combo], 'forma_pago' => 'TARJETA']);
    igual('004-001-01-00000501', $numero($r['venta_id']));
    $caja->cerrar($t, $ADMIN, [], '');
});

echo "Configuración: usuarios, parámetros y menús\n";
$usuarios = new UsuariosService($db);
$nuevoId = 0;
$usr = fn (array $d = []) => $d + ['nombre' => 'Ana Cajera', 'email' => 'ana@power.hn', 'rol' => 'CAJERO', 'tienda_id' => $T4, 'clave' => 'Temporal2026'];
$clave = fn (int $id) => $db->query("SELECT password_hash FROM usuarios WHERE id = $id")->fetchColumn();
prueba('cajero sin sucursal se rechaza', fn () => rechaza('debe pertenecer a una sucursal', fn () => $usuarios->guardar($usr(['tienda_id' => '']), $ADMIN)));
prueba('correo repetido se rechaza', fn () => rechaza('ya está registrado', fn () => $usuarios->guardar($usr(['email' => 'CAJA1@power.hn']), $ADMIN)));
prueba('contraseña débil se rechaza', fn () => rechaza('al menos 8', fn () => $usuarios->guardar($usr(['clave' => 'abc123']), $ADMIN)));
prueba('crear cajero de la sucursal nueva con contraseña temporal', function () use ($usuarios, $usr, $clave, $ADMIN, &$nuevoId) {
    $nuevoId = $usuarios->guardar($usr(), $ADMIN);
    igual(true, password_verify('Temporal2026', $clave($nuevoId)));
});
prueba('un administrador siempre queda sin sucursal fija', function () use ($usuarios, $usr, $db, $ADMIN) {
    $id = $usuarios->guardar($usr(['email' => 'admin2@power.hn', 'rol' => 'ADMIN', 'tienda_id' => 1]), $ADMIN);
    igual(null, $db->query("SELECT tienda_id FROM usuarios WHERE id = $id")->fetchColumn());
});
prueba('nadie se quita su propio rol ni se desactiva', fn () => rechaza('No puede desactivarse', fn () => $usuarios->guardar(
    ['id' => $ADMIN, 'nombre' => 'Administrador', 'email' => 'admin@power.hn', 'rol' => 'GERENTE', 'activo' => 1], $ADMIN)));
prueba('debe quedar al menos un administrador activo', function () use ($usuarios, $db, $ADMIN) {
    $db->exec("UPDATE usuarios SET activo = 0 WHERE email = 'admin2@power.hn'");
    rechaza('al menos un administrador', fn () => $usuarios->guardar(
        ['id' => $ADMIN, 'nombre' => 'Administrador', 'email' => 'admin@power.hn', 'rol' => 'ADMIN'], 999));
});
prueba('no se desactiva ni se cambia de sucursal a quien tiene turno abierto', function () use ($usuarios, $caja, $CAJERO, $ADMIN, $T) {
    $t = $caja->abrir($T, $CAJERO, 0);
    $datos = ['id' => $CAJERO, 'nombre' => 'Cajero Morazán', 'email' => 'caja1@power.hn', 'rol' => 'CAJERO'];
    rechaza('turno de caja abierto', fn () => $usuarios->guardar($datos + ['tienda_id' => $T], $ADMIN));
    rechaza('antes de cambiarlo de sucursal', fn () => $usuarios->guardar($datos + ['tienda_id' => 2, 'activo' => 1], $ADMIN));
    $caja->cerrar($t, $CAJERO, [], '');
});
prueba('cambiar la contraseña propia exige la actual y que coincidan', function () use ($usuarios, $clave, &$nuevoId) {
    rechaza('no es correcta', fn () => $usuarios->cambiarPropiaClave($nuevoId, 'equivocada', 'Nueva2026x', 'Nueva2026x'));
    rechaza('no coinciden', fn () => $usuarios->cambiarPropiaClave($nuevoId, 'Temporal2026', 'Nueva2026x', 'Otra2026xx'));
    rechaza('distinta de la actual', fn () => $usuarios->cambiarPropiaClave($nuevoId, 'Temporal2026', 'Temporal2026', 'Temporal2026'));
    $usuarios->cambiarPropiaClave($nuevoId, 'Temporal2026', 'Nueva2026x', 'Nueva2026x');
    igual(true, password_verify('Nueva2026x', $clave($nuevoId)));
});
prueba('el administrador restablece una contraseña olvidada', function () use ($usuarios, $clave, &$nuevoId) {
    $usuarios->restablecerClave($nuevoId, 'Reinicio2026');
    igual(true, password_verify('Reinicio2026', $clave($nuevoId)));
});
$par = fn (array $d = []) => $d + ['cai_alerta_facturas' => '150', 'cai_alerta_dias' => '45', 'fondo_caja_sugerido' => '1,500.00', 'costo_meta' => '32', 'mensaje_factura' => 'Vuelva pronto'];
prueba('parámetro que no es número se rechaza', fn () => rechaza('número entero', fn () => Parametros::guardar($par(['cai_alerta_dias' => 'treinta']))));
prueba('guardar parámetros y leerlos', function () use ($par) {
    Parametros::guardar($par());
    igual(150, Parametros::entero('cai_alerta_facturas'));
    igual('1500.00', Parametros::texto('fondo_caja_sugerido'));
    igual(32, Parametros::entero('costo_meta'));
    rechaza('de 1 a 99', fn () => Parametros::guardar($par(['costo_meta' => '0'])));
    igual('Vuelva pronto', Parametros::texto('mensaje_factura'));
});
prueba('menú de tienda para cajero y gerente de tienda; menú administrativo para oficina central', function () {
    $u = fn (string $rol, ?int $tienda) => ['id' => 9, 'nombre' => 'X', 'rol' => $rol, 'tienda_id' => $tienda];
    igual(['Vender', 'Mesas', 'Turno de caja', 'Facturas'], array_column(Menu::para($u('CAJERO', 1)), 'texto'), 'cajero');
    igual(['Vender', 'Mesas', 'Turno de caja', 'Facturas', 'Mi tienda'], array_column(Menu::para($u('GERENTE', 1)), 'texto'), 'gerente de tienda');
    igual(['Tablero', 'Vender', 'Mesas', 'Turno de caja', 'Facturas', 'Catálogo', 'Abastecimiento'], array_column(Menu::para($u('GERENTE', null)), 'texto'), 'gerente central');
    igual(['Tablero', 'Vender', 'Mesas', 'Turno de caja', 'Facturas', 'Catálogo', 'Abastecimiento', 'Configuración'], array_column(Menu::para($u('ADMIN', null)), 'texto'), 'administrador');
});
prueba('permisos: el catálogo y la configuración son de oficina central', function () {
    $u = fn (string $rol, ?int $tienda) => ['id' => 9, 'nombre' => 'X', 'rol' => $rol, 'tienda_id' => $tienda];
    igual([false, false, true, true], array_map(fn ($p) => Menu::puede($u('GERENTE', 1), $p), ['productos', 'configuracion', 'inventario', 'erp']), 'gerente de tienda');
    igual([true, false], array_map(fn ($p) => Menu::puede($u('GERENTE', null), $p), ['productos', 'configuracion']), 'gerente central');
    igual([false, false, true, true], array_map(fn ($p) => Menu::puede($u('CAJERO', 1), $p), ['inventario', 'erp', 'facturas', 'cuenta']), 'cajero');
    igual(false, Menu::puede($u('ADMIN', null), 'pagina-que-no-existe'), 'página desconocida');
});

echo "Mesas y cuentas en espera\n";
$catM = new CatalogoRepository($db);
$carM = new CarritoService($catM);
$ctas = new CuentasService($db, $carM);
$mesa = fn (string $n) => (int) $db->query("SELECT id FROM mesas WHERE tienda_id = $T AND nombre = '$n'")->fetchColumn();
$fila = fn (int $id) => $db->query("SELECT * FROM cuentas WHERE id = $id")->fetch();
$prod = fn (int $id, int $q = 1) => ['tipo' => 'PRODUCTO', 'producto_id' => $id, 'cantidad' => $q];
$todo = fn (int $id) => array_map(fn ($l) => ['cuenta_linea_id' => $l], array_keys($ctas->lineas($id)));
$totalC = fn (int $id) => $ctas->cotizar($T, $ctas->lineas($id))['resumen']['total'];
$ids = fn (int $id) => array_column($ctas->lineas($id), 'cuenta_linea_id', 'descripcion');
$cta = $turnoM = 0;
prueba('abrir la cuenta de una mesa y agregar otra ronda no factura ni mueve inventario', function () use ($ctas, $db, $mesa, $prod, $totalC, $T, $CAJERO, &$cta) {
    [$v, $e] = [(int) $db->query('SELECT COUNT(*) FROM ventas')->fetchColumn(), existencia($T, 4)];
    $cta = $ctas->guardar($T, $CAJERO, ['mesa_id' => $mesa('Mesa 1'), 'items' => [$prod(4, 2), $prod(14)]]);
    igual($cta, $ctas->guardar($T, $CAJERO, ['cuenta_id' => $cta, 'items' => [$prod(14, 2)]]));
    igual(2 * 13500 + 3 * 5500, $totalC($cta), 'total acumulado');
    igual([$v, $e], [(int) $db->query('SELECT COUNT(*) FROM ventas')->fetchColumn(), existencia($T, 4)]);
});
prueba('dos meseros no abren sin querer dos cuentas en la misma mesa; a propósito sí', function () use ($ctas, $mesa, $prod, $T, $ADMIN) {
    rechaza('ya tiene una cuenta abierta', fn () => $ctas->guardar($T, $ADMIN, ['mesa_id' => $mesa('Mesa 1'), 'items' => [$prod(9)]]));
    $otra = $ctas->guardar($T, $ADMIN, ['mesa_id' => $mesa('Mesa 1'), 'otra' => true, 'nombre' => 'Ana', 'items' => [$prod(9)]]);
    igual('Mesa 1 · Ana', $ctas->obtener($otra, $T)['titulo']);
    $ctas->cancelar($otra, $T, 'Prueba terminada', $ADMIN);
});
prueba('en espera sin mesa exige un nombre; sin artículos no se guarda', function () use ($ctas, $prod, $T, $CAJERO) {
    rechaza('nombre', fn () => $ctas->guardar($T, $CAJERO, ['items' => [$prod(9)]]));
    rechaza('No hay artículos', fn () => $ctas->guardar($T, $CAJERO, ['nombre' => 'Luis', 'items' => []]));
});
prueba('la mesa conserva el precio del momento en que se pidió, aunque luego suba o se desactive', function () use ($ctas, $db, $mesa, $prod, $totalC, $T, $CAJERO) {
    $c = $ctas->guardar($T, $CAJERO, ['mesa_id' => $mesa('Mesa 2'), 'items' => [$prod(5)]]);
    $db->exec('UPDATE productos SET precio_centavos = 99900, activo = 0 WHERE id = 5');
    igual(15000, $totalC($c));
    $db->exec('UPDATE productos SET precio_centavos = 15000, activo = 1 WHERE id = 5');
    $ctas->cancelar($c, $T, 'Prueba terminada', $CAJERO);
});
prueba('la hora feliz vale por la hora del pedido, no por la del pago', function () use ($db, $mesa, $prod, $T, $CAJERO) {
    $db->exec("INSERT INTO promociones (id, nombre, tipo, porcentaje, fecha_inicio, fecha_fin, hora_inicio, hora_fin) VALUES (700, 'Hora feliz', 'PORCENTAJE', 50, '2020-01-01', '2099-01-01', '17:00:00', '18:59:59')");
    $db->exec("INSERT INTO promocion_items (promocion_id, producto_id) VALUES (700, 14)");
    $c2 = new CuentasService($db, new CarritoService(new CatalogoRepository($db)));
    $dia = date('Y-m-d');
    $c = $c2->guardar($T, $CAJERO, ['mesa_id' => $mesa('Mesa 3'), 'items' => [$prod(14, 2)]], new DateTimeImmutable("$dia 18:30"));
    $c2->guardar($T, $CAJERO, ['cuenta_id' => $c, 'items' => [$prod(14)]], new DateTimeImmutable("$dia 20:00"));
    igual(2 * 2750 + 5500, $c2->cotizar($T, $c2->lineas($c))['resumen']['total'], '2 con 50 % y 1 a precio normal');
    $c2->cancelar($c, $T, 'Prueba terminada', $CAJERO);
    $db->exec('DELETE FROM promocion_items WHERE promocion_id = 700');
    $db->exec('DELETE FROM promociones WHERE id = 700');
});
prueba('quitar un artículo guardado exige motivo y queda registrado', function () use ($ctas, $db, $ids, $totalC, $T, $CAJERO, &$cta) {
    $l = $ids($cta)['Pollo Frito 2 piezas'];
    rechaza('motivo', fn () => $ctas->retirar($cta, $T, $l, 1, ' ', $CAJERO));
    rechaza('de 1 a 2', fn () => $ctas->retirar($cta, $T, $l, 3, 'Se equivocó', $CAJERO));
    $ctas->retirar($cta, $T, $l, 1, 'Se equivocó el mesero', $CAJERO);
    igual(13500 + 3 * 5500, $totalC($cta));
    $r = $db->query("SELECT * FROM cuenta_retiros WHERE cuenta_id = $cta")->fetch();
    igual([1, 13500, 'Se equivocó el mesero', $CAJERO], [(int) $r['cantidad'], (int) $r['monto'], $r['motivo'], (int) $r['usuario_id']]);
});
prueba('dividir: cada cuenta queda con lo suyo y la suma no cambia', function () use ($ctas, $ids, $totalC, $T, $CAJERO, &$cta) {
    $antes = $totalC($cta);
    $lineas = $ctas->lineas($cta);
    $cervezas2 = array_key_first(array_filter($lineas, fn ($l) => $l['descripcion'] === 'Cerveza Nacional' && $l['cantidad'] === 2));
    rechaza('al menos un artículo', fn () => $ctas->dividir($cta, $T, array_map(fn ($l) => $l['cantidad'], $lineas), null, '', $CAJERO));
    rechaza('de 1 a 2', fn () => $ctas->dividir($cta, $T, [$cervezas2 => 3], null, '', $CAJERO));
    rechaza('Elija qué', fn () => $ctas->dividir($cta, $T, [], null, '', $CAJERO));
    $b = $ctas->dividir($cta, $T, [$cervezas2 => 1], null, '', $CAJERO);
    igual('Mesa 1 · Cuenta 2', $ctas->obtener($b, $T)['titulo']);
    igual([5500, $antes], [$totalC($b), $totalC($cta) + $totalC($b)]);
    $ctas->dividir($b, $T, [array_key_first($ctas->lineas($b)) => 1], $cta, '', $CAJERO);
    igual([$antes, 'CANCELADA', []], [$totalC($cta), $ctas->obtener($b, $T)['estado'], $ctas->lineas($b)], 'unir de nuevo');
});
prueba('pidió la cuenta: se marca, pasa a la cuenta dividida y se borra al pedir algo más', function () use ($ctas, $prod, $mesa, $T, $T2, $CAJERO) {
    $c = $ctas->guardar($T, $CAJERO, ['mesa_id' => $mesa('Mesa 5'), 'items' => [$prod(14, 2)]]);
    $pidio = fn (int $id) => $ctas->obtener($id, $T)['pidio_en'] !== null;
    igual(false, $pidio($c));
    $ctas->pidioCuenta($c, $T, true);
    igual(true, $pidio($c));
    $b = $ctas->dividir($c, $T, [array_key_first($ctas->lineas($c)) => 1], null, 'Ana', $CAJERO);
    igual(true, $pidio($b), 'la otra parte también espera pagar');
    $ctas->guardar($T, $CAJERO, ['cuenta_id' => $b, 'items' => [$prod(9)]]);
    igual([true, false], [$pidio($c), $pidio($b)], 'solo la que pidió algo más deja de esperar');
    $ctas->pidioCuenta($c, $T, false);
    igual(false, $pidio($c));
    rechaza('no encontrada', fn () => $ctas->pidioCuenta($c, $T2, true));
    $ctas->cancelar($c, $T, 'Prueba terminada', $CAJERO);
    $ctas->cancelar($b, $T, 'Prueba terminada', $CAJERO);
    rechaza('ya se canceló', fn () => $ctas->pidioCuenta($c, $T, true));
});
prueba('mover la cuenta a otra mesa', function () use ($ctas, $mesa, $T, &$cta) {
    $ctas->mover($cta, $T, $mesa('Mesa 7'));
    igual('Mesa 7', $ctas->obtener($cta, $T)['titulo']);
    rechaza('nombre', fn () => $ctas->mover($cta, $T, null));
});
prueba('una sucursal no ve ni toca las cuentas de otra', function () use ($ctas, $prod, $T2, $CAJERO, &$cta) {
    igual(null, $ctas->obtener($cta, $T2));
    rechaza('no encontrada', fn () => $ctas->guardar($T2, $CAJERO, ['cuenta_id' => $cta, 'items' => [$prod(9)]]));
});
prueba('no se cobra una cuenta a la que le agregaron algo mientras tanto, ni omitiendo artículos', function () use ($ctas, $fact, $caja, $prod, $todo, $T, $CAJERO, $ADMIN, &$cta, &$turnoM) {
    $turnoM = $caja->abrir($T, $CAJERO, 0);
    $vista = $todo($cta);
    $ctas->guardar($T, $ADMIN, ['cuenta_id' => $cta, 'items' => [$prod(12)]]);
    rechaza('cambió en otro equipo', fn () => $fact->emitir($T, $CAJERO, $turnoM, ['cuenta_id' => $cta, 'items' => $vista, 'forma_pago' => 'TARJETA']));
    rechaza('cambió en otro equipo', fn () => $fact->emitir($T, $CAJERO, $turnoM, ['cuenta_id' => $cta, 'items' => [...$todo($cta), $todo($cta)[0]], 'forma_pago' => 'TARJETA']));
    igual('ABIERTA', $ctas->obtener($cta, $T)['estado']);
});
prueba('cobrar: factura lo guardado más lo agregado al pagar, descarga inventario y libera la mesa', function () use ($ctas, $db, $fact, $fila, $prod, $todo, $totalC, $mesa, $T, $CAJERO, &$cta, &$turnoM) {
    [$espera, $inv] = [$totalC($cta) + 3500, existencia($T, 14)];
    $r = $fact->emitir($T, $CAJERO, $turnoM, ['cuenta_id' => $cta, 'items' => [...$todo($cta), $prod(9)], 'forma_pago' => 'TARJETA']);
    igual($espera, $r['total']);
    igual([$inv - 3, 'COBRADA', $r['venta_id']], [existencia($T, 14), $fila($cta)['estado'], (int) $fila($cta)['venta_id']]);
    rechaza('ya se cobró', fn () => $fact->emitir($T, $CAJERO, $turnoM, ['cuenta_id' => $cta, 'items' => [$prod(9)], 'forma_pago' => 'TARJETA']));
    igual([], array_values(array_filter($ctas->tablero($T)['mesas'], fn ($m) => (int) $m['id'] === $mesa('Mesa 7')))[0]['cuentas'], 'mesa libre');
});
prueba('dividida la cuenta, cada quien recibe su factura; tercera edad solo en la suya', function () use ($ctas, $fact, $caja, $mesa, $prod, $todo, $T, $CAJERO, &$turnoM) {
    $a = $ctas->guardar($T, $CAJERO, ['mesa_id' => $mesa('Mesa 4'), 'items' => [$prod(4, 2)]]);
    $b = $ctas->dividir($a, $T, [array_key_first($ctas->lineas($a)) => 1], null, 'Don Julio', $CAJERO);
    $fa = $fact->emitir($T, $CAJERO, $turnoM, ['cuenta_id' => $a, 'items' => $todo($a), 'forma_pago' => 'TARJETA']);
    $fb = $fact->emitir($T, $CAJERO, $turnoM, ['cuenta_id' => $b, 'items' => $todo($b), 'forma_pago' => 'TARJETA', 'descuento_legal_id' => 1, 'beneficiario_documento' => '0801195000123']);
    igual([13500, 10125], [$fa['total'], $fb['total']]);
    igual(false, $fa['numero'] === $fb['numero']);
    $caja->cerrar($turnoM, $CAJERO, [], '');
});
prueba('administrar mesas: numeración continua, nombres únicos y no se desactiva una ocupada', function () use ($ctas, $db, $mesa, $prod, $T, $CAJERO) {
    $ctas->agregarMesas($T, 'Mesa', 'VIP', 2);
    igual([true, true], [$mesa('Mesa 9') > 0, $mesa('Mesa 10') > 0]);
    rechaza('Ya existe', fn () => $ctas->editarMesa($mesa('Mesa 9'), $T, 'Mesa 10', 'VIP', 1));
    $c = $ctas->guardar($T, $CAJERO, ['mesa_id' => $mesa('Mesa 9'), 'items' => [$prod(9)]]);
    rechaza('cuenta abierta', fn () => $ctas->alternarMesa($mesa('Mesa 9'), $T));
    $ctas->retirar($c, $T, array_key_first($ctas->lineas($c)), 1, 'Se fue el cliente', $CAJERO);
    igual('CANCELADA', $ctas->obtener($c, $T)['estado'], 'al quedar vacía se libera la mesa');
    $ctas->alternarMesa($mesa('Mesa 9'), $T);
});

echo "Menú grande: promociones, combos y carga desde Excel\n";
$promosS = new PromocionesService($db);
$promo = fn (array $d) => $d + ['nombre' => 'Prueba', 'items_a' => ['K:3'], 'fecha_inicio' => date('Y-m-d'), 'fecha_fin' => date('Y-m-d')];
prueba('una promoción incompleta o fuera de rango no se guarda', function () use ($promosS, $promo) {
    rechaza('sin precio', fn () => $promosS->crear($promo(['tipo' => 'MIX_PRECIO', 'cantidad_n' => '2', 'precio' => ''])));
    rechaza('Lleva N', fn () => $promosS->crear($promo(['tipo' => 'MIX_PRECIO', 'cantidad_n' => '', 'precio' => '100'])));
    rechaza('N debe ser mayor', fn () => $promosS->crear($promo(['tipo' => 'NXM', 'cantidad_n' => '2', 'cantidad_m' => '0'])));
    rechaza('máximo 100', fn () => $promosS->crear($promo(['tipo' => 'PORCENTAJE', 'porcentaje' => '150'])));
    rechaza('artículos premio', fn () => $promosS->crear($promo(['tipo' => 'X_LLEVA_Y', 'porcentaje' => '50'])));
    rechaza('anterior', fn () => $promosS->crear($promo(['tipo' => 'PORCENTAJE', 'porcentaje' => '10', 'fecha_fin' => '2020-01-01'])));
});
prueba('promoción de 18:00 a 02:00: vale a las 21:00 y a la 1:00, no al mediodía', function () use ($promosS, $promo, $db, $T) {
    $id = $promosS->crear($promo(['tipo' => 'PORCENTAJE', 'porcentaje' => '20', 'hora_inicio' => '18:00', 'hora_fin' => '02:00', 'tiendas' => [$T]]));
    $vale = fn (string $h) => in_array($id, array_column((new CatalogoRepository($db))->promocionesVigentes($T, new DateTimeImmutable(date('Y-m-d') . " $h")), 'id'), true);
    igual([true, true, false], [$vale('21:00'), $vale('01:00'), $vale('12:00')]);
    $db->exec("UPDATE promociones SET activa = 0 WHERE id = $id");
});
prueba('un producto desactivado deja de ofrecerse en los combos', function () use ($db, $T) {
    $car = new CarritoService(new CatalogoRepository($db));
    $db->exec('UPDATE productos SET activo = 0 WHERE id = 9');
    rechaza('no pertenecen', fn () => $car->cotizar($T, [['tipo' => 'COMBO', 'combo_id' => 1, 'cantidad' => 1, 'opciones' => [1, 6, 9, 11]]], null));
    $db->exec('UPDATE productos SET activo = 0 WHERE id = 10');
    igual(false, in_array(2, array_column((new CatalogoRepository($db))->combos(), 'id')), 'Combo Pollo sin ninguna bebida disponible');
    $db->exec('UPDATE productos SET activo = 1 WHERE id IN (9, 10)');
});
prueba('un producto que está en un grupo opcional y en otro obligatorio se asigna al que se eligió', function () use ($db, $T) {
    $db->exec("INSERT INTO combos (id, categoria_id, nombre, precio_centavos) VALUES (900, 1, 'Almuerzo', 15000)");
    $db->exec("INSERT INTO combo_grupos (id, combo_id, nombre, min_sel, max_sel, orden) VALUES (901, 900, 'Extra', 0, 1, 1), (902, 900, 'Acompañante', 1, 1, 2)");
    $db->exec("INSERT INTO combo_opciones (grupo_id, producto_id, recargo_centavos) VALUES (901, 6, 2500), (902, 6, 0), (902, 8, 0)");
    $car = new CarritoService(new CatalogoRepository($db));
    $t = fn (array $o) => $car->cotizar($T, [['tipo' => 'COMBO', 'combo_id' => 900, 'cantidad' => 1, 'opciones' => $o]], null)['resumen']['total'];
    igual([15000, 17500], [$t([902 => [6]]), $t([901 => [6], 902 => [8]])]);
    rechaza('Seleccione 1', fn () => $t([901 => [6]]));
    rechaza('de más', fn () => $t([902 => [6, 8]]));
    rechaza('no pertenecen', fn () => $t([902 => [6], 5 => [1]]));
});
prueba('CSV guardado por Excel en Windows (ANSI) conserva los acentos', function () use ($db, $inv) {
    $s = new ProductosService($db, $inv);
    $s->importarCsv(mb_convert_encoding("sku;nombre;categoria;precio;impuesto\nPL-01;Plato típico catracho;Platos fuertes;185,00;G15\n", 'Windows-1252', 'UTF-8'));
    igual('Plato típico catracho', $db->query("SELECT nombre FROM productos WHERE sku = 'PL-01'")->fetchColumn());
});

echo "Recetas: ingredientes y compras por presentación\n";
$rec = new RecetasService($db, $inv);
$ingr = new IngredientesService($db, $inv, $rec);
$prod = new ProductosService($db, $inv, $rec);
$cuentas = new CuentasService($db, new CarritoService(new CatalogoRepository($db)), $rec);
$ID = fn (string $sku) => (int) $db->query('SELECT id FROM productos WHERE sku = ' . $db->quote($sku))->fetchColumn();
$ejemplo = fn (string $f) => (string) file_get_contents(dirname(__DIR__) . "/docs/ejemplos/$f.csv");
$hay = fn (string $sku, string $u) => round(Unidades::deBase(existencia($T, $ID($sku)), $u), 3);
$producto = fn (string $sku) => $db->query('SELECT * FROM productos WHERE sku = ' . $db->quote($sku))->fetch();
$movs = fn (string $ref) => $db->query('SELECT p.sku, m.cantidad FROM inventario_movimientos m JOIN productos p ON p.id = m.producto_id WHERE m.referencia = ' . $db->quote($ref) . ' ORDER BY m.id')->fetchAll();
$GERENTE = (int) $db->query("SELECT id FROM usuarios WHERE email = 'gerente1@power.hn'")->fetchColumn();
$turnoR = $caja->abrir($T, $GERENTE, 0);
$vender = fn (array $items, array $mas = []) => $fact->emitir($T, $GERENTE, $turnoR, ['items' => $items] + $mas);
$lineasDe = fn (array $v) => $db->query("SELECT descripcion, costo FROM venta_lineas WHERE venta_id = {$v['venta_id']} ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
$plato = fn (string $sku, int $n = 1) => ['tipo' => 'PRODUCTO', 'producto_id' => $ID($sku), 'cantidad' => $n];

prueba('cargar los 19 ingredientes desde Excel, con su costo y su mínimo', function () use ($ingr, $ejemplo, $ID, $T, $db) {
    igual(['creados' => 19, 'actualizados' => 0], $ingr->importarCsv($ejemplo('ingredientes')));
    igual(round(9500 / 453.59237, 6), costo($T, $ID('ING-CAR')), 'costo del gramo de carne');
    igual(4535.924, (float) $db->query("SELECT minimo FROM inventario WHERE tienda_id = $T AND producto_id = {$ID('ING-CAR')}")->fetchColumn(), '10 lb en gramos');
    igual(2, count($ingr->presentaciones()[$ID('ING-CAR')]), 'carne por caja y por libra');
});
prueba('volver a cargarlos actualiza y no cambia los costos', function () use ($ingr, $ejemplo, $ID, $T) {
    igual(['creados' => 0, 'actualizados' => 19], $ingr->importarCsv(str_replace('2280.00', '9999.00', $ejemplo('ingredientes'))));
    igual(round(9500 / 453.59237, 6), costo($T, $ID('ING-CAR')));
});
prueba('los ingredientes no salen en la caja ni se pueden facturar', function () use ($db, $ID, $T, $vender, $plato) {
    igual(false, in_array($ID('ING-CAR'), array_column((new CatalogoRepository($db))->productos($T, false), 'id')));
    rechaza('no disponible', fn () => $vender([$plato('ING-CAR')]));
});
prueba('ingrediente nuevo: genera su SKU y no acepta unidades de otra medida', function () use ($ingr, $db) {
    $d = ['nombre' => 'Carne de res', 'unidad_ver' => 'lb', 'minimo' => '5', 'presentaciones' => [['nombre' => 'Paquete', 'trae' => '3', 'unidad' => 'lb']], 'precio' => '300'];
    $id = $ingr->guardar($d);
    igual('ING-CAR2', $db->query("SELECT sku FROM productos WHERE id = $id")->fetchColumn());
    rechaza('Ya existe', fn () => $ingr->guardar($d));
    rechaza('use una de estas unidades', fn () => $ingr->guardar(['nombre' => 'Otro', 'unidad_ver' => 'lb', 'presentaciones' => [['nombre' => 'Galón', 'trae' => '1', 'unidad' => 'galón']]]));
    rechaza('No conozco la unidad', fn () => $ingr->guardar(['nombre' => 'Otro', 'unidad_ver' => 'puñado']));
});
prueba('comprar 2 cajas de 24 lb: entran 48 lb a L 95.00', function () use ($compras, $ingr, $T, $GERENTE, $ID, $hay, $db, $datosCompra) {
    $caja24 = $ingr->presentaciones()[$ID('ING-CAR')][0];
    igual('Caja 24 lb', $caja24['nombre']);
    $id = $compras->crear($T, $GERENTE, $datosCompra('R-1', [['producto_id' => $ID('ING-CAR'), 'presentacion_id' => $caja24['id'], 'cantidad' => 2, 'costo' => 228000, 'tipo_impuesto' => 'EXE']]), true);
    igual(48.0, $hay('ING-CAR', 'lb'));
    igual(9500.0, round(costo($T, $ID('ING-CAR')) * 453.59237, 1));
    igual(456000, (int) $db->query("SELECT total FROM compras WHERE id = $id")->fetchColumn());
});
prueba('comprar sin presentación usa la unidad del ingrediente y promedia el costo', function () use ($compras, $T, $GERENTE, $ID, $hay, $datosCompra) {
    $compras->crear($T, $GERENTE, $datosCompra('R-2', [['producto_id' => $ID('ING-CAR'), 'cantidad' => 12, 'costo' => 10500, 'tipo_impuesto' => 'EXE']]), true);
    igual(60.0, $hay('ING-CAR', 'lb'));
    igual(9700.0, round(costo($T, $ID('ING-CAR')) * 453.59237, 1)); // (48×95 + 12×105) / 60
});
prueba('una presentación de otro producto se rechaza', fn () => rechaza('elija otra vez la presentación', fn () => $compras->crear($T, $GERENTE, $datosCompra('R-3', [
    ['producto_id' => $ID('ING-PAN'), 'presentacion_id' => $ingr->presentaciones()[$ID('ING-CAR')][0]['id'], 'cantidad' => 1, 'costo' => 100]]))));

echo "Recetas: costo y descuento al cobrar\n";
$db->exec("UPDATE inventario SET costo_promedio = ROUND(9500 / 453.59237, 6) WHERE producto_id = {$ID('ING-CAR')}"); // vuelve a L 95/lb: cuadra con docs/RECETAS.md
prueba('cargar 9 recetas desde Excel: los platos dejan de llevar existencia', function () use ($rec, $ejemplo, $GERENTE, $producto, $db, $ID) {
    igual(true, existencia(1, $ID('HAM-CLA')) > 0, 'antes llevaba existencia');
    igual(['recetas' => 9, 'renglones' => 36], $rec->importarCsv($ejemplo('recetas'), $GERENTE));
    igual('0', (string) $producto('HAM-CLA')['controla_stock']);
    igual(0, (int) $db->query("SELECT COUNT(*) FROM inventario WHERE producto_id = {$ID('HAM-CLA')} AND existencia <> 0")->fetchColumn(), 'existencia en todas las tiendas');
    igual('Pasa a receta', $db->query("SELECT motivo FROM inventario_movimientos WHERE producto_id = {$ID('HAM-CLA')} ORDER BY id DESC LIMIT 1")->fetchColumn());
});
prueba('costo de cada plato, contando lo que se pierde al limpiar', function () use ($rec, $T) {
    $c = array_map(fn ($f) => $f['costo'] === null ? null : (int) round($f['costo'] * ($f['tipo'] === 'PREPARACION' ? 28.349523125 : 1)), array_column($rec->lista($T), null, 'sku'));
    igual(['HAM-CLA' => 3765, 'HAM-DOB' => 6460, 'HAM-POL' => 2695, 'ALI-6' => 3170, 'PAP-MED' => 1100, 'PAP-GRA' => 1624, 'REF-MED' => 450, 'REF-GRA' => 700, 'PRE-SAL' => 175],
        array_intersect_key($c, array_flip(['HAM-CLA', 'HAM-DOB', 'HAM-POL', 'ALI-6', 'PAP-MED', 'PAP-GRA', 'REF-MED', 'REF-GRA', 'PRE-SAL'])));
});
prueba('2 hamburguesas y 1 combo: la carne baja una sola vez, 12 oz, con el número de factura', function () use ($vender, $plato, $movs, $lineasDe, $combo) {
    $v = $vender([$plato('HAM-CLA', 2), $combo]);
    $m = array_column(array_filter($movs($v['numero']), fn ($x) => $x['sku'] === 'ING-CAR'), 'cantidad');
    igual(['-340.194'], array_values($m));
    igual(count($movs($v['numero'])), count(array_unique(array_column($movs($v['numero']), 'sku'))), 'un movimiento por ingrediente');
    igual(['Hamburguesa Clásica' => 7530, 'Combo Clásico' => 5315], $lineasDe($v));
});
prueba('falta de material no detiene la venta: queda en negativo', function () use ($hay) {
    igual(-3.0, $hay('ING-PAN', 'u'));
});
$comboAlitas = 0;
prueba('Combo 6 Alitas con papas y refresco: L 47.20; con papas grandes L 52.44', function () use ($db, $ID, $vender, $movs, $lineasDe, $rec, $T, &$comboAlitas) {
    $op = fn (array $skus) => array_combine(array_map($ID, array_keys($skus)), array_map(fn ($r) => ['on' => '1', 'recargo' => $r], $skus));
    $comboAlitas = (new CombosService($db))->guardar(['nombre' => 'Combo 6 Alitas', 'precio' => '185.00', 'categoria_id' => 1, 'grupos' => [
        ['nombre' => 'Alitas', 'min' => 1, 'max' => 1, 'opciones' => $op(['ALI-6' => ''])],
        ['nombre' => 'Acompañante', 'min' => 1, 'max' => 1, 'defecto' => (string) $ID('PAP-MED'), 'opciones' => $op(['PAP-GRA' => '15', 'PAP-MED' => ''])],
        ['nombre' => 'Bebida', 'min' => 1, 'max' => 1, 'opciones' => $op(['REF-MED' => '', 'AGU-500' => ''])],
    ]]);
    $it = fn (array $o) => [['tipo' => 'COMBO', 'combo_id' => $comboAlitas, 'cantidad' => 1, 'opciones' => array_map($ID, $o)]];
    $v = $vender($it(['ALI-6', 'PAP-MED', 'REF-MED']));
    igual(['Combo 6 Alitas' => 4720], $lineasDe($v));
    igual('-6.000', array_column($movs($v['numero']), 'cantidad', 'sku')['ING-ALI']);
    igual(['Combo 6 Alitas' => 5244], $lineasDe($vender($it(['ALI-6', 'PAP-GRA', 'REF-MED']))));
    $c = CombosService::costo(array_column((new CatalogoRepository($db))->combos(), null, 'id')[$comboAlitas], $T, $rec);
    igual([4720, 16087], [(int) round($c['costo']), (int) round($c['precio_sin_isv'])], 'costo en la tarjeta, con las opciones por defecto');
    $antes = existencia($T, $ID('AGU-500'));
    $v = $vender($it(['ALI-6', 'PAP-MED', 'AGU-500']));
    igual([$antes - 1, false], [existencia($T, $ID('AGU-500')), isset(array_column($movs($v['numero']), null, 'sku')['ING-VAM'])], 'con agua baja la botella, no el vaso');
});
prueba('editar un combo cambia precio y opciones y conserva sus grupos', function () use ($db, $ID, &$comboAlitas) {
    $leer = fn () => array_column((new CatalogoRepository($db))->combos(), null, 'id')[$comboAlitas];
    $c = $leer();
    $g = fn (array $x, array $skus) => ['id' => $x['id'], 'nombre' => $x['nombre'], 'min' => 1, 'max' => 1, 'opciones' => array_fill_keys(array_map($ID, $skus), ['on' => '1', 'recargo' => '10'])];
    (new CombosService($db))->guardar(['id' => $comboAlitas, 'nombre' => 'Combo 6 Alitas', 'precio' => '190', 'categoria_id' => 1, 'grupos' => [$g($c['grupos'][0], ['ALI-6']), $g($c['grupos'][2], ['REF-MED', 'REF-GRA'])]]);
    $n = $leer();
    igual([19000, 2], [$n['precio'], count($n['grupos'])]);
    igual([$c['grupos'][0]['id'], $c['grupos'][2]['id']], array_column($n['grupos'], 'id'));
    rechaza('Marque al menos un producto', fn () => (new CombosService($db))->guardar(['id' => $comboAlitas, 'nombre' => 'X', 'precio' => '1', 'categoria_id' => 1, 'grupos' => [['nombre' => 'Vacío']]]));
    rechaza('no se vende', fn () => (new CombosService($db))->guardar(['nombre' => 'X', 'precio' => '1', 'categoria_id' => 1, 'grupos' => [$g($c['grupos'][0], ['ING-CAR'])]]));
});
prueba('un plato sin receta se vende igual, no baja nada y su costo queda pendiente', function () use ($prod, $vender, $plato, $movs, $lineasDe) {
    $prod->guardar(['sku' => 'SOP-01', 'nombre' => 'Sopa de res', 'categoria_id' => 3, 'precio' => '150', 'controla_stock' => '0']);
    $v = $vender([$plato('SOP-01')]);
    igual([[], ['Sopa de res' => null]], [$movs($v['numero']), $lineasDe($v)]);
});
prueba('"No baja nada": no mueve inventario y su costo es cero', function () use ($prod, $vender, $plato, $lineasDe, $rec, $T) {
    $prod->guardar(['sku' => 'SRV-DOM', 'nombre' => 'Servicio a domicilio', 'categoria_id' => 3, 'precio' => '50', 'al_vender' => 'N']);
    igual(['Servicio a domicilio' => 0], $lineasDe($vender([$plato('SRV-DOM')])));
    igual(false, in_array('SRV-DOM', array_column($rec->lista($T), 'sku')), 'no aparece como pendiente de receta');
});

echo "Recetas: reglas que evitan errores\n";
prueba('volver a cargar el menú desde Excel no deshace la receta', function () use ($prod, $producto, $rec, $ID) {
    $prod->importarCsv("sku,nombre,categoria,precio,impuesto\nHAM-CLA,Hamburguesa Clásica,Hamburguesas,125.00,G15\n");
    igual('R', ProductosService::alVender($producto('HAM-CLA')), 'sin la columna');
    $prod->importarCsv("sku,nombre,categoria,precio,impuesto,controla_stock\nHAM-CLA,Hamburguesa Clásica,Hamburguesas,125.00,G15,1\nSRV-DOM,Servicio a domicilio,Pollo,50,G15,0\n");
    igual(['R', 'N', 7], [ProductosService::alVender($producto('HAM-CLA')), ProductosService::alVender($producto('SRV-DOM')), count($rec->obtener($ID('HAM-CLA'))['ingredientes'])]);
    rechaza('se edita en Ingredientes', fn () => $prod->importarCsv("sku,nombre,categoria,precio\nING-CAR,Carne,Pollo,10\n"));
});
prueba('ingrediente repetido, de otra medida, sin cantidad o que es el mismo plato se rechaza', function () use ($rec, $ID, $GERENTE) {
    $g = fn (string $plato, array $i) => $rec->guardar($ID($plato), ['ingredientes' => array_map(fn ($x) => ['ingrediente_id' => $ID($x[0]), 'cantidad' => $x[1], 'unidad' => $x[2], 'se_pierde' => $x[3] ?? 0], $i)], $GERENTE);
    rechaza('dos veces', fn () => $g('SOP-01', [['ING-CAR', 4, 'oz'], ['ING-CAR', 1, 'lb']]));
    rechaza('no se mide en litro', fn () => $g('SOP-01', [['ING-CAR', 1, 'litro']]));
    rechaza('Escriba la cantidad', fn () => $g('SOP-01', [['ING-CAR', 0, 'oz']]));
    rechaza('entre 0 y 95', fn () => $g('SOP-01', [['ING-CAR', 1, 'oz', 100]]));
    rechaza('no lleva existencia', fn () => $g('SOP-01', [['HAM-CLA', 1, 'u']]));
    rechaza('no puede ser ingrediente de sí misma', fn () => $rec->guardar($ID('PRE-SAL'), ['rinde' => '80', 'rinde_unidad' => 'oz', 'ingredientes' => [['ingrediente_id' => $ID('PRE-SAL'), 'cantidad' => 1, 'unidad' => 'oz']]], $GERENTE));
});
prueba('preparaciones en círculo se rechazan', function () use ($rec, $ingr, $ID, $GERENTE) {
    $b = $ingr->guardar(['nombre' => 'Salsa picante', 'tipo' => 'PREPARACION', 'unidad_ver' => 'oz']);
    $rec->guardar($b, ['rinde' => '40', 'rinde_unidad' => 'oz', 'ingredientes' => [['ingrediente_id' => $ID('PRE-SAL'), 'cantidad' => 20, 'unidad' => 'oz']]], $GERENTE);
    rechaza('ya lleva Salsa de la casa', fn () => $rec->guardar($ID('PRE-SAL'), ['rinde' => '80', 'rinde_unidad' => 'oz', 'ingredientes' => [['ingrediente_id' => $b, 'cantidad' => 1, 'unidad' => 'oz']]], $GERENTE));
    igual(round(175 / 2, 1), round($rec->costos(1)[$b] * 28.349523125, 1), 'costo de una preparación que lleva otra');
});
prueba('una cerveza puede ser ingrediente, y entonces no se desactiva ni pierde su existencia', function () use ($prod, $rec, $ID, $GERENTE, $vender, $plato, $T) {
    $m = $prod->guardar(['sku' => 'MIC-01', 'nombre' => 'Michelada', 'categoria_id' => 7, 'precio' => '85', 'impuesto' => 'G18', 'al_vender' => 'R']);
    $rec->guardar($m, ['ingredientes' => [['ingrediente_id' => $ID('CER-NAC'), 'cantidad' => 1, 'unidad' => 'u']]], $GERENTE);
    $antes = existencia($T, $ID('CER-NAC'));
    $vender([$plato('MIC-01'), $plato('CER-NAC')]);
    igual($antes - 2, existencia($T, $ID('CER-NAC')));
    rechaza('ingrediente de Michelada', fn () => $prod->alternar($ID('CER-NAC')));
    rechaza('ingrediente de Michelada', fn () => $prod->guardar(['id' => $ID('CER-NAC'), 'sku' => 'CER-NAC', 'nombre' => 'Cerveza Nacional', 'categoria_id' => 7, 'precio' => '55', 'impuesto' => 'G18', 'al_vender' => 'N']));
});
prueba('un ingrediente en uso no se desactiva', fn () => rechaza('es ingrediente de', fn () => $ingr->alternar($ID('ING-CAR'))));
prueba('no se compra un plato que lleva receta', fn () => rechaza('Compre sus ingredientes', fn () => $compras->crear($T, $GERENTE, $datosCompra('R-9', [['producto_id' => $ID('HAM-CLA'), 'cantidad' => 1, 'costo' => 100]]))));
prueba('volver a "Baja este producto" conserva la receta guardada', function () use ($prod, $producto, $rec, $ID, $T, $vender, $plato, $movs) {
    $d = ['id' => $ID('PAP-GRA'), 'sku' => 'PAP-GRA', 'nombre' => 'Papas Grandes', 'categoria_id' => 4, 'precio' => '60'];
    $prod->guardar($d + ['al_vender' => 'P']);
    $v = $vender([$plato('PAP-GRA')]);
    igual(['PAP-GRA'], array_column($movs($v['numero']), 'sku'));
    igual(3, count($rec->obtener($ID('PAP-GRA'))['ingredientes']));
    $prod->guardar($d + ['al_vender' => 'R']);
    igual(['ING-PAP', 'ING-ACE', 'ING-BOL'], array_column($movs($vender([$plato('PAP-GRA')])['numero']), 'sku'));
});
prueba('Excel de recetas con un error no guarda ninguna', function () use ($rec, $GERENTE, $ID) {
    rechaza('no existe "ING-XXX"', fn () => $rec->importarCsv("plato,ingrediente,cantidad,unidad\nSOP-01,ING-CAR,4,oz\nSOP-01,ING-XXX,1,u\n", $GERENTE));
    rechaza('no se mide en u', fn () => $rec->importarCsv("plato,ingrediente,cantidad,unidad\nSOP-01,ING-PAP,4,oz\nAlitas BBQ (6),ING-BBQ,1,u\n", $GERENTE));
    igual([0, 3], [count($rec->obtener($ID('SOP-01'))['ingredientes']), count($rec->obtener($ID('ALI-6'))['ingredientes'])]);
});

echo "Recetas: tandas, merma y conteo físico\n";
prueba('media tanda de salsa: bajan los ingredientes y sube la salsa con su costo', function () use ($rec, $T, $ID, $GERENTE, $hay) {
    $db = $GLOBALS['db'];
    $antes = [$hay('ING-MAY', 'lb'), $hay('ING-PEP', 'oz')];
    $db->exec("UPDATE inventario SET existencia = 0 WHERE producto_id = {$ID('PRE-SAL')}");
    $r = $rec->producir($T, $ID('PRE-SAL'), 0.5, Unidades::aBase(35, 'oz'), 'Se pegó un poco', $GERENTE);
    igual([7000, 35.0, $antes[0] - 1.5, $antes[1] - 4], [$r['costo'], $hay('PRE-SAL', 'oz'), $hay('ING-MAY', 'lb'), $hay('ING-PEP', 'oz')]);
    igual(200.0, round(costo($T, $ID('PRE-SAL')) * 28.349523125, 1), 'salió menos, así que la onza cuesta más');
    igual(true, in_array('Mayonesa', $r['cortos']), 'avisa qué quedó en negativo');
    rechaza('cuántas tandas', fn () => $rec->producir($T, $ID('PRE-SAL'), 0, 1, '', $GERENTE));
    rechaza('Elija una preparación', fn () => $rec->producir($T, $ID('HAM-CLA'), 1, 1, '', $GERENTE));
});
prueba('quitar un plato ya preparado: su material sale como merma; sin preparar no baja nada', function () use ($cuentas, $T, $GERENTE, $plato, $movs, $db) {
    $id = $cuentas->guardar($T, $GERENTE, ['nombre' => 'Merma', 'items' => [$plato('ALI-6', 3)]]);
    $linea = array_key_first($cuentas->lineas($id));
    $cuentas->retirar($id, $T, $linea, 1, 'Error al anotar', $GERENTE);
    igual([], $movs("CUENTA #$id"));
    igual([6.0, 3170], [(float) $cuentas->material($id, $T, $linea, 1)['baja'][0]['cantidad'], (int) round($cuentas->material($id, $T, $linea, 1)['costo'])]);
    $cuentas->retirar($id, $T, $linea, 1, 'Se cayó al piso', $GERENTE, true);
    igual(['ING-ALI' => '-6.000', 'ING-BBQ' => '-56.699', 'ING-CAJ' => '-1.000'], array_column($movs("CUENTA #$id"), 'cantidad', 'sku'));
    igual('MERMA|Alitas BBQ (6): Se cayó al piso', $db->query("SELECT CONCAT(tipo, '|', motivo) FROM inventario_movimientos WHERE referencia = 'CUENTA #$id' LIMIT 1")->fetchColumn());
    igual([[0, null], [1, 3170]], array_map(fn ($r) => [(int) $r['preparado'], $r['costo']], $db->query("SELECT preparado, costo FROM cuenta_retiros WHERE cuenta_id = $id ORDER BY id")->fetchAll()));
});
prueba('cancelar una cuenta ya servida: un solo movimiento de merma por ingrediente', function () use ($cuentas, $T, $GERENTE, $plato, $movs, $combo, $db) {
    $id = $cuentas->guardar($T, $GERENTE, ['nombre' => 'Se fue', 'items' => [$plato('HAM-CLA', 2), $combo]]);
    $cuentas->cancelar($id, $T, 'Se fueron sin pagar', $GERENTE, true);
    $m = $movs("CUENTA #$id");
    igual([1, '-340.194'], [count(array_filter($m, fn ($x) => $x['sku'] === 'ING-CAR')), array_column($m, 'cantidad', 'sku')['ING-CAR']]);
    igual(2, (int) $db->query("SELECT COUNT(*) FROM cuenta_retiros WHERE cuenta_id = $id AND preparado = 1 AND costo > 0")->fetchColumn());
});
prueba('plato devuelto: la merma se registra por plato', function () use ($rec, $T, $ID, $GERENTE, $hay) {
    $antes = $hay('ING-ALI', 'u');
    igual(6340, (int) round($rec->botarPlato($T, $ID('ALI-6'), 2, 'Devuelto', $GERENTE)));
    igual($antes - 12, $hay('ING-ALI', 'u'));
    rechaza('motivo', fn () => $rec->botarPlato($T, $ID('ALI-6'), 1, ' ', $GERENTE));
    rechaza('no tiene receta', fn () => $rec->botarPlato($T, $ID('SOP-01'), 1, 'Devuelto', $GERENTE));
});
prueba('conteo físico: aplica la diferencia aunque se venda entre la revisión y el cierre', function () use ($inv, $enTx, $T, $ID, $GERENTE, $hay, $vender, $plato, $db) {
    $sistema = existencia($T, $ID('ING-CAR'));
    $contado = $sistema - Unidades::aBase(2.5, 'lb');
    $vender([$plato('HAM-CLA')]); // 4 oz más entre contar y cerrar
    $enTx(fn () => $inv->cerrarConteo($T, [$ID('ING-CAR') => $contado - $sistema, $ID('ING-PAN') => 0], 'CONTEO 1', 'Conteo físico', $GERENTE));
    igual(round($contado - 113.398, 3), existencia($T, $ID('ING-CAR')));
    igual(1, (int) $db->query("SELECT COUNT(*) FROM inventario_movimientos WHERE referencia = 'CONTEO 1' AND tipo = 'AJUSTE'")->fetchColumn(), 'lo que cuadra no genera movimiento');
});
prueba('reporte de costos: % sobre lo cobrado sin ISV, merma por plato y faltantes del conteo', function () use ($db, $T) {
    $r = new CostosReporte($db);
    $hoy = date('Y-m-d');
    $p = array_column($r->platos($T, $hoy, $hoy), null, 'nombre');
    igual([true, true], [isset($p['Combo 6 Alitas']), isset($p['Hamburguesa Clásica'])]);
    $suma = $db->query("SELECT SUM(l.costo) c, SUM(l.total / IF(l.tipo_impuesto = 'G15', 1.15, IF(l.tipo_impuesto = 'G18', 1.18, 1))) v FROM venta_lineas l JOIN ventas v ON v.id = l.venta_id WHERE v.tienda_id = $T AND v.estado = 'EMITIDA' AND l.costo > 0")->fetch();
    igual([(int) $suma['c'], round((float) $suma['v'], 1)], [array_sum(array_column($p, 'costo')), round(array_sum(array_column($r->platos($T, $hoy, $hoy), 'venta')), 1)]);
    igual(true, in_array('Sopa de res', array_column($r->sinCosto($T, $hoy, $hoy), 'nombre')), 'plato sin receta se avisa aparte');
    igual(false, in_array('Servicio a domicilio', array_column($r->sinCosto($T, $hoy, $hoy), 'nombre')), '"No baja nada" no es un pendiente');
    $m = array_column($r->merma($T, $hoy, $hoy), null, 'que');
    igual([3170, 'Se cayó al piso'], [(int) round($m['Alitas BBQ (6)']['costo']), $m['Alitas BBQ (6)']['motivo']]);
    igual([6340, 'Devuelto'], [(int) round($m['2 × Alitas BBQ (6)']['costo']), $m['2 × Alitas BBQ (6)']['motivo']]);
    igual('Se fueron sin pagar', array_values(array_filter($m, fn ($x) => str_ends_with($x['que'], 'completa')))[0]['motivo']);
    $total = (float) $db->query("SELECT SUM(-cantidad * costo_unitario) FROM inventario_movimientos WHERE tipo = 'MERMA' AND tienda_id = $T")->fetchColumn();
    igual(round($total), round(array_sum(array_column($r->merma($T, $hoy, $hoy), 'costo'))), 'la merma suma igual que el kárdex');
    igual([['Carne molida', -23750]], array_map(fn ($c) => [$c['nombre'], (int) round($c['costo'])], $r->conteos($T, $hoy, $hoy)), '2.5 lb de carne a L 95');
});
prueba('el kárdex de un ingrediente cuadra después de todo', function () use ($inv, $T, $ID) {
    foreach (['ING-CAR', 'ING-ALI', 'ING-PAP', 'ING-REF'] as $sku) {
        $k = $inv->kardex($T, $ID($sku), 1000);
        $ultimo = end($k);
        igual(0.0, abs(round($ultimo['saldo'] - (float) $ultimo['cantidad'], 3)), "saldo inicial de $sku");
    }
});

echo "\n$ok/" . ($ok + $fallos) . " pruebas de integración OK\n";
exit($fallos ? 1 : 0);
