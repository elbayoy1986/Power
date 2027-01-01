<?php
declare(strict_types=1);

/*
 * Pruebas del menú QR en la mesa y de los avisos al personal (en pantalla y al teléfono).
 * Use una base de PRUEBA recién cargada con schema.sql + seed.sql:
 *   DB_DSN='mysql:host=127.0.0.1;dbname=power_pos;charset=utf8mb4' DB_USER=... DB_PASS=... php tests/menu_qr.php
 */
use App\Caja\CajaService;
use App\Catalogo\CatalogoRepository;
use App\Cocina\ComandasService;
use App\Mesas\AvisosService;
use App\Mesas\CuentasService;
use App\Mesas\MenuQrService;
use App\Support\Fotos;
use App\Support\PushService;
use App\Ventas\CarritoService;
use App\Ventas\FacturacionService;

require __DIR__ . '/_ayuda.php';

$T = 1;
[$ADMIN, $CAJERO, $ANA, $LUIS] = [1, 2, 3, 4];
$mesa = fn (string $nombre) => (int) $db->query('SELECT id FROM mesas WHERE tienda_id = 1 AND nombre = ' . $db->quote($nombre))->fetchColumn();
$catalogo = new CatalogoRepository($db);
$carrito = new CarritoService($catalogo);
$comandas = new ComandasService($db);
$cuentas = new CuentasService($db, $carrito, $comandas);
$qr = new MenuQrService($db, $catalogo, $carrito, $cuentas);
$avisos = new AvisosService($db, $qr);
$usuario = fn (int $id) => ['id' => $id, 'rol' => $db->query("SELECT rol FROM usuarios WHERE id = $id")->fetchColumn()];
$token = fn (string $nombre) => (string) $db->query('SELECT qr_token FROM mesas WHERE tienda_id = 1 AND nombre = ' . $db->quote($nombre))->fetchColumn();
$tipos = fn (array $lista) => array_map(fn ($a) => $a['tipo'] . ':' . $a['mesa_id'], $lista);

$combo = ['tipo' => 'COMBO', 'combo_id' => 1, 'cantidad' => 1, 'opciones' => [1, 6, 9], 'nota' => 'Sin cebolla'];
$cerveza = ['tipo' => 'PRODUCTO', 'producto_id' => 14, 'cantidad' => 2];

echo "Nivel del módulo y códigos de las mesas\n";
prueba('sin la llave en config.php el módulo está apagado', function () {
    unset($GLOBALS['config']['menu_qr']);
    igual(0, MenuQrService::nivel());
    $GLOBALS['config']['menu_qr'] = 7;
    igual(2, MenuQrService::nivel(), 'se limita a 2');
});
prueba('cada mesa recibe un código secreto distinto', function () use ($qr, $T) {
    $mesas = $qr->mesasConQr($T);
    $codigos = array_column($mesas, 'qr_token');
    igual(count($mesas), count(array_unique($codigos)));
    igual(true, count($mesas) >= 12 && !array_filter($codigos, fn ($c) => !preg_match('/^[a-f0-9]{24}$/', $c)));
});
prueba('el código abre su mesa; uno inventado o mal formado no', function () use ($qr, $token, $mesa) {
    igual($mesa('5'), $qr->mesaPorToken($token('5'))['id']);
    igual(null, $qr->mesaPorToken(str_repeat('a', 24)));
    igual(null, $qr->mesaPorToken("' OR 1=1 --"));
});
prueba('cambiar el código invalida el QR impreso anterior', function () use ($qr, $token, $mesa, $T) {
    $viejo = $token('T4');
    $nuevo = $qr->regenerarToken($T, $mesa('T4'));
    igual([null, $mesa('T4')], [$qr->mesaPorToken($viejo), $qr->mesaPorToken($nuevo)['id'] ?? null]);
    rechaza('no encontrada', fn () => $qr->regenerarToken(2, $mesa('T4')));
});
prueba('una mesa desactivada no abre el menú', function () use ($db, $qr, $token, $mesa) {
    $db->exec('UPDATE mesas SET activa = 0 WHERE id = ' . $mesa('T3'));
    igual(null, $qr->mesaPorToken($token('T3')));
    $db->exec('UPDATE mesas SET activa = 1 WHERE id = ' . $mesa('T3'));
});

