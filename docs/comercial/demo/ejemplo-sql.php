<?php
/**
 * Escribe database/power_pos_con_datos.sql: un restaurante de ejemplo con usuarios, menú, recetas, compras,
 * dos semanas de ventas, caja y mesas abiertas. Todo se registra con los servicios del sistema, para que
 * facturas, inventario y cierres cuadren. Al importarlo, las fechas se corren al día de hoy.
 *
 * Uso, con una base NUEVA y vacía:  DB_DSN=... php local/preparar.php && DB_DSN=... php docs/comercial/demo/ejemplo-sql.php
 */
declare(strict_types=1);
$raiz = dirname(__DIR__, 3);
require "$raiz/src/bootstrap.php";

use App\Caja\CajaService;
use App\Catalogo\{CatalogoRepository, CombosService, ProductosService};
use App\Compras\ComprasService;
use App\Inventario\{IngredientesService, InventarioService, RecetasService, Unidades};
use App\Support\Database;
use App\Ventas\{CarritoService, CuentasService, FacturacionService};

$db = Database::pdo();
if ((int) $db->query('SELECT COUNT(*) FROM ventas')->fetchColumn()) {
    exit("Esta base ya tiene ventas. Use una base nueva.\n");
}
mt_srand(5);
const HOY_HORA = '15:00:00';
$hoy = date('Y-m-d');
/** Pone el reloj de MySQL en un día (0 = hoy, -1 = ayer) y hora: NOW() y las fechas por defecto lo siguen. */
$reloj = function (int $dia, int $minuto) use ($db, $hoy): DateTimeImmutable {
    $t = (new DateTimeImmutable($hoy))->modify("$dia day")->setTime(0, $minuto);
    $db->exec('SET timestamp = ' . $t->getTimestamp());
    return $t;
};
$uno = fn (string $sql) => $db->query($sql)->fetchColumn();
$azar = fn (array $x) => $x[mt_rand(0, count($x) - 1)];

$inv = new InventarioService($db);
$rec = new RecetasService($db, $inv);
$ing = new IngredientesService($db, $inv, $rec);
$carrito = new CarritoService(new CatalogoRepository($db));
$cu = new CuentasService($db, $carrito);
$fac = new FacturacionService($db, $carrito);
$caja = new CajaService($db);
$compras = new ComprasService($db, $inv);

// ---------- Empresa, una sola sucursal y usuarios ----------
$reloj(-21, 8 * 60);
foreach (['DELETE FROM inventario_movimientos', 'DELETE FROM inventario WHERE tienda_id > 1', 'DELETE FROM cai WHERE tienda_id > 1', 'DELETE FROM tiendas WHERE id > 1',
    'UPDATE inventario SET existencia = 0, minimo = 0', "UPDATE empresa SET razon_social = 'Restaurante de Ejemplo S. de R.L.', nombre_comercial = 'Su Restaurante'",
    "UPDATE tiendas SET nombre = 'Su Restaurante'", "UPDATE usuarios SET nombre = 'Karla Mejía' WHERE email = 'caja1@power.hn'",
    "UPDATE usuarios SET nombre = 'Marvin Zelaya' WHERE email = 'gerente1@power.hn'",
    "INSERT INTO usuarios (tienda_id, nombre, email, password_hash, rol) SELECT 1, 'Josué Paz', 'mesero1@power.hn', password_hash, 'CAJERO' FROM usuarios WHERE email = 'caja1@power.hn'",
    "INSERT INTO usuarios (tienda_id, nombre, email, password_hash, rol) SELECT 1, 'Daniela Cruz', 'mesero2@power.hn', password_hash, 'CAJERO' FROM usuarios WHERE email = 'caja1@power.hn'",
    "UPDATE categorias SET nombre = 'Cervezas y cocteles' WHERE id = 7",
    "UPDATE promociones SET fecha_inicio = DATE_SUB(CURDATE(), INTERVAL 30 DAY)", 'UPDATE promociones SET activa = 0 WHERE id = 2'] as $s) {
    $db->exec($s);
}
$U = array_map('intval', $db->query('SELECT email, id FROM usuarios')->fetchAll(PDO::FETCH_KEY_PAIR));
[$gerente, $cajera] = [$U['gerente1@power.hn'], $U['caja1@power.hn']];
$meseros = [$U['mesero1@power.hn'], $U['mesero2@power.hn']];

