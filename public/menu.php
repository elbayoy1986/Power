<?php
declare(strict_types=1);

/**
 * Menú QR de la mesa (lo que abre el cliente al escanear). No pide usuario ni contraseña:
 * el código secreto de la mesa va en el enlace (?m=...). Página y acciones JSON en el mismo archivo.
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

header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
$token = (string) ($_GET['m'] ?? '');
$accion = (string) ($_GET['a'] ?? '');
$nivel = MenuQrService::nivel();

function json_menu(array $datos, int $codigo = 200, ?callable $despues = null): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    if ($despues) {
        // El cliente ya tiene su respuesta; luego se despiertan los teléfonos del personal
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        try {
            $despues();
        } catch (Throwable $e) {
            error_log('Aviso al teléfono: ' . $e->getMessage());
        }
    }
    exit;
}

function pagina_simple(string $titulo, string $texto, int $codigo): never
{
    http_response_code($codigo);
    $t = htmlspecialchars($titulo);
    $x = htmlspecialchars($texto);
    echo "<!doctype html><html lang=\"es\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
        . "<title>$t</title><style>body{font-family:system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;margin:0;padding:1.5rem;text-align:center;color:#1f2430}"
        . "h1{font-size:1.4rem}p{color:#5b6271;max-width:30rem}</style></head><body><div><h1>$t</h1><p>$x</p></div></body></html>";
    exit;
}

if ($nivel === 0) {
    $accion === '' ? pagina_simple('Menú no disponible', 'Pida el menú a su mesero, por favor.', 404) : json_menu(['error' => 'Menú no disponible.'], 404);
}

try {
    $db = Database::pdo();
    $catalogo = new CatalogoRepository($db);
    $carrito = new CarritoService($catalogo);
    $cuentas = new CuentasService($db, $carrito, new ComandasService($db));
    $qr = new MenuQrService($db, $catalogo, $carrito, $cuentas);
    $mesa = $qr->mesaPorToken($token);
} catch (Throwable $e) {
    error_log((string) $e);
    $accion === '' ? pagina_simple('Un momento…', 'El menú no está disponible ahora mismo. Pida ayuda a su mesero.', 503) : json_menu(['error' => 'Intente de nuevo en un momento.'], 503);
}
if (!$mesa) {
    $accion === '' ? pagina_simple('Este código QR ya no es válido', 'Pida ayuda a su mesero: le dará el código actualizado de la mesa.', 404) : json_menu(['error' => 'Este código QR ya no es válido.'], 404);
}

if ($accion !== '') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        json_menu(['error' => 'Solicitud no válida.'], 415);
    }
    $entrada = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];
    $avisarMesa = fn () => (new PushService($db))->avisar((new AvisosService($db, $qr))->destinatariosMesa($mesa['tienda_id'], $mesa['id']));
    try {
        switch ($accion) {
            case 'cotizar':
                json_menu($qr->cotizar($mesa['tienda_id'], (array) ($entrada['items'] ?? [])));
            case 'pedir':
                $r = $qr->pedir($token, $entrada);
                json_menu(['id' => $r['id']], 200, $avisarMesa);
            case 'llamar':
                $r = $qr->llamar($token, (string) ($entrada['tipo'] ?? ''));
                json_menu(['id' => $r['id'], 'repetido' => $r['repetido']], 200, $r['repetido'] ? null : $avisarMesa);
            case 'estado':
                json_menu($qr->estadoMesa($token, explode(',', (string) ($_GET['ids'] ?? ''))));
            default:
                json_menu(['error' => 'Acción desconocida.'], 404);
        }
    } catch (InvalidArgumentException | DomainException $e) {
        json_menu(['error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        error_log((string) $e);
        json_menu(['error' => 'No se pudo completar. Intente de nuevo o llame al mesero.'], 500);
    }
}

$menu = $qr->menu($mesa['tienda_id']);
$pedidos = $nivel >= 2 && $mesa['qr_pedidos'];
$version = fn (string $r) => $r . '?v=' . (@filemtime(__DIR__ . '/' . $r) ?: 1);
$datos = [
    'token' => $token, 'nivel' => $nivel, 'pedidos' => $pedidos,
    'mesa' => $mesa['nombre'], 'tienda' => $mesa['tienda'], 'familias' => $menu['familias'],
];
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#d93a1e">
  <meta name="robots" content="noindex">
  <title>Menú · <?= htmlspecialchars($mesa['tienda']) ?></title>
  <link rel="icon" href="assets/icono-192.png">
  <link rel="stylesheet" href="<?= $version('assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
  <link rel="stylesheet" href="<?= $version('assets/menu.css') ?>">
</head>
<body>
<header class="m-cab">
  <div>
    <h1><?= htmlspecialchars($mesa['tienda']) ?></h1>
    <p><i class="bi bi-geo-alt-fill"></i> Mesa <?= htmlspecialchars($mesa['nombre']) ?> · <?= htmlspecialchars($mesa['zona']) ?></p>
  </div>
  <?php if ($nivel >= 2): ?><button class="m-cuenta-btn" id="btn-mi-cuenta"><i class="bi bi-receipt"></i><span>Mi cuenta</span></button><?php endif; ?>
</header>

<?php if ($menu['promociones']): ?>
<section class="m-promos" aria-label="Promociones de hoy">
  <?php foreach ($menu['promociones'] as $p): ?>
    <div class="m-promo"><i class="bi bi-stars"></i><span><b><?= htmlspecialchars($p['nombre']) ?></b><small><?= htmlspecialchars($p['regla']) ?></small></span></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<?php if ($nivel >= 2 && !$pedidos): ?>
  <p class="m-nota"><i class="bi bi-info-circle-fill"></i> En este momento los pedidos se toman con el mesero. Puede llamarlo con el botón de abajo.</p>
<?php elseif ($nivel === 1): ?>
  <p class="m-nota"><i class="bi bi-info-circle-fill"></i> Cuando esté listo, su mesero le toma el pedido.</p>
<?php endif; ?>

<nav class="m-familias" id="familias" aria-label="Familias del menú"></nav>
<main class="m-menu" id="menu"></main>
<div class="m-estado" id="estado-pedido" hidden></div>

<?php if ($nivel >= 2): ?>
<footer class="m-pie">
  <button class="m-btn secundario" id="btn-llamar"><i class="bi bi-hand-index-thumb"></i> Llamar al mesero</button>
  <?php if ($pedidos): ?><button class="m-btn primario" id="btn-carrito" disabled><i class="bi bi-bag"></i> <span id="carrito-resumen">Su pedido</span></button><?php endif; ?>
</footer>
<?php endif; ?>

<div class="m-hoja-fondo" id="hoja-fondo" hidden></div>
<section class="m-hoja" id="hoja" role="dialog" aria-modal="true" hidden></section>
<div class="m-toast" id="toast" role="status" hidden></div>

<script id="datos-menu" type="application/json"><?= json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= $version('assets/menu.js') ?>"></script>
</body>
</html>