echo "Lo que ve el cliente\n";
prueba('el menú trae familias con productos, combos y fotos', function () use ($qr, $db, $T) {
    $db->exec("UPDATE productos SET imagen = 'abcdef0123456789abcd.webp' WHERE id = 14");
    $db->exec('UPDATE productos SET vendible_solo = 0 WHERE id = 1');
    $m = $qr->menu($T);
    $db->exec('UPDATE productos SET vendible_solo = 1 WHERE id = 1');
    $todos = array_merge(...array_column($m['familias'], 'articulos'));
    $cerveza = current(array_filter($todos, fn ($a) => $a['tipo'] === 'PRODUCTO' && $a['id'] === 14));
    igual('fotos/abcdef0123456789abcd.webp', $cerveza['foto']);
    igual(true, (bool) array_filter($todos, fn ($a) => $a['tipo'] === 'COMBO' && $a['grupos']), 'combos con sus grupos');
    igual(false, (bool) array_filter($todos, fn ($a) => $a['tipo'] === 'PRODUCTO' && $a['id'] === 1), 'lo que solo va en combos no aparece suelto');
    igual(false, (bool) array_filter($m['familias'], fn ($f) => !$f['articulos']), 'sin familias vacías');
});
prueba('el menú respeta el precio de la tienda', function () use ($qr, $db, $T) {
    $db->exec('INSERT INTO precios_tienda (tienda_id, producto_id, precio_centavos) VALUES (1, 14, 6000) ON DUPLICATE KEY UPDATE precio_centavos = 6000');
    $todos = array_merge(...array_column($qr->menu($T)['familias'], 'articulos'));
    igual(6000, current(array_filter($todos, fn ($a) => $a['tipo'] === 'PRODUCTO' && $a['id'] === 14))['precio']);
    $db->exec('DELETE FROM precios_tienda WHERE tienda_id = 1 AND producto_id = 14');
});
prueba('la promoción de hoy se ve en el artículo y en la franja', function () use ($qr, $db, $T) {
    $db->exec("INSERT INTO promociones (nombre, tipo, cantidad_n, cantidad_m, fecha_inicio, fecha_fin, dias_semana, hora_inicio, hora_fin, activa)
               VALUES ('2x1 Cerveza QR', 'NXM', 2, 1, CURDATE() - INTERVAL 1 DAY, CURDATE() + INTERVAL 1 DAY, '1234567', '00:00:00', '23:59:59', 1)");
    $id = (int) $db->lastInsertId();
    $db->exec("INSERT INTO promocion_items (promocion_id, grupo, producto_id) VALUES ($id, 'A', 14)");
    $m = $qr->menu($T);
    $todos = array_merge(...array_column($m['familias'], 'articulos'));
    igual(['2x1 Cerveza QR'], current(array_filter($todos, fn ($a) => $a['tipo'] === 'PRODUCTO' && $a['id'] === 14))['promos']);
    igual(true, in_array(['nombre' => '2x1 Cerveza QR', 'regla' => '2x1'], $m['promociones'], true));
});
prueba('el total del cliente sale del mismo motor de la caja (con el 2x1)', function () use ($qr, $carrito, $T, $cerveza, $combo) {
    $r = $qr->cotizar($T, [$cerveza, $combo]);
    igual($carrito->cotizar($T, [$cerveza, $combo], null)['resumen']['total'], $r['total']);
    igual(true, $r['descuento'] > 0 && in_array('2x1 Cerveza QR', $r['promociones'], true));
    igual('Hamburguesa Clásica, Papas Medianas, Refresco Mediano', $r['lineas'][1]['detalle']);
});

echo "Pedidos desde la mesa\n";
$solicitud = 0;
prueba('con nivel 1 (solo menú) no se puede pedir', function () use ($qr, $token, $cerveza) {
    $GLOBALS['config']['menu_qr'] = 1;
    rechaza('se toman con el mesero', fn () => $qr->pedir($token('5'), ['items' => [$cerveza]]));
    rechaza('en persona', fn () => $qr->llamar($token('5'), 'MESERO'));
    $GLOBALS['config']['menu_qr'] = 2;
});
prueba('con los pedidos en pausa tampoco, pero se puede llamar al mesero', function () use ($qr, $token, $cerveza, $T, $db) {
    $qr->pausarPedidos($T, true);
    rechaza('se toman con el mesero', fn () => $qr->pedir($token('5'), ['items' => [$cerveza]]));
    $r = $qr->llamar($token('5'), 'MESERO');
    igual(false, $r['repetido']);
    $db->exec('DELETE FROM solicitudes_mesa');
    $qr->pausarPedidos($T, false);
});
prueba('pedidos inválidos se rechazan con mensaje claro', function () use ($qr, $token, $cerveza) {
    rechaza('al menos un artículo', fn () => $qr->pedir($token('5'), ['items' => []]));
    rechaza('Producto no disponible', fn () => $qr->pedir($token('5'), ['items' => [['tipo' => 'PRODUCTO', 'producto_id' => 9999, 'cantidad' => 1]]]));
    rechaza('Seleccione', fn () => $qr->pedir($token('5'), ['items' => [['tipo' => 'COMBO', 'combo_id' => 1, 'cantidad' => 1, 'opciones' => []]]]));
    rechaza('de 1 a 20', fn () => $qr->pedir($token('5'), ['items' => [['tipo' => 'PRODUCTO', 'producto_id' => 14, 'cantidad' => 21]]]));
    rechaza('muy grande', fn () => $qr->pedir($token('5'), ['items' => array_fill(0, 31, $cerveza)]));
    rechaza('1 a 99', fn () => $qr->pedir($token('5'), ['items' => [$cerveza], 'personas' => 150]));
    rechaza('ya no es válido', fn () => $qr->pedir(str_repeat('b', 24), ['items' => [$cerveza]]));
});
prueba('el cliente envía su pedido: queda esperando al mesero, no va a cocina', function () use ($qr, $token, $cerveza, $combo, $db, &$solicitud) {
    $antes = (int) $db->query('SELECT COUNT(*) FROM comandas')->fetchColumn();
    $r = $qr->pedir($token('5'), ['items' => [$cerveza, $combo], 'personas' => 3, 'nombre' => '  <b>Marta</b> ']);
    $solicitud = $r['id'];
    $s = $db->query("SELECT * FROM solicitudes_mesa WHERE id = $solicitud")->fetch();
    igual(['PEDIDO', 'PENDIENTE', 3, 'Marta'], [$s['tipo'], $s['estado'], (int) $s['personas'], $s['nombre']]);
    igual($antes, (int) $db->query('SELECT COUNT(*) FROM comandas')->fetchColumn(), 'nada sale a cocina todavía');
});
prueba('el mesero ve el pedido con sus artículos, nota y total', function () use ($qr, $T, $mesa, &$solicitud) {
    $p = current($qr->pendientes($T, $mesa('5')));
    igual([$solicitud, 'PEDIDO', 3, null], [$p['id'], $p['tipo'], $p['personas'], $p['cuenta_id']]);
    igual([2, 1], array_column($p['pedido']['lineas'], 'cantidad'));
    igual(['Sin cebolla'], $p['pedido']['notas']);
    igual(true, $p['pedido']['total'] > 0);
});
prueba('no se acumulan más de 3 pedidos esperando en una mesa', function () use ($qr, $token, $cerveza, $db) {
    $qr->pedir($token('5'), ['items' => [$cerveza]]);
    $qr->pedir($token('5'), ['items' => [$cerveza]]);
    rechaza('esperando confirmación', fn () => $qr->pedir($token('5'), ['items' => [$cerveza]]));
    $db->exec("DELETE FROM solicitudes_mesa WHERE id > (SELECT id FROM (SELECT MIN(id) AS id FROM solicitudes_mesa) x)");
});
prueba('llamar al mesero dos veces no duplica el aviso', function () use ($qr, $token) {
    $a = $qr->llamar($token('5'), 'MESERO');
    $b = $qr->llamar($token('5'), 'MESERO');
    igual([false, true, $a['id']], [$a['repetido'], $b['repetido'], $b['id']]);
    rechaza('no válido', fn () => $qr->llamar($token('5'), 'COCINERO'));
});
prueba('sin cuenta abierta no se pide la cuenta', fn () => rechaza('todavía no tiene cuenta', fn () => $qr->llamar($token('5'), 'CUENTA')));

echo "Avisos al personal\n";
prueba('mesa libre: el aviso les llega a todos los meseros y a caja', function () use ($avisos, $usuario, $T, $ANA, $LUIS, $CAJERO, $mesa, $tipos) {
    foreach ([$ANA, $LUIS, $CAJERO] as $u) {
        igual(['PEDIDO:' . $mesa('5'), 'MESERO:' . $mesa('5')], $tipos($avisos->paraUsuario($T, $usuario($u))), "usuario $u");
    }
    igual([$ANA, $LUIS], $avisos->destinatariosMesa($T, $mesa('5')), 'teléfonos que suenan');
});
prueba('el salón marca la mesa con lo que espera', function () use ($qr, $T, $mesa) {
    igual(['PEDIDO' => 1, 'MESERO' => 1], $qr->pendientesPorMesa($T)[$mesa('5')]);
});
prueba('Ana confirma: la mesa se abre a su nombre y el pedido sale a cocina', function () use ($qr, $cuentas, $usuario, $db, $T, $ANA, $mesa, &$solicitud) {
    $r = $qr->confirmar($T, $solicitud, $usuario($ANA));
    $c = $cuentas->obtener($T, $r['cuenta_id']);
    igual([$mesa('5'), 'Ana (mesera)', 3, 1], [$c['mesa_id'], $c['mesero'], $c['comensales'], $r['ronda']]);
    igual(true, count($r['comandas']) >= 1, 'comandas a cocina');
    $s = $db->query("SELECT * FROM solicitudes_mesa WHERE id = $solicitud")->fetch();
    igual(['ATENDIDA', $ANA, $r['cuenta_id'], 1], [$s['estado'], (int) $s['atendida_por'], (int) $s['cuenta_id'], (int) $s['ronda']]);
});
prueba('si otro compañero ya lo confirmó, no se envía dos veces', fn () => rechaza('Otro compañero', fn () => $qr->confirmar($T, $solicitud, $usuario($LUIS))));
prueba('con la mesa ocupada, sus avisos ya solo le llegan a Ana (y a caja)', function () use ($avisos, $usuario, $T, $ANA, $LUIS, $CAJERO, $mesa, $tipos) {
    igual(['MESERO:' . $mesa('5')], $tipos($avisos->paraUsuario($T, $usuario($ANA))));
    igual([], $tipos($avisos->paraUsuario($T, $usuario($LUIS))));
    igual(['MESERO:' . $mesa('5')], $tipos($avisos->paraUsuario($T, $usuario($CAJERO))));
    igual([$ANA], $avisos->destinatariosMesa($T, $mesa('5')));
});
prueba('Ana atiende la llamada', function () use ($qr, $avisos, $usuario, $db, $T, $ANA) {
    $id = (int) $db->query("SELECT id FROM solicitudes_mesa WHERE tipo = 'MESERO'")->fetchColumn();
    $qr->atender($T, $id, $ANA);
    igual([], $avisos->paraUsuario($T, $usuario($ANA)));
    rechaza('Otro compañero', fn () => $qr->atender($T, $id, $ANA));
});
prueba('un segundo pedido se suma como otra ronda de la misma cuenta', function () use ($qr, $token, $usuario, $T, $ANA, $cerveza) {
    $r = $qr->confirmar($T, $qr->pedir($token('5'), ['items' => [$cerveza]])['id'], $usuario($ANA));
    igual(2, $r['ronda']);
});
prueba('"Mi cuenta" muestra lo pedido con su estado en cocina y el total', function () use ($qr, $token, $cuentas, $T, $mesa, &$solicitud) {
    $e = $qr->estadoMesa($token('5'), [$solicitud]);
    igual('Ana (mesera)', $e['cuenta']['mesero']);
    igual(['EN_COCINA'], array_values(array_unique(array_column($e['cuenta']['items'], 'cocina'))));
    igual($cuentas->cotizar($T, $cuentas->activaDeMesa($T, $mesa('5')))['resumen']['total'], $e['cuenta']['total']);
    igual([['id' => $solicitud, 'tipo' => 'PEDIDO', 'estado' => 'ATENDIDA', 'motivo' => null]], $e['solicitudes']);
});
prueba('el cliente solo ve sus solicitudes de esta mesa', function () use ($qr, $token, &$solicitud) {
    igual([], $qr->estadoMesa($token('6'), [$solicitud])['solicitudes']);
});
prueba('cocina despacha: Ana recibe "listo para servir" y su teléfono suena', function () use ($comandas, $avisos, $usuario, $db, $T, $ANA, $LUIS, $mesa) {
    $k = (int) $db->query('SELECT k.id FROM comandas k JOIN cuentas c ON c.id = k.cuenta_id WHERE c.mesa_id = ' . $mesa('5') . ' ORDER BY k.id LIMIT 1')->fetchColumn();
    $comandas->despachar($T, $k);
    igual(['LISTO:' . $mesa('5')], array_values(array_filter(array_map(fn ($a) => $a['tipo'] . ':' . $a['mesa_id'], $avisos->paraUsuario($T, $usuario($ANA))), fn ($x) => str_starts_with($x, 'LISTO'))));
    igual([$ANA], $avisos->destinatariosComanda($k));
    igual([], $avisos->paraUsuario($T, $usuario($LUIS)), 'a Luis no le toca');
    $comandas->entregar($T, $k);
    igual([], array_filter($avisos->paraUsuario($T, $usuario($ANA)), fn ($a) => $a['tipo'] === 'LISTO'), 'entregado: desaparece');
    igual([], $avisos->destinatariosComanda($k));
});
prueba('marcar el último artículo listo devuelve la comanda para avisar', function () use ($comandas, $db, $T, $mesa) {
    $k = (int) $db->query("SELECT k.id FROM comandas k JOIN cuentas c ON c.id = k.cuenta_id WHERE c.mesa_id = {$mesa('5')} AND k.estado = 'EN_COCINA' ORDER BY k.id LIMIT 1")->fetchColumn();
    $items = $db->query("SELECT id FROM comanda_items WHERE comanda_id = $k AND anulado = 0")->fetchAll(PDO::FETCH_COLUMN);
    $ultimo = array_pop($items);
    foreach ($items as $i) {
        igual(null, $comandas->marcarItem($T, (int) $i, true));
    }
    igual($k, $comandas->marcarItem($T, (int) $ultimo, true));
    igual(null, $comandas->marcarItem($T, (int) $ultimo, true), 'ya estaba lista: no se avisa otra vez');
});
prueba('pedir la cuenta avisa a Ana; al cerrar la mesa, los avisos viejos se van', function () use ($qr, $token, $db, $avisos, $usuario, $T, $ANA, $mesa) {
    $qr->llamar($token('5'), 'CUENTA');
    igual(true, in_array('CUENTA:' . $mesa('5'), $tipos = array_map(fn ($a) => $a['tipo'] . ':' . $a['mesa_id'], $avisos->paraUsuario($T, $usuario($ANA))), true));
    igual(['CUENTA'], $qr->estadoMesa($token('5'))['llamadas']);
    // Se cobra la mesa (aquí se marca directo: el cobro tiene sus propias pruebas)
    $db->exec("UPDATE cuentas SET estado = 'COBRADA', cerrada_en = NOW() + INTERVAL 1 SECOND WHERE mesa_id = {$mesa('5')} AND estado IN ('ABIERTA','POR_COBRAR')");
    igual([], $qr->pendientes($T, $mesa('5')), 'la mesa siguiente no hereda la llamada');
});
prueba('caja confirma una mesa libre y la asigna al mesero elegido', function () use ($qr, $token, $cuentas, $usuario, $T, $CAJERO, $LUIS, $mesa, $cerveza) {
    $id = $qr->pedir($token('7'), ['items' => [$cerveza], 'personas' => 2])['id'];
    $r = $qr->confirmar($T, $id, $usuario($CAJERO), 4, $LUIS);
    $c = $cuentas->obtener($T, $r['cuenta_id']);
    igual(['Luis (mesero)', 4], [$c['mesero'], $c['comensales']]);
});
prueba('el mesero rechaza con un motivo y el cliente lo ve', function () use ($qr, $token, $T, $LUIS) {
    $id = $qr->pedir($token('7'), ['items' => [['tipo' => 'PRODUCTO', 'producto_id' => 6, 'cantidad' => 1]]])['id'];
    $qr->rechazar($T, $id, $LUIS, 'Se acabaron las papas, le ofrezco otra cosa');
    igual(['estado' => 'RECHAZADA', 'motivo' => 'Se acabaron las papas, le ofrezco otra cosa'],
        array_intersect_key(current($qr->estadoMesa($token('7'), [$id])['solicitudes']), ['estado' => 1, 'motivo' => 1]));
});
prueba('si un artículo se agotó entre el pedido y la confirmación, no se abre nada a medias', function () use ($qr, $token, $cuentas, $usuario, $db, $T, $ANA, $mesa) {
    $id = $qr->pedir($token('8'), ['items' => [['tipo' => 'PRODUCTO', 'producto_id' => 12, 'cantidad' => 1]]])['id'];
    $db->exec('UPDATE productos SET activo = 0 WHERE id = 12');
    rechaza('no disponible', fn () => $qr->confirmar($T, $id, $usuario($ANA)));
    igual(null, $cuentas->activaDeMesa($T, $mesa('8')), 'la mesa sigue libre');
    igual('PENDIENTE', $db->query("SELECT estado FROM solicitudes_mesa WHERE id = $id")->fetchColumn());
    $db->exec('UPDATE productos SET activo = 1 WHERE id = 12');
});
prueba('un aviso de otra tienda no se puede atender', fn () => rechaza('no encontrado', fn () => $qr->confirmar(2, (int) $db->query("SELECT MAX(id) FROM solicitudes_mesa WHERE estado = 'PENDIENTE'")->fetchColumn(), $usuario($ANA))));
prueba('pedido de mostrador listo: le avisa al cajero que lo vendió', function () use ($db, $avisos, $usuario, $comandas, $T, $CAJERO, $ANA) {
    $caja = new CajaService($db);
    $turno = $caja->abrir($T, $CAJERO, 100000);
    $fact = new FacturacionService($db, new CarritoService(new CatalogoRepository($db)));
    $r = $fact->emitir($T, $CAJERO, $turno, ['items' => [['tipo' => 'PRODUCTO', 'producto_id' => 10, 'cantidad' => 1]], 'forma_pago' => 'EFECTIVO', 'recibido' => 100000],
        $comandas->alFacturarMostrador($T, $CAJERO, 'Carlos'));
    $k = (int) $db->query('SELECT id FROM comandas WHERE venta_id = ' . $r['venta_id'])->fetchColumn();
    $comandas->despachar($T, $k);
    $m = array_values(array_filter($avisos->paraUsuario($T, $usuario($CAJERO)), fn ($a) => $a['tipo'] === 'MOSTRADOR'));
    igual(['Mostrador · Carlos · listo'], array_column($m, 'titulo'));
    igual([$CAJERO], $avisos->destinatariosComanda($k));
    igual([], array_filter($avisos->paraUsuario($T, $usuario($ANA)), fn ($a) => $a['tipo'] === 'MOSTRADOR'));
    $comandas->entregar($T, $k);
    igual([], array_filter($avisos->paraUsuario($T, $usuario($CAJERO)), fn ($a) => $a['tipo'] === 'MOSTRADOR'));
});

echo "Notificaciones al teléfono (Web Push)\n";
$push = new PushService($db);
prueba('las claves del sistema se crean una sola vez', function () use ($push, $db) {
    $k = $push->clavePublica();
    igual(65, strlen(base64_decode(strtr($k, '-_', '+/'))), 'punto P-256 sin comprimir');
    igual($k, (new PushService($db))->clavePublica());
});
$sub = fn (string $endpoint) => ['endpoint' => $endpoint, 'keys' => ['p256dh' => PushService::b64("\x04" . random_bytes(64)), 'auth' => PushService::b64(random_bytes(16))]];
prueba('solo se aceptan suscripciones de los servicios de push de los navegadores', function () use ($push, $sub, $ANA, $T) {
    rechaza('suscripción válida', fn () => $push->suscribir($ANA, $T, $sub('https://evil.example.com/robar'), 'x', 'https://pos.test'));
    rechaza('suscripción válida', fn () => $push->suscribir($ANA, $T, $sub('http://fcm.googleapis.com/fcm/send/abc'), 'x', 'https://pos.test'));
    rechaza('suscripción válida', fn () => $push->suscribir($ANA, $T, ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc'], 'x', 'https://pos.test'));
    igual(32, strlen($push->suscribir($ANA, $T, $sub('https://fcm.googleapis.com/fcm/send/abc'), 'Chrome Android', 'https://pos.test')));
});
prueba('la tableta compartida avisa a quien entró de último y conserva su clave', function () use ($push, $sub, $db, $ANA, $LUIS, $T) {
    $c1 = $push->suscribir($ANA, $T, $sub('https://updates.push.services.mozilla.com/wpush/v2/tab'), 'Firefox', 'https://pos.test');
    $c2 = $push->suscribir($LUIS, $T, $sub('https://updates.push.services.mozilla.com/wpush/v2/tab'), 'Firefox', 'https://pos.test');
    igual($c1, $c2);
    igual(['id' => $LUIS, 'rol' => 'MESERO', 'tienda_id' => $T], array_intersect_key($push->porClave($c1), ['id' => 1, 'rol' => 1, 'tienda_id' => 1]));
    igual(null, $push->porClave('0123456789abcdef0123456789abcdef'));
    igual(null, $push->porClave("x' OR 1=1"));
});

// Un "servicio de push" falso en este equipo: anota lo que recibe y responde según la ruta
$dirFalso = sys_get_temp_dir() . '/push-falso-' . getmypid();
@mkdir($dirFalso);
file_put_contents("$dirFalso/index.php", '<?php file_put_contents(__DIR__ . "/recibido.json", json_encode(["ruta" => $_SERVER["REQUEST_URI"], "auth" => $_SERVER["HTTP_AUTHORIZATION"] ?? "", "ttl" => $_SERVER["HTTP_TTL"] ?? "", "urgencia" => $_SERVER["HTTP_URGENCY"] ?? ""]) . "\n", FILE_APPEND); http_response_code(str_contains($_SERVER["REQUEST_URI"], "vencida") ? 410 : 201);');
$servidor = proc_open(['php', '-S', '127.0.0.1:8977', '-t', $dirFalso, "$dirFalso/index.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $tubos);
usleep(400000);
prueba('el aviso al teléfono va firmado con las claves del sistema (VAPID)', function () use ($db, $ANA, $dirFalso) {
    $db->exec("INSERT INTO push_suscripciones (usuario_id, tienda_id, clave, endpoint, endpoint_hash, p256dh, auth) VALUES
               ($ANA, 1, '" . bin2hex(random_bytes(16)) . "', 'http://127.0.0.1:8977/enviar/ana', SHA2('falso-ana', 256), 'x', 'y')");
    $local = new PushService($db, ['127.0.0.1']);
    igual(1, $local->avisar([$ANA, $ANA]), 'un envío por equipo');
    $r = json_decode(trim((string) file_get_contents("$dirFalso/recibido.json")), true);
    igual(['/enviar/ana', '600', 'high'], [$r['ruta'], $r['ttl'], $r['urgencia']]);
    preg_match('/^vapid t=([^,]+), k=(.+)$/', $r['auth'], $m) || throw new RuntimeException('Encabezado VAPID mal formado: ' . $r['auth']);
    [$cab, $carga, $firma] = explode('.', $m[1]);
    $dec = fn ($s) => base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    $datos = json_decode($dec($carga), true);
    igual(['ES256', 'http://127.0.0.1:8977'], [json_decode($dec($cab), true)['alg'], $datos['aud']]);
    igual(true, $datos['exp'] > time() && $datos['exp'] <= time() + 24 * 3600);
    // Se verifica la firma con la clave pública que recibió el navegador
    $punto = $dec($m[2]);
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $punto;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $raw = $dec($firma);
    $entero = fn ($b) => (($b = ltrim($b, "\0")) !== '' && ord($b[0]) & 0x80 ? "\0" . $b : ($b === '' ? "\0" : $b));
    [$rr, $ss] = [$entero(substr($raw, 0, 32)), $entero(substr($raw, 32))];
    $seq = "\x02" . chr(strlen($rr)) . $rr . "\x02" . chr(strlen($ss)) . $ss;
    igual(1, openssl_verify("$cab.$carga", "\x30" . chr(strlen($seq)) . $seq, $pem, OPENSSL_ALGO_SHA256), 'firma válida');
});
prueba('si el teléfono desactivó las notificaciones, la suscripción se borra sola', function () use ($db, $LUIS) {
    $db->exec("INSERT INTO push_suscripciones (usuario_id, tienda_id, clave, endpoint, endpoint_hash, p256dh, auth) VALUES
               ($LUIS, 1, '" . bin2hex(random_bytes(16)) . "', 'http://127.0.0.1:8977/vencida', SHA2('falso-vencida', 256), 'x', 'y')");
    igual(0, (new PushService($db, ['127.0.0.1']))->avisar([$LUIS]));
    igual(0, (int) $db->query("SELECT COUNT(*) FROM push_suscripciones WHERE endpoint LIKE '%vencida'")->fetchColumn());
});
prueba('nunca se envía a una dirección fuera de los servicios de push', function () use ($db, $ANA, $dirFalso) {
    @unlink("$dirFalso/recibido.json");
    $db->exec("DELETE FROM push_suscripciones WHERE usuario_id = $ANA AND endpoint LIKE 'https://%'");
    igual(0, (new PushService($db))->avisar([$ANA]));
    igual(false, is_file("$dirFalso/recibido.json"), 'el servidor local no recibió nada');
});
prueba('la prueba al activar llega una sola vez', function () use ($push, $ANA) {
    $push->probar($ANA);
    igual([true, false], [$push->tomarPrueba($ANA), $push->tomarPrueba($ANA)]);
});
proc_terminate($servidor);
array_map('unlink', glob("$dirFalso/*"));
@rmdir($dirFalso);

echo "Fotos del menú\n";
prueba('una foto se reduce y se guarda limpia', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'foto');
    $img = imagecreatetruecolor(2000, 1000);
    imagefill($img, 0, 0, imagecolorallocate($img, 200, 60, 30));
    imagepng($img, $tmp);
    $nombre = Fotos::desdeArchivo($tmp);
    $ruta = Fotos::carpeta() . '/' . $nombre;
    [$w, $h] = getimagesize($ruta);
    igual([900, 450], [$w, $h]);
    Fotos::borrar($nombre);
    igual(false, is_file($ruta));
    unlink($tmp);
});
prueba('un archivo que no es imagen se rechaza aunque diga .jpg', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'foto') . '.jpg';
    file_put_contents($tmp, "<?php system(\$_GET['c']); ?>");
    rechaza('JPG, PNG o WebP', fn () => Fotos::desdeArchivo($tmp));
    unlink($tmp);
});
prueba('borrar nunca sale de la carpeta de fotos', function () {
    $fuera = dirname(Fotos::carpeta()) . '/no-borrar-' . getmypid() . '.txt';
    file_put_contents($fuera, 'x');
    Fotos::borrar('../no-borrar-' . getmypid() . '.txt');
    igual(true, is_file($fuera));
    unlink($fuera);
});

echo "\n$ok/" . ($ok + $fallos) . " pruebas del menú QR y avisos OK\n";
exit($fallos ? 1 : 0);
