<?php
declare(strict_types=1);

/*
 * Datos de demostración realistas para presentar el sistema a un cliente.
 *
 * Todo se registra con los servicios reales del sistema (los mismos de las pantallas), así que
 * facturas, ISV, promociones, correlativos de CAI, kárdex, comandas, arqueos y propinas cuadran
 * como si el negocio hubiera operado de verdad. El reloj de la base se mueve al momento de cada
 * operación (SET timestamp) y generar.sh corre cada día con faketime para que las promociones
 * por día de la semana (martes 2x1) se apliquen en su fecha.
 *
 * Uso (lo llama generar.sh):
 *   php generar_demo.php preparar AAAA-MM-DD   personal, salón, estaciones y rutas de cocina
 *   php generar_demo.php dia AAAA-MM-DD        un día de operación en las tres tiendas
 *   php generar_demo.php finalizar             deja los ajustes finales (ver al final)
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

use App\Caja\CajaService;
use App\Catalogo\CatalogoRepository;
use App\Cocina\ComandasService;
use App\Compras\ComprasService;
use App\Inventario\InventarioService;
use App\Mesas\CuentasService;
use App\Mesas\MesasService;
use App\Support\Database;
use App\Usuarios\UsuariosService;
use App\Ventas\CarritoService;
use App\Ventas\FacturacionService;

const ZONA = 'America/Tegucigalpa';

final class Suceso
{
    public function __construct(public int $t, public Closure $fn)
    {
    }
}

const CLAVE_DEMO = 'Demo2026!';
const PERSONAL = [
    // email => [nombre, rol, tienda]
    'maria@power.hn' => ['María López', 'CAJERO', 1],
    'carlos@power.hn' => ['Carlos Mejía', 'CAJERO', 2],
    'sofia@power.hn' => ['Sofía Cruz', 'CAJERO', 3],
    'ana@power.hn' => ['Ana Rodríguez', 'MESERO', 1],
    'luis@power.hn' => ['Luis Martínez', 'MESERO', 1],
    'karla@power.hn' => ['Karla Pineda', 'MESERO', 1],
    'cocina.morazan@power.hn' => ['Cocina Morazán', 'COCINA', 1],
    'roberto@power.hn' => ['Roberto Andino', 'GERENTE', 1],
];
// Proveedor => productos que surte
const SURTIDO = [1 => [1, 2, 3, 4, 5, 6, 7, 8], 2 => [9, 10, 11, 14], 3 => [12, 13]];
const PREFIJO_PROVEEDOR = [1 => '001-002-01-', 2 => '004-001-01-', 3 => '002-001-01-'];
const NOTAS = ['Sin cebolla', 'Término medio', 'Bien cocido', 'Sin hielo', 'Salsa aparte', 'Sin pepinillos', 'Extra salsa BBQ'];
const BENEFICIARIOS = ['José Antonio Reyes', 'María Elena Zelaya', 'Juan Ramón Flores', 'Rosa Amalia Castillo', 'Pedro Pablo Ordóñez', 'Gloria Estela Banegas'];
const EMPRESAS = [
    ['08019015234567', 'Constructora Morazán S. de R.L.'], ['05019003456789', 'Distribuidora El Progreso S.A.'],
    ['08019998123456', 'Clínica Médica San Rafael'], ['08019020987654', 'Inversiones Lara y Asociados'],
    ['01019010246810', 'Ferretería La Ceibeña'], ['05019017778899', 'Transportes Sula Express'],
];

$db = Database::pdo();
$modo = $argv[1] ?? '';
$fecha = $argv[2] ?? '';

$carrito = new CarritoService(new CatalogoRepository($db));
$comandas = new ComandasService($db);
$cuentas = new CuentasService($db, $carrito, $comandas);
$facturacion = new FacturacionService($db, $carrito);
$caja = new CajaService($db);
$inventario = new InventarioService($db);
$compras = new ComprasService($db, $inventario);
$salon = new MesasService($db);

/** Mueve el reloj de la base a esa hora de Honduras: NOW() y CURRENT_TIMESTAMP la usan. */
function reloj(int $ts): void
{
    Database::pdo()->exec('SET timestamp = ' . $ts);
}
function ts(string $fecha, string $hora): int
{
    return (new DateTimeImmutable("$fecha $hora", new DateTimeZone(ZONA)))->getTimestamp();
}
function usuario(string $email): int
{
    $st = Database::pdo()->prepare('SELECT id FROM usuarios WHERE email = ?');
    $st->execute([$email]);
    return (int) ($st->fetchColumn() ?: throw new RuntimeException("Falta el usuario $email: ejecute primero 'preparar'."));
}
/** @param array<int|string,int|float> $pesos clave => peso */
function azar(array $pesos): int|string
{
    $r = mt_rand(1, (int) round(array_sum($pesos) * 100)) / 100;
    foreach ($pesos as $clave => $peso) {
        if (($r -= $peso) <= 0) {
            return $clave;
        }
    }
    return array_key_last($pesos);
}
function prob(float $p): bool
{
    return mt_rand(1, 10000) <= $p * 10000;
}
function enTx(callable $fn): void
{
    $db = Database::pdo();
    $db->beginTransaction();
    try {
        $fn();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

if ($modo === 'preparar') {
    reloj(ts($fecha, '07:00'));
    $usuarios = new UsuariosService($db);
    $admin = ['id' => 1, 'rol' => 'ADMIN', 'tienda_id' => null];
    foreach (PERSONAL as $email => [$nombre, $rol, $tienda]) {
        $usuarios->guardar($admin, ['nombre' => $nombre, 'email' => $email, 'rol' => $rol, 'tienda_id' => $tienda, 'clave' => CLAVE_DEMO]);
    }
    // Cocina ya existe; el Bar recibe bebidas y cervezas
    $bar = $salon->guardarEstacion(['nombre' => 'Bar', 'orden' => 2]);
    $cocina = (int) $db->query("SELECT id FROM estaciones WHERE nombre = 'Cocina'")->fetchColumn();
    $salon->rutasCategorias([1 => $cocina, 2 => $cocina, 3 => $cocina, 4 => $cocina, 5 => $bar, 6 => $cocina, 7 => $bar]);
    // Salón de Power Morazán
    $z1 = $salon->guardarZona(1, ['nombre' => 'Salón', 'orden' => 1]);
    $z2 = $salon->guardarZona(1, ['nombre' => 'Terraza', 'orden' => 2]);
    foreach ([1 => 4, 2 => 4, 3 => 2, 4 => 2, 5 => 6, 6 => 6, 7 => 4, 8 => 4, 9 => 8, 10 => 4] as $n => $cap) {
        $salon->guardarMesa(1, ['zona_id' => $z1, 'nombre' => (string) $n, 'capacidad' => $cap, 'orden' => $n]);
    }
    $salon->crearVarias(1, $z2, 'T', 1, 6, 4);
    // El CAI de Morazán está desactivado en producción: se activa mientras se genera la historia y finalizar lo deja como estaba
    $db->exec('UPDATE cai SET activo = 1 WHERE id = 1');
    echo "Preparado: personal, estaciones, rutas y salón.\n";
    exit;
}

if ($modo === 'finalizar') {
    reloj(ts('2026-12-31', '14:20'));
    $db->exec('UPDATE cai SET activo = 0 WHERE id = 1');            // como estaba en producción
    $db->exec("UPDATE cai SET activo = 0 WHERE id = 3");             // vencido el 15/11; La Ceiba ya factura con el CAI nuevo
    $db->exec("UPDATE promociones SET fecha_fin = '2027-12-31' WHERE fecha_fin = '2026-12-31'"); // siguen vigentes en la demostración
    $db->exec('SET timestamp = DEFAULT');
    echo "Finalizado.\n";
    exit;
}

if ($modo !== 'dia' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
    fwrite(STDERR, "Uso: php generar_demo.php preparar|dia AAAA-MM-DD | finalizar\n");
    exit(2);
}

// ---------------------------------------------------------------------
// Un día de operación
// ---------------------------------------------------------------------
mt_srand(crc32('power-demo-' . $fecha));
$dow = (int) (new DateTimeImmutable($fecha))->format('N');
$finDeAnio = $fecha === '2026-12-31';
$factor = [1 => 0.85, 2 => 0.9, 3 => 0.95, 4 => 1.0, 5 => 1.25, 6 => 1.45, 7 => 1.3][$dow]
    * ($fecha >= '2026-12-15' ? 1.2 : ($fecha >= '2026-12-01' ? 1.08 : 1.0))
    * ($finDeAnio ? 0.55 : 1.0);
[$apertura, $cierre] = $finDeAnio ? ['08:30', '14:10'] : ['10:00', '21:45'];
$tApertura = ts($fecha, $apertura);
$tCierre = ts($fecha, $cierre);
$gerente = usuario('roberto@power.hn');
$admin = 1;
$meseros = [usuario('ana@power.hn') => 40, usuario('luis@power.hn') => 35, usuario('karla@power.hn') => $dow >= 5 ? 35 : 15];
$tiendas = [
    1 => ['cajero' => usuario('maria@power.hn'), 'mostrador' => 14, 'mesas' => 11],
    2 => ['cajero' => usuario('carlos@power.hn'), 'mostrador' => 22, 'mesas' => 0],
    3 => ['cajero' => usuario('sofia@power.hn'), 'mostrador' => 12, 'mesas' => 0],
];
$turnos = [];
$combos = array_column((new CatalogoRepository($db))->combos(), null, 'id');
$mesas = array_map('intval', $db->query('SELECT id FROM mesas WHERE tienda_id = 1 AND activa = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
$capacidad = $db->query('SELECT id, capacidad FROM mesas WHERE tienda_id = 1')->fetchAll(PDO::FETCH_KEY_PAIR);
$libreDesde = array_fill_keys($mesas, 0);
$stats = ['mostrador' => 0, 'mesas' => 0, 'facturas_mesa' => 0, 'sin_mesa' => 0];

// Agenda del día: los sucesos se ejecutan en orden de hora (a igual hora, en el orden en que se agendaron);
// cada uno puede agendar los siguientes, como la cocina que despacha lo que el mesero envió
$agenda = new SplPriorityQueue();
$secuencia = PHP_INT_MAX;
$agendar = function (int $t, Closure $fn) use ($agenda, &$secuencia): void {
    $agenda->insert(new Suceso($t, $fn), [-$t, $secuencia--]);
};

/** Hora al azar dentro de la ventana, más probable al almuerzo y a la cena. */
$horaPico = function (int $desde, int $hasta) use ($fecha): int {
    $pesos = [10 => 0.3, 11 => 0.7, 12 => 1.6, 13 => 1.5, 14 => 0.8, 15 => 0.5, 16 => 0.5, 17 => 0.7, 18 => 1.3, 19 => 1.5, 20 => 1.0, 21 => 0.4, 8 => 0.3, 9 => 0.5];
    for ($i = 0; $i < 50; $i++) {
        $t = ts($fecha, sprintf('%02d:%02d:%02d', azar($pesos), mt_rand(0, 59), mt_rand(0, 59)));
        if ($t >= $desde && $t <= $hasta) {
            return $t;
        }
    }
    return mt_rand($desde, $hasta);
};

/** Opciones de un combo: casi siempre lo que viene por defecto. */
$opcionesCombo = function (int $comboId) use ($combos): array {
    $elegidas = [];
    foreach ($combos[$comboId]['grupos'] as $g) {
        $pesos = [];
        foreach ($g['opciones'] as $o) {
            $pesos[$o['producto_id']] = $o['por_defecto'] ? 70 : 30 / max(1, count($g['opciones']) - 1);
        }
        for ($i = 0; $i < $g['min']; $i++) {
            $elegidas[] = (int) azar($pesos);
        }
    }
    return $elegidas;
};

/** Pedido de mostrador: 1 a 3 líneas; los combos mandan. */
$pedidoMostrador = function () use ($dow, $opcionesCombo): array {
    $postre = $dow === 2 ? 3.0 : 1.0; // martes 2x1 en postres
    $menu = ['C1' => 22, 'C2' => 15, 'C3' => 6, 1 => 8, 2 => 6, 3 => 4, 4 => 6, 5 => 6, 6 => 4, 7 => 3, 8 => 3, 9 => 7, 10 => 3, 11 => 3,
        12 => 3 * $postre, 13 => 3 * $postre, 14 => 3];
    $items = [];
    $lineas = azar([1 => 55, 2 => 32, 3 => 13]);
    for ($i = 0; $i < $lineas; $i++) {
        $x = azar($menu);
        $cant = (int) azar([1 => 85, 2 => 12, 3 => 3]);
        if (is_string($x)) {
            $id = (int) substr($x, 1);
            $items[] = ['tipo' => 'COMBO', 'combo_id' => $id, 'cantidad' => $cant, 'opciones' => $opcionesCombo($id)];
        } elseif (isset($items["p$x"])) {
            $items["p$x"]['cantidad'] += $cant;
        } else {
            $items["p$x"] = ['tipo' => 'PRODUCTO', 'producto_id' => $x, 'cantidad' => $cant];
        }
    }
    if ($dow === 2 && isset($items['p12']) && $items['p12']['cantidad'] === 1) {
        $items['p12']['cantidad'] = 2; // quien viene por el 2x1 lleva dos
    }
    return array_values($items);
};

/** Ronda de una mesa: platos y bebidas por persona, acompañantes para compartir, postres en la segunda. */
$rondaMesa = function (int $personas, bool $segunda, bool $noche) use ($opcionesCombo, $dow): array {
    $lineas = [];
    $sumar = function (array $item, ?string $nota = null) use (&$lineas): void {
        $clave = ($item['tipo'] === 'COMBO' ? 'c' . $item['combo_id'] . ':' . implode(',', $item['opciones']) : 'p' . $item['producto_id']) . '|' . $nota;
        if (isset($lineas[$clave])) {
            $lineas[$clave]['cantidad']++;
        } else {
            $lineas[$clave] = $item + ['cantidad' => 1, 'nota' => $nota];
        }
    };
    $nota = fn () => prob(0.15) ? NOTAS[array_rand(NOTAS)] : null;
    if (!$segunda) {
        for ($i = 0; $i < $personas; $i++) {
            $plato = azar(['combo' => 45, 'hamburguesa' => 25, 'pollo' => 30]);
            if ($plato === 'combo') {
                $id = $personas >= 2 && prob(0.12) ? 3 : (int) azar([1 => 60, 2 => 40]);
                $sumar(['tipo' => 'COMBO', 'combo_id' => $id, 'opciones' => $opcionesCombo($id)], $nota());
                if ($id === 3) {
                    $i++; // el combo pareja alcanza para dos
                }
                continue;
            }
            $sumar(['tipo' => 'PRODUCTO', 'producto_id' => $plato === 'hamburguesa' ? (int) azar([1 => 50, 2 => 30, 3 => 20]) : (int) azar([4 => 55, 5 => 45])], $nota());
            $sumar(['tipo' => 'PRODUCTO', 'producto_id' => (int) azar($noche || $dow >= 5 ? [9 => 30, 10 => 20, 11 => 10, 14 => 40] : [9 => 45, 10 => 25, 11 => 15, 14 => 15])],
                prob(0.1) ? 'Sin hielo' : null);
        }
        if ($personas >= 3) {
            for ($i = 0, $n = mt_rand(1, 2); $i < $n; $i++) {
                $sumar(['tipo' => 'PRODUCTO', 'producto_id' => (int) azar([6 => 30, 7 => 40, 8 => 30])]);
            }
        }
    } else {
        for ($i = 0, $n = max(1, (int) round($personas * mt_rand(30, 80) / 100)); $i < $n; $i++) {
            $sumar(['tipo' => 'PRODUCTO', 'producto_id' => (int) azar([12 => $dow === 2 ? 50 : 30, 13 => 30, 14 => $noche ? 40 : 15, 9 => 15])]);
        }
    }
    return array_values($lineas);
};

/** Forma de pago, efectivo recibido redondeado a billetes y, en mesas, la propina. */
$pago = function (int $total, bool $mesa) : array {
    $forma = (string) azar($mesa ? ['EFECTIVO' => 48, 'TARJETA' => 45, 'TRANSFERENCIA' => 4, 'MIXTO' => 3] : ['EFECTIVO' => 52, 'TARJETA' => 38, 'TRANSFERENCIA' => 6, 'MIXTO' => 4]);
    $propina = $mesa && prob(0.65) ? (int) (round($total * 0.10 / 100) * 100) : 0;
    $propinaForma = $forma === 'EFECTIVO' || ($forma !== 'TARJETA' && prob(0.5)) || prob(0.15) ? 'EFECTIVO' : 'TARJETA';
    $datos = ['forma_pago' => $forma, 'propina' => $propina, 'propina_forma' => $propinaForma];
    if ($forma === 'EFECTIVO') {
        $cubrir = $total + ($propinaForma === 'EFECTIVO' ? $propina : 0);
        $billete = (int) azar([0 => 35, 5000 => 25, 10000 => 25, 50000 => 15]);
        $datos['efectivo_recibido'] = $billete ? (int) (ceil($cubrir / $billete) * $billete) : $cubrir;
    } elseif ($forma === 'MIXTO') {
        $datos['monto_efectivo'] = max(5000, min($total - 100, (int) (round($total * mt_rand(20, 70) / 100 / 5000) * 5000)));
        if ($datos['monto_efectivo'] >= $total) {
            $datos['forma_pago'] = 'TARJETA';
            unset($datos['monto_efectivo']);
        }
    }
    return $datos;
};

/** Datos fiscales ocasionales: factura con RTN o descuento de ley. */
$cliente = function (array $datos, int $articulos): array {
    if (prob(0.07)) {
        [$rtn, $nombre] = EMPRESAS[array_rand(EMPRESAS)];
        $datos += ['cliente_rtn' => $rtn, 'cliente_nombre' => $nombre];
    } elseif ($articulos <= 3 && prob(0.04)) {
        $datos += [
            'descuento_legal_id' => (int) azar([1 => 70, 2 => 15, 3 => 15]),
            'beneficiario_nombre' => BENEFICIARIOS[array_rand(BENEFICIARIOS)],
            'beneficiario_documento' => sprintf('0801%04d%05d', mt_rand(1932, 1965), mt_rand(10000, 99999)),
        ];
    }
    return $datos;
};

/** Despacho en cocina (Cocina tarda más que el Bar) y entrega en la mesa. */
$cocinaAtiende = function (array $ids, int $t, int $tienda, bool $entregar) use ($comandas, $agendar, $db): int {
    $ultima = $t;
    foreach ($ids as $id) {
        $esBar = $db->query("SELECT e.nombre = 'Bar' FROM comandas k JOIN estaciones e ON e.id = k.estacion_id WHERE k.id = $id")->fetchColumn();
        $listo = $t + ($esBar ? mt_rand(90, 300) : mt_rand(420, 1200));
        $agendar($listo, function () use ($comandas, $tienda, $id, $listo): void {
            reloj($listo);
            try {
                $comandas->despachar($tienda, $id);
            } catch (DomainException) {
                // se anuló todo lo que llevaba
            }
        });
        if ($entregar) {
            $servida = $listo + mt_rand(40, 180);
            $agendar($servida, function () use ($comandas, $tienda, $id, $servida): void {
                reloj($servida);
                try {
                    $comandas->entregar($tienda, $id);
                } catch (DomainException) {
                }
            });
            $ultima = max($ultima, $servida);
        }
    }
    return $ultima;
};

// Compras de los lunes antes de abrir: se repone hasta ~240 unidades, en cajas de 12
if ($dow === 1 && !$finDeAnio) {
    foreach (array_keys($tiendas) as $tienda) {
        foreach (SURTIDO as $proveedor => $productos) {
            $t = ts($fecha, sprintf('08:%02d', 5 + $proveedor * 12 + $tienda * 3));
            $agendar($t, function () use ($compras, $db, $tienda, $proveedor, $productos, $t, $fecha, $gerente, $admin): void {
                reloj($t);
                $lineas = [];
                foreach ($productos as $pid) {
                    $fila = $db->query("SELECT existencia, costo_promedio FROM inventario WHERE tienda_id = $tienda AND producto_id = $pid")->fetch();
                    $falta = 240 - (float) $fila['existencia'];
                    if ($falta >= 24) {
                        $alza = $fecha >= '2026-12-01' ? mt_rand(100, 104) : mt_rand(98, 102); // los proveedores subieron en diciembre
                        $lineas[] = ['producto_id' => $pid, 'cantidad' => ceil($falta / 12) * 12, 'costo' => (int) round($fila['costo_promedio'] * $alza / 100),
                            'tipo_impuesto' => $pid === 14 ? 'G18' : 'G15'];
                    }
                }
                if (!$lineas) {
                    return;
                }
                $n = 1 + (int) $db->query("SELECT COUNT(*) FROM compras WHERE proveedor_id = $proveedor")->fetchColumn();
                $compras->crear($tienda, $tienda === 1 ? $gerente : $admin, [
                    'proveedor_id' => $proveedor, 'numero_documento' => PREFIJO_PROVEEDOR[$proveedor] . sprintf('%08d', 4100 + $n * 7 + $tienda),
                    'fecha_documento' => $fecha, 'lineas' => $lineas, 'notas' => 'Pedido semanal',
                ], true);
            });
        }
    }
}

// La SAR autorizó un CAI nuevo para La Ceiba (el anterior vence el 15/11)
if ($fecha === '2026-11-12') {
    $agendar(ts($fecha, '09:00'), function () use ($db, $fecha): void {
        reloj(ts($fecha, '09:00'));
        $db->exec("INSERT INTO cai (tienda_id, cai, punto_emision, tipo_documento, rango_inicial, rango_final, correlativo_actual, fecha_limite)
                   VALUES (3, '6B2E91-A4C7D0-3F58E1-9C2B7A-D04E63-5B', '001', '01', 5001, 10000, 5000, '2027-11-12')");
    });
}

// Traslados entre tiendas cuando a una le falta
foreach (['2026-11-13' => [1, 2, 14, 24], '2026-12-11' => [1, 2, 14, 36], '2026-12-19' => [2, 3, 9, 24]] as $dia => [$o, $d, $p, $c]) {
    if ($fecha === $dia) {
        $agendar(ts($fecha, '09:30'), function () use ($inventario, $fecha, $o, $d, $p, $c, $admin): void {
            reloj(ts($fecha, '09:30'));
            enTx(fn () => $inventario->trasladar($o, $d, $p, $c, $admin));
        });
    }
}

foreach ($tiendas as $tienda => $cfg) {
    $cajero = $cfg['cajero'];
    $agendar($tApertura, function () use ($caja, $tienda, $cajero, $tApertura, &$turnos): void {
        reloj($tApertura);
        $turnos[$tienda] = $caja->abrir($tienda, $cajero, 100000);
    });

    // Ventas de mostrador (también salen a cocina)
    $n = (int) round($cfg['mostrador'] * $factor * mt_rand(85, 115) / 100);
    for ($i = 0; $i < $n; $i++) {
        $t = $horaPico($tApertura + 900, $tCierre - 900);
        $agendar($t, function () use ($t, $tienda, $cajero, &$turnos, $pedidoMostrador, $carrito, $pago, $cliente, $facturacion, $comandas, $db, $cocinaAtiende, &$stats): void {
            reloj($t);
            $items = $pedidoMostrador();
            $datos = $cliente(['items' => $items], (int) array_sum(array_column($items, 'cantidad')));
            $total = $carrito->cotizar($tienda, $items, $datos['descuento_legal_id'] ?? null)['resumen']['total'];
            $datos += $pago($total, false);
            unset($datos['propina'], $datos['propina_forma']);
            $v = $facturacion->emitir($tienda, $cajero, $turnos[$tienda], $datos,
                $comandas->alFacturarMostrador($tienda, $cajero, $datos['cliente_nombre'] ?? ''));
            $ids = array_map('intval', $db->query('SELECT id FROM comandas WHERE venta_id = ' . $v['venta_id'])->fetchAll(PDO::FETCH_COLUMN));
            $cocinaAtiende($ids, $t, $tienda, false);
            $stats['mostrador']++;
        });
    }

    // Servicio en mesa (solo Morazán tiene salón)
    $n = (int) round($cfg['mesas'] * $factor * mt_rand(85, 115) / 100);
    for ($i = 0; $i < $n; $i++) {
        $t0 = $horaPico($tApertura + 1200, $tCierre - 6000);
        $agendar($t0, function () use ($t0, $tienda, $cajero, &$turnos, &$libreDesde, $capacidad, $meseros, $cuentas, $comandas, $db, $rondaMesa, $cocinaAtiende, $agendar,
            $pago, $cliente, $facturacion, $gerente, $tCierre, &$stats): void {
            $libres = array_keys(array_filter($libreDesde, fn ($hasta) => $hasta <= $t0));
            if (!$libres) {
                $stats['sin_mesa']++; // llegaron con el salón lleno y se fueron
                return;
            }
            $mesa = $libres[array_rand($libres)];
            $personas = min((int) azar([1 => 10, 2 => 35, 3 => 20, 4 => 22, 5 => 8, 6 => 5]), max(2, $capacidad[$mesa] ?? 4));
            $mesero = (int) azar($meseros);
            $noche = (int) date('G', $t0) >= 17;
            reloj($t0);
            $cuenta = $cuentas->abrir($tienda, $mesa, $mesero, $personas);
            $stats['mesas']++;

            $t1 = $t0 + mt_rand(120, 330);
            reloj($t1);
            $r1 = $cuentas->enviar($tienda, $cuenta, $mesero, $rondaMesa($personas, false, $noche));
            $fin = $cocinaAtiende($r1['comandas'], $t1, $tienda, true);
            if (prob(0.03)) { // el cliente cambió de idea antes de que saliera de cocina
                $tA = $t1 + mt_rand(60, 200);
                $agendar($tA, function () use ($cuentas, $comandas, $agendar, $db, $tienda, $cuenta, $gerente, $tA): void {
                    reloj($tA);
                    $items = array_filter($cuentas->obtener($tienda, $cuenta)['items'], fn ($x) => $x['estado'] === 'ACTIVO' && !$x['venta_id']);
                    if (!$items) {
                        return;
                    }
                    $cuentas->anularItem($tienda, end($items)['id'], $gerente, (string) azar(['El cliente cambió el pedido' => 60, 'Se tomó mal el pedido' => 40]));
                    // La estación recibe el aviso en rojo y lo da por enterado
                    foreach ($db->query("SELECT id FROM comandas WHERE cuenta_id = $cuenta AND tipo = 'ANULACION' AND estado = 'EN_COCINA'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
                        $tE = $tA + mt_rand(30, 150);
                        $agendar($tE, function () use ($comandas, $tienda, $id, $tE): void {
                            reloj($tE);
                            $comandas->despachar($tienda, (int) $id);
                        });
                    }
                });
            }
            if (prob(0.45)) {
                $t2 = $t0 + mt_rand(1800, 2700);
                $agendar($t2, function () use ($cuentas, $tienda, $cuenta, $mesero, $rondaMesa, $personas, $noche, $cocinaAtiende, $t2): void {
                    reloj($t2);
                    $r2 = $cuentas->enviar($tienda, $cuenta, $mesero, $rondaMesa($personas, true, $noche));
                    $cocinaAtiende($r2['comandas'], $t2, $tienda, true);
                });
                $fin = max($fin, $t2 + 1500);
            }
            $tCobro = min(max($fin, $t0 + mt_rand(3000, 4500)) + mt_rand(180, 480), $tCierre - 600);
            $libreDesde[$mesa] = $tCobro + 120;
            if (prob(0.7)) {
                $tPide = $tCobro - mt_rand(120, 300);
                $agendar($tPide, function () use ($cuentas, $tienda, $cuenta, $tPide): void {
                    reloj($tPide);
                    try {
                        $cuentas->pedirCuenta($tienda, $cuenta);
                    } catch (DomainException) {
                    }
                });
            }
            $agendar($tCobro, function () use ($cuentas, $tienda, $cuenta, $cajero, &$turnos, $personas, $pago, $cliente, $facturacion, $tCobro, &$stats): void {
                $pendientes = array_values(array_filter($cuentas->obtener($tienda, $cuenta)['items'], fn ($x) => $x['estado'] === 'ACTIVO' && !$x['venta_id']));
                if (!$pendientes) {
                    reloj($tCobro);
                    $cuentas->anular($tienda, $cuenta, $cajero, 'Se fueron sin consumir');
                    return;
                }
                // Cuenta dividida: cada quien paga lo suyo
                $grupos = [array_column($pendientes, 'id')];
                if ($personas >= 2 && count($pendientes) >= 3 && prob(0.2)) {
                    $mitad = (int) ceil(count($pendientes) / 2);
                    $grupos = [array_slice($grupos[0], 0, $mitad), array_slice($grupos[0], $mitad)];
                }
                foreach ($grupos as $k => $ids) {
                    $t = $tCobro + $k * mt_rand(60, 180);
                    reloj($t);
                    $datos = $cliente(['item_ids' => $ids], count($ids));
                    $total = $cuentas->cotizar($tienda, $cuenta, $ids, [], $datos['descuento_legal_id'] ?? null)['resumen']['total'];
                    $cuentas->cobrar($tienda, $cuenta, $cajero, $turnos[$tienda], $datos + $pago($total, true), $facturacion);
                    $stats['facturas_mesa']++;
                }
            });
        });
    }

    // Remesas a bóveda cuando se junta mucho efectivo
    foreach ($finDeAnio ? ['12:30'] : ['15:30', '19:30'] as $hora) {
        $t = ts($fecha, $hora);
        $agendar($t, function () use ($caja, &$turnos, $tienda, $cajero, $t): void {
            reloj($t);
            $esperado = $caja->resumen($turnos[$tienda])['efectivo_esperado'];
            if ($esperado > 400000) {
                $caja->movimiento($turnos[$tienda], $cajero, 'RETIRO', (int) (floor(($esperado - 150000) / 50000) * 50000), 'Remesa a bóveda');
            }
        });
    }

    // Cierre: propinas a los meseros, arqueo por denominación y, a veces, una diferencia explicada
    $agendar($tCierre, function () use ($caja, &$turnos, $tienda, $cajero, $tCierre): void {
        reloj($tCierre - 180);
        $r = $caja->resumen($turnos[$tienda]);
        if ($r['propinas_efectivo'] > 0) {
            $caja->movimiento($turnos[$tienda], $cajero, 'RETIRO', $r['propinas_efectivo'], 'Pago de propinas a meseros');
        }
        reloj($tCierre);
        $esperado = $caja->resumen($turnos[$tienda])['efectivo_esperado'];
        $caso = azar(['cuadra' => 84, 'faltante' => 11, 'sobrante' => 5]);
        $dif = match ($caso) {
            'faltante' => -mt_rand(1, 16) * 500,
            'sobrante' => mt_rand(1, 6) * 500,
            default => 0,
        };
        $notas = match ($caso) {
            'faltante' => (string) azar(['Vuelto mal entregado en hora pico' => 50, 'Billete de L 20 que no apareció' => 25, 'Error al cobrar una mesa' => 25]),
            'sobrante' => 'Cliente no esperó su cambio',
            default => '',
        };
        $contado = max(0, $esperado + $dif);
        $conteo = [];
        foreach (array_merge(...array_values(CajaService::DENOMINACIONES)) as $d) {
            if ($piezas = intdiv($contado, $d)) {
                $conteo[$d] = $piezas;
                $contado -= $piezas * $d;
            }
        }
        // No hay monedas de 5 centavos: un esperado que termina en 5 nunca cuadra exacto
        if ($notas === '' && CajaService::totalConteo($conteo) !== $esperado) {
            $notas = 'Diferencia de centavos por redondeo de monedas';
        }
        $caja->cerrar($turnos[$tienda], $cajero, $conteo, $notas);
    });

    // Mermas de los domingos y conteo físico de fin de mes
    if ($dow === 7 || in_array($fecha, ['2026-11-30', '2026-12-30'], true)) {
        $t = $tCierre + 600;
        $agendar($t, function () use ($inventario, $tienda, $t, $dow, $gerente, $admin, $fecha): void {
            reloj($t);
            $quien = $tienda === 1 ? $gerente : $admin;
            if ($dow === 7) {
                foreach ([12 => ['Producto vencido', mt_rand(0, 4)], 13 => ['Se dañó en la vitrina', mt_rand(0, 2)], 7 => ['Papas quemadas en freidora', mt_rand(0, 3)]] as $p => [$motivo, $c]) {
                    if ($c > 0) {
                        enTx(fn () => $inventario->ajustar($tienda, $p, 'MERMA', $c, $motivo, $quien));
                    }
                }
            } else {
                foreach (array_rand(array_flip(range(1, 14)), 3) as $p) {
                    $c = mt_rand(-3, 3) ?: 1;
                    enTx(fn () => $inventario->ajustar($tienda, $p, 'AJUSTE', $c, 'Conteo físico de fin de mes', $quien));
                }
            }
        });
    }
}

// Una compra de la Panificadora quedó registrada en borrador: llega el lunes
if ($fecha === '2026-12-30') {
    $agendar(ts($fecha, '16:00'), function () use ($compras, $fecha, $gerente): void {
        reloj(ts($fecha, '16:00'));
        $compras->crear(1, $gerente, ['proveedor_id' => 3, 'numero_documento' => '002-001-01-00004999', 'fecha_documento' => $fecha,
            'lineas' => [['producto_id' => 12, 'cantidad' => 48, 'costo' => 980, 'tipo_impuesto' => 'G15'], ['producto_id' => 13, 'cantidad' => 36, 'costo' => 1100, 'tipo_impuesto' => 'G15']],
            'notas' => 'Pedido de Año Nuevo: se recibe el lunes'], false);
    });
}

while (!$agenda->isEmpty()) {
    $s = $agenda->extract();
    ($s->fn)();
}
$db->exec('SET timestamp = DEFAULT');
printf("%s: %d ventas de mostrador, %d mesas (%d facturas), %d se fueron sin mesa\n",
    $fecha, $stats['mostrador'], $stats['mesas'], $stats['facturas_mesa'], $stats['sin_mesa']);