// ---------- Menú, ingredientes y recetas ----------
$ej = fn (string $f): string => (string) file_get_contents("$raiz/docs/ejemplos/$f.csv");
$menu = strtr($ej('menu_restaurante'), ['Postres del día' => 'Postres', 'Bebidas frías' => 'Bebidas']);
$menu = preg_replace('/^BEB-0[78]F.*\n/m', '', $menu);              // ya están el refresco de máquina y el agua
$menu = preg_replace('/^(CER-0[2-7],.*,G18,1),1,/m', '$1,0,', $menu); // los cocteles no llevan existencia propia
(new ProductosService($db, $inv))->importarCsv($menu);
$ing->importarCsv(rtrim($ej('ingredientes')) . "\n" . <<<CSV
    ING-ASA,Carne para asar,lb,10,Libra,1,lb,120.00,EXE,
    ING-LOM,Lomito de res,lb,5,Libra,1,lb,185.00,EXE,
    ING-PZA,Pieza de pollo,u,30,Bolsa de 50,50,u,600.00,EXE,
    ING-CHO,Chorizo,u,20,Paquete de 10,10,u,90.00,G15,
    ING-CAM,Camarón,lb,4,Bolsa 5 lb,5,lb,900.00,EXE,
    ING-TIL,Filete de tilapia,lb,4,Caja 10 lb,10,lb,800.00,EXE,
    ING-QFR,Queso fresco,lb,4,Libra,1,lb,65.00,EXE,
    ING-CRE,Crema,lb,3,Libra,1,lb,50.00,EXE,
    ING-HUE,Huevo,u,60,Cartón de 30,30,u,135.00,EXE,
    ING-ARR,Arroz,lb,15,Saco 100 lb,100,lb,1300.00,EXE,
    ING-FRI,Frijoles,lb,15,Saco 100 lb,100,lb,1600.00,EXE,
    ING-MAN,Manteca,lb,3,Libra,1,lb,30.00,G15,
    ING-PLA,Plátano maduro,u,30,Unidad,1,u,5.00,EXE,
    ING-TOR,Tortilla de maíz,u,100,Ciento,100,u,100.00,EXE,
    ING-HAR,Tortilla de harina,u,30,Paquete de 10,10,u,35.00,G15,
    ING-LIM,Limón,u,40,Ciento,100,u,150.00,EXE,
    ING-CEB,Cebolla,lb,6,Libra,1,lb,14.00,EXE,
    ING-AZU,Azúcar,lb,5,Bolsa 5 lb,5,lb,70.00,EXE,
    ING-CAF,Café molido,lb,2,Libra,1,lb,110.00,EXE,
    ING-LCH,Leche,litro,6,Caja 12 litros,12,litro,330.00,EXE,
    ING-PST,Espagueti,lb,5,Caja 20 lb,20,lb,440.00,G15,
    ING-STO,Salsa de tomate,lb,5,Lata 6 lb,6,lb,150.00,G15,
    PRE-FRI,Frijoles fritos,oz,80,,,,,,PREPARACION
    CSV);
