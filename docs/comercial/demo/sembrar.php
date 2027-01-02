<?php
/**
 * Llena una base recién creada con un negocio de ejemplo y guarda los costos de su plato estrella en cifras.json.
 * Uso: DB_DSN=... DB_USER=... DB_PASS=... php docs/comercial/demo/sembrar.php pizzeria
 * No lo use en la base de un cliente: desactiva el menú que haya y agrega ventas de ejemplo.
 */
declare(strict_types=1);
require dirname(__DIR__, 3) . '/src/bootstrap.php';

use App\Caja\CajaService;
use App\Catalogo\{CatalogoRepository, CombosService, ProductosService, PromocionesService};
use App\Inventario\{IngredientesService, InventarioService, RecetasService, Unidades};
use App\Support\Database;
use App\Ventas\{CarritoService, CuentasService, FacturacionService};

$negocios = require __DIR__ . '/negocios.php';
$tipo = $argv[1] ?? '';
$n = $negocios[$tipo] ?? exit('Escriba el tipo: ' . implode(', ', array_keys($negocios)) . "\n");
$db = Database::pdo();
if ((int) $db->query('SELECT COUNT(*) FROM ventas')->fetchColumn()) {
    exit("Esta base ya tiene ventas. Use una base nueva.\n");
}
mt_srand(11);
$inv = new InventarioService($db);
$rec = new RecetasService($db, $inv);
$ing = new IngredientesService($db, $inv, $rec);
$carrito = new CarritoService(new CatalogoRepository($db));

