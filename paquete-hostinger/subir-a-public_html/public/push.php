<?php
declare(strict_types=1);

/**
 * Lo que lee el teléfono cuando le llega un aviso con la pantalla apagada.
 * No usa la sesión (pudo vencer): se identifica con la clave secreta de su suscripción.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Catalogo\CatalogoRepository;
use App\Cocina\ComandasService;
use App\Mesas\AvisosService;
use App\Mesas\CuentasService;
use App\Mesas\MenuQrService;
use App\Support\Database;
use App\Support\PushService;
use App\Ventas\CarritoService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    $db = Database::pdo();
    $push = new PushService($db);
    $u = $push->porClave((string) ($_GET['c'] ?? ''));
    if (!$u || $u['tienda_id'] === null) {
        http_response_code(404);
        echo json_encode(['avisos' => []]);
        exit;
    }
    $catalogo = new CatalogoRepository($db);
    $carrito = new CarritoService($catalogo);
    $menuQr = new MenuQrService($db, $catalogo, $carrito, new CuentasService($db, $carrito, new ComandasService($db)));
    $avisos = (new AvisosService($db, $menuQr))->paraUsuario($u['tienda_id'], $u);
    if ($push->tomarPrueba($u['id'])) {
        array_unshift($avisos, ['clave' => 'prueba' . time(), 'titulo' => 'Notificaciones activadas', 'segundos' => 0,
            'texto' => 'Así le llegarán los pedidos de las mesas y los platos listos, aunque la pantalla esté apagada.', 'url' => 'index.php']);
    }
    echo json_encode(['avisos' => array_map(
        fn ($a) => ['clave' => $a['clave'], 'titulo' => $a['titulo'], 'texto' => $a['texto'], 'url' => $a['url'], 'segundos' => $a['segundos']],
        $avisos
    )], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    echo json_encode(['avisos' => []]);
}