$recetas = ['DES-01' => 'ING-HUE 2 u, PRE-FRI 4 oz, ING-QFR 1.5 oz, ING-CRE 1 oz, ING-PLA 0.5 u, ING-TOR 3 u', 'DES-02' => 'ING-HAR 1 u, PRE-FRI 3 oz, ING-QFR 0.5 oz, ING-CRE 0.5 oz',
    'DES-03' => 'ING-HAR 1 u, PRE-FRI 3 oz, ING-QFR 0.5 oz, ING-CRE 0.5 oz, ING-HUE 1 u', 'DES-04' => 'ING-HAR 1 u, PRE-FRI 3 oz, ING-QFR 0.5 oz, ING-CRE 0.5 oz, ING-HUE 1 u, ING-ASA 2 oz',
    'CAR-01' => 'ING-ASA 6 oz, ING-CHO 1 u, ING-QFR 1.5 oz, ING-CRE 1 oz, ING-ARR 3 oz, PRE-FRI 4 oz, ING-PLA 0.5 u, ING-TOR 3 u, ING-TOM 1.5 oz',
    'CAR-02' => 'ING-ASA 10 oz, PRE-FRI 4 oz, ING-PLA 0.5 u, ING-TOR 3 u, ING-CEB 1 oz', 'CAR-03' => 'ING-LOM 8 oz, ING-PAP 8 oz, ING-ARR 3 oz, ING-LEC 2 oz',
    'AVE-01' => 'ING-POL 8 oz, ING-ARR 4 oz, ING-LEC 2 oz, ING-TOM 2 oz', 'AVE-02' => 'ING-PZA 2 u, ING-ACE 30 ml, ING-PLA 1 u', 'POL-2PZ' => 'ING-PZA 2 u, ING-ACE 30 ml, ING-CAJ 1 u',
    'MAR-02' => 'ING-TIL 8 oz, ING-ARR 4 oz, ING-LIM 1 u, ING-LEC 2 oz', 'MAR-03' => 'ING-CAM 9 oz, ING-ARR 4 oz, ING-LIM 1 u, ING-CRE 1 oz',
    'PAS-01' => 'ING-PST 5 oz, ING-CAR 4 oz, ING-STO 5 oz, ING-QFR 0.5 oz', 'ENT-07' => 'ING-PLA 2 u, ING-QFR 2 oz, ING-ACE 15 ml', 'ACO-06' => 'ING-PLA 1.5 u, ING-ACE 12 ml',
    'ARO-CEB' => 'ING-CEB 6 oz, ING-ACE 15 ml, ING-BOL 1 u', 'BEB-01F' => 'ING-LIM 2 u, ING-AZU 1.5 oz, ING-VAM 1 u', 'BEB-01C' => 'ING-CAF 14 g, ING-AZU 0.5 oz',
    'BEB-02C' => 'ING-CAF 14 g, ING-LCH 180 ml, ING-AZU 0.5 oz', 'CER-02' => 'CER-NAC 1 u, ING-LIM 1 u'];
$csv = rtrim($ej('recetas')) . "\nPRE-FRI,ING-FRI,5,lb,0,192,oz\nPRE-FRI,ING-MAN,0.5,lb,0,,\n";
foreach ($recetas as $plato => $lleva) {
    foreach (explode(', ', $lleva) as $x) {
        $csv .= $plato . ',' . str_replace(' ', ',', $x) . ",0,,\n";
    }
}
$r = $rec->importarCsv($csv, $gerente);
if (!empty($r['errores'])) {
    exit("Recetas: " . implode("\n", $r['errores']) . "\n");
}
$ID = array_map('intval', $db->query('SELECT sku, id FROM productos')->fetchAll(PDO::FETCH_KEY_PAIR));
$db->exec('DELETE FROM inventario_movimientos'); // el inventario arranca con la primera compra

$op = fn (array $x): array => array_combine(array_map(fn ($s) => $ID[$s], array_keys($x)), array_map(fn ($r) => ['on' => 1, 'recargo' => $r], $x));
$alitas = (new CombosService($db))->guardar(['nombre' => 'Combo 6 Alitas', 'descripcion' => '6 alitas + papas + refresco', 'precio' => '185', 'categoria_id' => 1, 'grupos' => [
    ['nombre' => 'Alitas', 'min' => 1, 'max' => 1, 'opciones' => $op(['ALI-6' => ''])],
    ['nombre' => 'Acompañante', 'min' => 1, 'max' => 1, 'defecto' => $ID['PAP-MED'], 'opciones' => $op(['PAP-MED' => '', 'PAP-GRA' => '15', 'ARO-CEB' => '10'])],
    ['nombre' => 'Bebida', 'min' => 1, 'max' => 1, 'defecto' => $ID['REF-MED'], 'opciones' => $op(['REF-MED' => '', 'REF-GRA' => '10', 'AGU-500' => ''])]]]);