$db->prepare('UPDATE tiendas SET nombre = ? WHERE id = 1')->execute([$n['nombre']]);
$db->exec("UPDATE usuarios SET nombre = 'Karla' WHERE email = 'caja1@power.hn'");
$db->exec("UPDATE usuarios SET nombre = 'Marvin' WHERE email = 'gerente1@power.hn'");
$g = (int) $db->query("SELECT id FROM usuarios WHERE email = 'gerente1@power.hn'")->fetchColumn();
$k = (int) $db->query("SELECT id FROM usuarios WHERE email = 'caja1@power.hn'")->fetchColumn();
if ($n['menu'] !== null) {
    foreach (['productos SET activo = 0', 'combos SET activo = 0', 'promociones SET activa = 0'] as $s) {
        $db->exec("UPDATE $s");
    }
    (new ProductosService($db, $inv))->importarCsv($n['menu']);
    // Lo importado vuelve a quedar activo aunque su código ya existiera en los datos de demostración
    $skus = array_map(fn ($l) => strtok($l, ','), array_slice(explode("\n", trim($n['menu'])), 1));
    $db->prepare('UPDATE productos SET activo = 1 WHERE sku IN (' . implode(',', array_fill(0, count($skus), '?')) . ')')->execute($skus);
}
$ing->importarCsv($n['ingredientes']);
$rec->importarCsv($n['recetas'], $g);
$ids = fn (): array => array_map('intval', array_column($db->query('SELECT sku, id FROM productos WHERE activo = 1')->fetchAll(), 'id', 'sku'));
$ID = $ids();
foreach ($n['costo'] ?? [] as $sku => $l) {
    $db->prepare('UPDATE inventario SET costo_promedio = ? WHERE producto_id = ?')->execute([$l * 100, $ID[$sku]]);
}
// Existencia para un par de semanas
foreach ($db->query("SELECT p.id, p.unidad_base, p.tipo, COALESCE(i.costo_promedio, 0) costo, COALESCE(i.minimo, 0) minimo FROM productos p LEFT JOIN inventario i ON i.producto_id = p.id AND i.tienda_id = 1
                     WHERE p.activo = 1 AND p.controla_stock = 1 AND p.tipo <> 'PREPARACION'")->fetchAll() as $p) {
    $inv->entradaConCosto(1, (int) $p['id'], max((float) $p['minimo'], 20.0) * 14, (float) $p['costo'], 'COMPRA', 'COMPRA DE EJEMPLO', $g);
}
foreach ($n['tandas'] ?? [] as $sku => [$tandas, $salio, $u]) {
    $rec->producir(1, $ID[$sku], $tandas, Unidades::aBase($salio, $u), '', $g);
}
$cat = fn (string $nombre): int => (int) $db->query('SELECT id FROM categorias WHERE nombre = ' . $db->quote($nombre))->fetchColumn();
$COMBO = [];
foreach ($n['combos'] ?? [] as [$nombre, $desc, $precio, $categoria, $grupos]) {
    $COMBO[$nombre] = (new CombosService($db))->guardar(['nombre' => $nombre, 'descripcion' => $desc, 'precio' => $precio, 'categoria_id' => $cat($categoria),
        'tipo_impuesto' => $tipo === 'bar' ? 'G18' : 'G15',
        'grupos' => array_map(fn ($x) => ['nombre' => $x[0], 'min' => $x[1], 'max' => $x[1],
            'opciones' => array_combine(array_map(fn ($s) => $ID[$s], array_keys($x[2])), array_map(fn ($r) => ['on' => 1, 'recargo' => $r], $x[2]))], $grupos)]);
}
foreach ($n['promos'] ?? [] as $p) {
    (new PromocionesService($db))->crear($p + ['items_a' => array_map(fn ($s) => 'P:' . $ID[$s], $p['items']), 'fecha_inicio' => date('Y-m-d', time() - 30 * 86400), 'fecha_fin' => date('Y-m-d', time() + 90 * 86400)]);
}

// Dos semanas de ventas con sus horas fuertes
$turno = (new CajaService($db))->abrir(1, $k, 100000);
$fac = new FacturacionService($db, $carrito);
$horas = ['comida-rapida' => [11 => 4, 12 => 9, 13 => 8, 14 => 4, 17 => 4, 18 => 7, 19 => 8, 20 => 5], 'restaurante' => [8 => 3, 11 => 4, 12 => 9, 13 => 9, 14 => 5, 18 => 5, 19 => 8, 20 => 6],
    'pizzeria' => [12 => 4, 13 => 4, 17 => 4, 18 => 8, 19 => 11, 20 => 9, 21 => 4], 'cafeteria' => [7 => 8, 8 => 11, 9 => 7, 10 => 4, 14 => 4, 15 => 7, 16 => 8, 17 => 4], 'bar' => [17 => 4, 18 => 6, 19 => 8, 20 => 11, 21 => 12, 22 => 8]][$tipo];
$reloj = [];
foreach ($horas as $h => $peso) {
    array_push($reloj, ...array_fill(0, $peso, $h));
}
$vende = array_values(array_intersect_key($ID, array_flip($db->query("SELECT sku FROM productos WHERE activo = 1 AND tipo = 'VENTA' AND vendible_solo = 1")->fetchAll(PDO::FETCH_COLUMN))));
for ($i = 0; $i < 160; $i++) {
    $items = [['tipo' => 'PRODUCTO', 'producto_id' => mt_rand(0, 2) ? $ID[$n['estrella']] : $vende[mt_rand(0, count($vende) - 1)], 'cantidad' => 1 + (mt_rand(0, 3) === 0 ? 1 : 0)],
        ['tipo' => 'PRODUCTO', 'producto_id' => $vende[mt_rand(0, count($vende) - 1)], 'cantidad' => 1]];
    $v = $fac->emitir(1, $k, $turno, ['items' => $items]);
    $db->prepare("UPDATE ventas SET fecha = TIMESTAMP(CURDATE() - INTERVAL ? DAY, MAKETIME(?, ?, 0)) WHERE id = ?")->execute([mt_rand(1, 14), $reloj[mt_rand(0, count($reloj) - 1)], mt_rand(0, 59), $v['venta_id']]);
}

foreach ($n['existencia'] ?? [] as $sku => $hay) {
    $db->prepare('UPDATE inventario SET existencia = ? WHERE tienda_id = 1 AND producto_id = ?')->execute([$hay, $ID[$sku]]);
}

// Cuentas abiertas
$cu = new CuentasService($db, $carrito);
$mesa = fn (string $x): int => (int) $db->query("SELECT id FROM mesas WHERE tienda_id = 1 AND nombre = '$x'")->fetchColumn();
$abre = function (array $d, array $items, int $min, ?int $u = null) use ($cu, $ID, $COMBO, $db, $k): int {
    $l = [];
    foreach ($items as $s => $c) {
        $l[] = isset($COMBO[$s]) ? ['tipo' => 'COMBO', 'combo_id' => $COMBO[$s], 'cantidad' => 1, 'opciones' => array_map(fn ($o) => $ID[$o], $c)] : ['tipo' => 'PRODUCTO', 'producto_id' => $ID[$s], 'cantidad' => $c];
    }
    $id = $cu->guardar(1, $u ?? $k, $d + ['items' => $l]);
    $db->exec("UPDATE cuentas SET abierta_en = NOW() - INTERVAL $min MINUTE WHERE id = $id");
    return $id;
};
if ($tipo === 'restaurante') {
    $abre(['mesa_id' => $mesa('Mesa 1')], ['CAR-01' => 2, 'ENT-01' => 1], 48);
    $abre(['mesa_id' => $mesa('Mesa 3')], ['MAR-03' => 1, 'CAR-03' => 1, 'CER-01' => 2, 'POS-01' => 1], 72);
    $abre(['mesa_id' => $mesa('Mesa 4'), 'nombre' => 'Ana'], ['ENS-01' => 1], 25, $g);
    $abre(['mesa_id' => $mesa('Mesa 4'), 'nombre' => 'Luis', 'otra' => true], ['CAR-03' => 1], 25, $g);
    $abre(['mesa_id' => $mesa('Mesa 6')], ['SOP-02' => 2], 14);
} elseif ($tipo === 'pizzeria') {
    $abre(['nombre' => 'Carlos, para llevar'], ['PIZ-SUP' => 1, 'BEB-2LT' => 1], 22);
    $abre(['nombre' => 'Doña Elsa, para llevar'], ['Pizza Mitad y Mitad' => ['MIT-PEP', 'MIT-HAW'], 'ENT-PAN' => 1], 14);
    $abre(['nombre' => 'Oficina Lima'], ['PIZ-PEP' => 3, 'BEB-2LT' => 2], 6);
    $abre(['mesa_id' => $mesa('Mesa 2')], ['PIZ-HAW' => 1, 'CER-NAC' => 2], 35);
} elseif ($tipo === 'bar') {
    $abre(['mesa_id' => $mesa('Mesa 1')], ['Cubetazo de 6' => ['CER-NAC', 'CER-NAC', 'CER-NAC', 'CER-NAC', 'CER-IMP', 'CER-IMP'], 'BOQ-MIX' => 1], 55);
    $abre(['mesa_id' => $mesa('Mesa 5')], ['COC-MIC' => 3, 'CER-NAC' => 4, 'BOQ-ALI' => 1], 96);
    $abre(['mesa_id' => $mesa('Barra 1'), 'nombre' => 'Josué'], ['LIC-TEQ' => 2], 20);
}

// Costos del plato estrella, tal como los calcula el sistema
$pid = $ID[$n['estrella']];
[$baja, $costo] = $rec->gasto(1, [$pid], 1);
$plato = array_values(array_filter($rec->lista(1), fn ($f) => (int) $f['id'] === $pid))[0];
$partes = [];
foreach ($baja as $id => $cant) {
    $a = $db->query("SELECT p.sku, p.nombre, p.unidad_base, i.costo_promedio c FROM productos p JOIN inventario i ON i.producto_id = p.id AND i.tienda_id = 1 WHERE p.id = $id")->fetch();
    $partes[$a['sku']] = ['nombre' => $a['nombre'], 'cantidad' => Unidades::enCocina($cant, $a['unidad_base']), 'costo' => round($cant * (float) $a['c'] / 100, 2)];
}
$archivo = __DIR__ . '/cifras.json';
$cifras = is_file($archivo) ? json_decode((string) file_get_contents($archivo), true) : [];
$cifras[$tipo] = ['plato' => $plato['nombre'], 'precio' => $plato['precio'] / 100, 'impuesto' => $plato['tipo_impuesto'], 'sin_isv' => round($plato['precio_sin_isv'] / 100, 2),
    'costo' => round($costo / 100, 2), 'queda' => round(($plato['precio_sin_isv'] - $costo) / 100, 2), 'pct' => round($costo / $plato['precio_sin_isv'] * 100, 1), 'partes' => $partes];
file_put_contents($archivo, json_encode($cifras, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
echo "$tipo: {$plato['nombre']} cuesta L {$cifras[$tipo]['costo']} ({$cifras[$tipo]['pct']} %) y quedan L {$cifras[$tipo]['queda']}\n";