// ---------- Compras ----------
$carnes = ['ING-CAR', 'ING-POL', 'ING-ALI', 'ING-ASA', 'ING-LOM', 'ING-PZA', 'ING-CHO', 'ING-CAM', 'ING-TIL'];
$propios = ['AGU-500' => [1100, 24], 'CER-NAC' => [2200, 48], 'CER-01' => [4300, 18], 'HEL-VAI' => [1100, 12], 'PIE-MAN' => [1400, 12]]; // costo en centavos y mínimo
foreach ($propios as $sku => [, $min]) {
    $inv->actualizarMinimo(1, $ID[$sku], $min);
}
$factura = 45120;
$surtir = function (int $dia, float $veces, float $sube = 1.0, array $sin = []) use ($db, $ing, $compras, $reloj, $gerente, $ID, $carnes, $propios, &$factura): void {
    $pres = $ing->presentaciones();
    $lineas = [];
    foreach ($db->query("SELECT p.id, p.sku, p.tipo_impuesto, i.existencia, i.minimo, i.costo_promedio FROM productos p JOIN inventario i ON i.producto_id = p.id
                         WHERE p.activo = 1 AND p.controla_stock = 1 AND p.tipo <> 'PREPARACION' ORDER BY p.id")->fetchAll() as $p) {
        $falta = (float) $p['minimo'] * $veces - (float) $p['existencia'];
        if ($falta <= 0 || in_array($p['sku'], $sin, true)) {
            continue;
        }
        $x = $pres[(int) $p['id']][0] ?? null;
        $factor = $x['factor'] ?? 1;
        $costo = (float) ($propios[$p['sku']][0] ?? $p['costo_promedio']) * $factor;
        $prov = isset($propios[$p['sku']]) || $p['sku'] === 'ING-REF' ? 2 : (in_array($p['sku'], $carnes, true) ? 1 : 3);
        $lineas[$prov][] = ['producto_id' => (int) $p['id'], 'presentacion_id' => $x['id'] ?? null, 'cantidad' => (int) max(1, ceil($falta / $factor)),
            'costo' => (int) round($costo * ($prov === 1 ? $sube : 1)), 'tipo_impuesto' => $p['tipo_impuesto']];
    }
    foreach ($lineas as $prov => $l) {
        $t = $reloj($dia, 7 * 60 + 20 + $prov * 15);
        $compras->crear(1, $gerente, ['proveedor_id' => $prov, 'numero_documento' => sprintf('000-00%d-01-%08d', $prov, $factura += mt_rand(3, 90)), 'fecha_documento' => $t->format('Y-m-d'), 'notas' => '', 'lineas' => $l], true);
    }
};
$surtir(-15, 3);

// ---------- Ventas ----------
$P = fn (string $s, int $n = 1): array => ['tipo' => 'PRODUCTO', 'producto_id' => $ID[$s], 'cantidad' => $n];
$C = fn (int $combo, string ...$o): array => ['tipo' => 'COMBO', 'combo_id' => $combo, 'cantidad' => 1, 'opciones' => array_map(fn ($s) => $ID[$s], $o)];
$sinReceta = ['ENT-03', 'ENT-08', 'SOP-02', 'SOP-03', 'ENS-01', 'CAR-04', 'AVE-05', 'MAR-01', 'PIZ-02', 'PIZ-04'];
$pedido = function (int $hora, int $personas) use ($azar, $P, $C, $alitas, $sinReceta): array {
    if ($hora < 11) {
        $items = [];
        for ($i = 0; $i < $personas; $i++) {
            array_push($items, $P($azar(['DES-01', 'DES-01', 'DES-02', 'DES-03', 'DES-03', 'DES-04', 'DES-04'])), $P($azar(['BEB-01C', 'BEB-01C', 'BEB-02C', 'BEB-04F'])));
        }
        return $items;
    }
    if ($personas === 1 && mt_rand(0, 2) === 0) {
        return [$azar([$C(1, 'HAM-CLA', 'PAP-MED', 'REF-MED'), $C(1, 'HAM-DOB', 'PAP-GRA', 'REF-MED'), $C($alitas, 'ALI-6', 'PAP-MED', 'REF-MED'), $C(2, 'POL-2PZ', 'PAP-MED', 'REF-GRA')])];
    }
    $items = $personas > 2 && mt_rand(0, 1) ? [$P($azar(['ENT-07', 'ENT-07', 'ENT-03', 'ALI-6']))] : [];
    for ($i = 0; $i < $personas; $i++) {
        $items[] = $P($azar(mt_rand(0, 5) ? ['CAR-01', 'CAR-01', 'CAR-01', 'CAR-02', 'CAR-02', 'CAR-03', 'AVE-01', 'AVE-02', 'AVE-02', 'MAR-02', 'MAR-03', 'PAS-01', 'HAM-CLA', 'HAM-CLA', 'HAM-DOB', 'HAM-POL'] : $sinReceta));
        $items[] = $P($azar($hora >= 17 ? ['REF-MED', 'BEB-01F', 'CER-NAC', 'CER-NAC', 'CER-02', 'CER-01', 'AGU-500'] : ['REF-MED', 'REF-MED', 'REF-GRA', 'BEB-01F', 'BEB-01F', 'AGU-500']));
    }
    if (mt_rand(0, 4) === 0) {
        $items[] = $P($azar(['HEL-VAI', 'PIE-MAN', 'POS-01', 'POS-03']));
    }
    return $items;
};
$mesas = array_map('intval', $db->query('SELECT id FROM mesas WHERE tienda_id = 1 ORDER BY orden')->fetchAll(PDO::FETCH_COLUMN));
$horas = [8, 8, 9, 9, 10, 11, 12, 12, 12, 12, 13, 13, 13, 13, 14, 14, 16, 17, 18, 18, 19, 19, 19, 19, 20, 20, 20];
$empresas = [['08019012345678', 'Constructora El Roble'], ['05019098765432', 'Clínica San Rafael'], ['08011990123456', 'Importadora Lempira']];

$vender = function (int $dia, int $min, int $turno) use ($db, $reloj, $azar, $pedido, $cu, $fac, $cajera, $meseros, $mesas, $empresas): int {
    $personas = $azar([1, 1, 2, 2, 2, 3, 4]);
    $d = ['forma_pago' => $azar(['EFECTIVO', 'EFECTIVO', 'EFECTIVO', 'EFECTIVO', 'TARJETA', 'TARJETA', 'TRANSFERENCIA'])];
    $items = $pedido(intdiv($min, 60), $personas);
    if (mt_rand(0, 9) < 6) { // en mesa: el mesero la abre y la cajera la cobra
        $abre = $reloj($dia, $min - mt_rand(28, 55));
        $c = $cu->guardar(1, $azar($meseros), ['mesa_id' => $azar($mesas), 'otra' => true, 'items' => $items], $abre);
        $d['cuenta_id'] = $c;
        $items = array_map(fn ($id) => ['cuenta_linea_id' => $id], array_keys($cu->lineas($c)));
    }
    if (mt_rand(0, 9) === 0) {
        $d += ['descuento_legal_id' => 1, 'beneficiario_nombre' => $azar(['María Elena López', 'Ramón Aguilar', 'Gloria Pineda']), 'beneficiario_documento' => '0801-19' . mt_rand(45, 62) . '-' . mt_rand(10000, 19999)];
    } elseif (mt_rand(0, 9) === 0) {
        [$d['cliente_rtn'], $d['cliente_nombre']] = $azar($empresas);
    }
    $reloj($dia, $min);
    return $fac->emitir(1, $cajera, $turno, $d + ['items' => $items])['venta_id'];
};
/** Billetes y monedas que suman un monto (en centavos, múltiplo de 10). */
$contar = function (int $monto): array {
    $r = [];
    foreach (array_merge(...array_values(CajaService::DENOMINACIONES)) as $den) {
        if ($n = intdiv($monto, $den)) {
            $r[$den] = $n;
            $monto -= $n * $den;
        }
    }
    return $r;
};
$tandas = function (int $dia) use ($db, $rec, $reloj, $ID, $gerente, $uno): void {
    foreach (['PRE-SAL' => [80, 2], 'PRE-FRI' => [192, 1]] as $sku => [$rinde, $n]) {
        if (Unidades::deBase((float) $uno("SELECT existencia FROM inventario WHERE producto_id = {$ID[$sku]}"), 'oz') < $rinde * 0.8) {
            $reloj($dia, 8 * 60 - mt_rand(5, 25));
            $pierde = mt_rand(0, 3) === 0 ? 6 : 0;
            $rec->producir(1, $ID[$sku], $n, Unidades::aBase($rinde * $n - $pierde, 'oz'), $pierde ? 'Se pegó un poco' : '', $gerente);
        }
    }
};
$jornada = function (int $dia, int $n, int $hasta) use ($db, $reloj, $azar, $horas, $vender, $caja, $cajera, $gerente, $tandas): int {
    $tandas($dia);
    $reloj($dia, 7 * 60 + 50);
    $turno = $caja->abrir(1, $cajera, 100000);
    $minutos = [];
    while (count($minutos) < $n) {
        $m = $azar($horas) * 60 + mt_rand(0, 59);
        if ($m >= 8 * 60 + 35 && $m < $hasta) {
            $minutos[] = $m;
        }
    }
    sort($minutos);
    foreach ($minutos as $m) {
        $vender($dia, $m, $turno);
        $hay = $caja->resumen($turno)['efectivo_esperado'];
        if ($hay > 600000) {
            $reloj($dia, $m + 1);
            $caja->movimiento($turno, $gerente, 'RETIRO', intdiv($hay - 150000, 50000) * 50000, 'Depósito al banco');
        }
    }
    return $turno;
};
$diferencias = [-11 => [-2000, 'Se dio un vuelto de más'], -8 => [1000, 'Sobró, no se encontró la causa'], -4 => [-5000, 'Faltó un billete de 50'], -2 => [-500, 'Vuelto redondeado']];
for ($dia = -14; $dia < 0; $dia++) {
    if ($dia === -10 || $dia === -6) {
        $surtir($dia, 3, $dia === -6 ? 1.04 : 1.0, $dia === -6 ? ['ING-CAM', 'ING-PAN', 'CER-NAC'] : []);
    }
    if ($dia === -2) {
        $surtir($dia, 2.5, 1.06, ['ING-CAM', 'ING-PLA', 'ING-PAN', 'ING-TOR', 'ING-LIM', 'CER-NAC']); // esto queda en "falta comprar"
    }
    $finde = (int) (new DateTimeImmutable($hoy))->modify("$dia day")->format('N') >= 5;
    $turno = $jornada($dia, mt_rand(13, 17) + ($finde ? 6 : 0), 21 * 60);
    if ($dia === -9) {
        $reloj($dia, 15 * 60);
        $inv->ajustar(1, $ID['ING-LEC'], 'MERMA', Unidades::aBase(2, 'lb'), 'Se venció', $gerente);
    }
    if ($dia === -5) {
        $reloj($dia, 13 * 60 + 40);
        $rec->botarPlato(1, $ID['CAR-02'], 1, 'Lo devolvió el cliente', $gerente);
        $c = $cu->guardar(1, $meseros[0], ['mesa_id' => $mesas[6], 'otra' => true, 'items' => [$P('HAM-CLA', 2)]], $reloj($dia, 13 * 60 + 42));
        $cu->cancelar($c, 1, 'Se fueron sin pagar', $gerente, true);
    }
    if ($dia === -3) {
        $reloj($dia, 21 * 60 + 5);
        $inv->ajustar(1, $ID['ING-ASA'], 'MERMA', Unidades::aBase(1.5, 'lb'), 'Se dañó en la refrigeradora', $gerente);
        $inv->cerrarConteo(1, [$ID['ING-ASA'] => -Unidades::aBase(2.5, 'lb'), $ID['ING-QUE'] => -6, $ID['CER-NAC'] => -4], 'CONTEO ' . $reloj($dia, 21 * 60 + 15)->format('Y-m-d H:i'), 'Conteo físico', $gerente);
    }
    $reloj($dia, 21 * 60 + 30);
    [$dif, $nota] = $diferencias[$dia] ?? [0, ''];
    $esperado = $caja->resumen($turno)['efectivo_esperado'];
    $contado = intdiv($esperado + $dif, 10) * 10;
    $caja->cerrar($turno, $gerente, $contar($contado), $nota ?: ($contado !== $esperado ? 'Centavos de redondeo' : ''));
}

// ---------- Hoy: caja abierta, compra en borrador y mesas ocupadas ----------
$jornada(0, 9, 14 * 60 + 40);
$t = $reloj(0, 9 * 60);
$carne = $ing->presentaciones()[$ID['ING-CAM']][0];
$compras->crear(1, $gerente, ['proveedor_id' => 1, 'numero_documento' => '000-001-01-00047810', 'fecha_documento' => $t->format('Y-m-d'), 'notas' => 'Pendiente de recibir',
    'lineas' => [['producto_id' => $ID['ING-CAM'], 'presentacion_id' => $carne['id'], 'cantidad' => 3, 'costo' => 92000, 'tipo_impuesto' => 'EXE']]]);
$ahora = 15 * 60;
$abrir = fn (int $hace, int $quien, array $d, array $items): int => $cu->guardar(1, $quien, $d + ['items' => $items], $reloj(0, $ahora - $hace));
$m1 = $abrir(48, $meseros[0], ['mesa_id' => $mesas[0]], [$P('CAR-01', 2), $P('ENT-07'), $P('BEB-01F', 2)]);
$cu->pidioCuenta($m1, 1, true, $reloj(0, $ahora - 2));
$m3 = $abrir(65, $meseros[1], ['mesa_id' => $mesas[2]], [$P('MAR-03'), $P('CAR-03'), $P('CER-NAC', 2)]);
$cu->guardar(1, $meseros[1], ['cuenta_id' => $m3, 'items' => [$P('POS-01'), $P('BEB-01C', 2)]], $reloj(0, $ahora - 12));
$abrir(25, $meseros[0], ['mesa_id' => $mesas[3], 'nombre' => 'Ana'], [$P('ENS-01'), $P('AGU-500')]);
$abrir(25, $meseros[0], ['mesa_id' => $mesas[3], 'nombre' => 'Luis', 'otra' => true], [$P('CAR-03'), $P('CER-02')]);
$abrir(9, $cajera, ['nombre' => 'Doña Elsa, para llevar'], [$P('HAM-CLA', 2), $P('PAP-GRA')]);
$db->exec('UPDATE promociones SET activa = 1 WHERE id = 2');

// ---------- Escribir el archivo ----------
$schema = (string) file_get_contents("$raiz/database/schema.sql");
preg_match_all('/^CREATE TABLE (\w+)/m', $schema, $m);
$tablas = $m[1];
$schema = preg_replace('/^(SET NAMES|CREATE DATABASE|USE) .*\n/m', '', $schema);
$demo = count(array_filter(preg_split('/\n/', (string) file_get_contents("$raiz/database/seed.sql")), fn ($l) => preg_match("/^\(\d+,\s+\d, '[A-Z0-9-]+',/", $l)));
$sql = <<<SQL
    -- =====================================================================
    -- Power POS con un restaurante de ejemplo, listo para mostrar
    --
    -- Cómo usarlo en XAMPP:
    --   1. Encienda MySQL y Apache, y entre a http://localhost/phpmyadmin
    --   2. Importar > Seleccionar archivo > este archivo > Importar (o Continuar)
    --   3. Abra iniciar.bat
    --
    -- Usuarios. La clave de todos es Power2026!
    --   admin@power.hn      Administrador: todo el sistema
    --   gerente1@power.hn   Gerente: tienda, compras, inventario y reportes
    --   caja1@power.hn      Cajera: tiene la caja abierta
    --   mesero1@power.hn    Mesero
    --   mesero2@power.hn    Mesera
    --
    -- Trae menú, recetas, compras, dos semanas de ventas hasta hoy, cierres de caja y mesas abiertas.
    -- TODO ES FICTICIO: empresa, RTN, CAI, clientes, precios y costos. No lo use en la base de un cliente.
    -- Solo reemplaza una base vacía o recién instalada. Si ya tiene ventas, compras, productos, usuarios,
    -- CAI o RTN propios, se detiene sin borrar nada.
    -- Lo genera docs/comercial/demo/ejemplo-sql.php
    -- =====================================================================
    SET NAMES utf8mb4;
    SET time_zone = '-06:00';
    CREATE DATABASE IF NOT EXISTS power_pos CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    USE power_pos;

    -- Revisa que no haya nada suyo antes de empezar

    SQL;
// Lo único que se reemplaza es una base vacía o recién instalada, tal como la deja iniciar.bat
foreach (['ventas' => '> 0', 'compras' => '> 0', 'productos' => "> $demo", 'usuarios' => '> 3', 'cai' => '> 3', 'empresa' => 'AND MAX(rtn) <> \'\'08019999999999\'\''] as $t => $propio) {
    $sql .= "SET @revisar = IF((SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$t'), 'SELECT COUNT(*) $propio INTO @hay_$t FROM $t', 'SET @hay_$t = 0');\n"
        . "PREPARE revisar FROM @revisar;\nEXECUTE revisar;\n";
}
// phpMyAdmin ejecuta las primeras 50 instrucciones aunque una falle, y otros programas siguen hasta el final. Por eso
// detenerse con un error no basta: si hay algo propio, la sesión queda en solo lectura y el borrado no se ejecuta.
$sql .= 'SET @hay = ' . implode(' OR ', array_map(fn ($t) => "COALESCE(@hay_$t, 1)", ['ventas', 'compras', 'productos', 'usuarios', 'cai', 'empresa'])) . ";\n"
    . "SET FOREIGN_KEY_CHECKS = 0;\n"
    . "SET @revisar = IF(@hay, 'SET SESSION TRANSACTION READ ONLY', 'DROP TABLE IF EXISTS " . implode(', ', $tablas) . "');\nPREPARE revisar FROM @revisar;\nEXECUTE revisar;\n"
    . "SET @revisar = IF(@hay, 'SELECT * FROM `YA HAY DATOS, NO SE BORRO NADA. Elimine antes la base power_pos`', 'DO 0');\nPREPARE revisar FROM @revisar;\n\n"
    . trim(str_replace('CREATE TABLE ', 'CREATE TABLE IF NOT EXISTS ', $schema)) . "\n\n-- =====================================================================\n-- Datos\n-- =====================================================================\n";
$fechas = [];
foreach ($tablas as $t) {
    $cols = [];
    foreach ($db->query("SHOW COLUMNS FROM `$t`")->fetchAll() as $c) {
        if (!str_contains(strtoupper($c['Extra']), 'GENERATED') || str_contains(strtoupper($c['Extra']), 'DEFAULT_GENERATED')) {
            $cols[] = $c['Field'];
            if (in_array($tipo = strtolower($c['Type']), ['date', 'datetime'], true)) {
                $fechas[$t][$c['Field']] = $tipo;
            }
        }
    }
    $filas = $db->query('SELECT `' . implode('`, `', $cols) . "` FROM `$t`" . (in_array('id', $cols, true) ? ' ORDER BY id' : ' ORDER BY 1, 2'))->fetchAll(PDO::FETCH_NUM);
    foreach (array_chunk($filas, 100) as $grupo) {
        $sql .= "INSERT INTO $t (" . implode(', ', $cols) . ") VALUES\n" . implode(",\n", array_map(
            fn ($f) => '(' . implode(', ', array_map(fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : $db->quote((string) $v)), $f)) . ')', $grupo
        )) . ";\n";
    }
}
$sql .= "\n-- Corre las fechas: las ventas terminan hoy, y lo de hoy queda justo antes de la hora en que se importa\n";
foreach ($fechas as $t => $cols) {
    $sql .= "UPDATE $t SET " . implode(', ', array_map(fn ($c, $tipo) => $tipo === 'date' ? "$c = $c + INTERVAL DATEDIFF(CURDATE(), '$hoy') DAY"
        : "$c = IF($c < '$hoy', $c + INTERVAL DATEDIFF(CURDATE(), '$hoy') DAY, $c + INTERVAL TIMESTAMPDIFF(SECOND, '$hoy " . HOY_HORA . "', NOW()) SECOND)", array_keys($cols), $cols)) . ";\n";
}
$sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";
file_put_contents("$raiz/database/power_pos_con_datos.sql", $sql);
printf("%d KB, %d facturas, %d productos, L %s vendidos\n", strlen($sql) / 1024, $uno('SELECT COUNT(*) FROM ventas'), $uno('SELECT COUNT(*) FROM productos'), number_format($uno('SELECT SUM(total) FROM ventas') / 100, 2));
