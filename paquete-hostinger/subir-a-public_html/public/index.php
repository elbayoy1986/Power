<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Support\Auth;
use App\Support\Database;

Auth::iniciar();

// Si algo falla sin control: el detalle va al registro de errores del servidor y la persona ve qué pasó y cómo volver
set_exception_handler(function (Throwable $e): void {
    $paraUsuario = $e instanceof DomainException || $e instanceof InvalidArgumentException;
    if (!$paraUsuario) {
        error_log((string) $e);
    }
    if (!headers_sent()) {
        http_response_code($paraUsuario ? 422 : 500);
    }
    $mensaje = $paraUsuario ? $e->getMessage() : 'Ocurrió un error inesperado y no se guardó nada de esta operación. Intente de nuevo; si se repite, avise al administrador.';
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>No se pudo completar · Power POS</title><link rel="stylesheet" href="' . recurso('assets/app.css') . '"></head>'
        . '<body class="pantalla-login"><div class="tarjeta login"><h1 class="marca">Power<span>POS</span></h1>'
        . '<div class="aviso error">' . e($mensaje) . '</div>'
        . '<a class="btn primario grande" href="javascript:history.back()">Volver</a></div></body></html>';
});

function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function lps(int|string|null $centavos): string
{
    return App\Support\Money::fmt((int) $centavos);
}

/**
 * Dirección de un archivo de public/ con su versión (?v=fecha del archivo). Al subir uno nuevo cambia la
 * dirección y el navegador, el teléfono del mesero o la caché de Hostinger lo descargan de nuevo.
 */
function recurso(string $ruta): string
{
    $archivo = __DIR__ . '/' . $ruta;
    return e($ruta . (is_file($archivo) ? '?v=' . filemtime($archivo) : ''));
}

function redirigir(string $pagina, string $msg = ''): never
{
    if ($msg !== '') {
        $_SESSION['flash'] = $msg;
    }
    header('Location: index.php?p=' . $pagina);
    exit;
}

$rutas = [
    'login'        => ['vista' => 'login', 'roles' => null],
    'pos'          => ['vista' => 'pos', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO']],
    'factura'      => ['vista' => 'factura', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO']],
    'caja'         => ['vista' => 'caja', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO']],
    'cierre'       => ['vista' => 'cierre', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO']],
    'productos'    => ['vista' => 'productos', 'roles' => ['ADMIN', 'GERENTE']],
    'inventario'   => ['vista' => 'inventario', 'roles' => ['ADMIN', 'GERENTE']],
    'compras'      => ['vista' => 'compras', 'roles' => ['ADMIN', 'GERENTE']],
    'combos'       => ['vista' => 'combos', 'roles' => ['ADMIN', 'GERENTE']],
    'promociones'  => ['vista' => 'promociones', 'roles' => ['ADMIN', 'GERENTE']],
    'descuentos'   => ['vista' => 'descuentos', 'roles' => ['ADMIN']],
    'cai'          => ['vista' => 'cai', 'roles' => ['ADMIN']],
    'erp'          => ['vista' => 'erp', 'roles' => ['ADMIN', 'GERENTE']],
    // Restaurante: salón, cuenta de mesa, cocina e impresos
    'salon'        => ['vista' => 'salon', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO', 'MESERO']],
    'mesa'         => ['vista' => 'mesa', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO', 'MESERO']],
    'precuenta'    => ['vista' => 'precuenta', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO', 'MESERO']],
    'cocina'       => ['vista' => 'cocina', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO', 'COCINA']],
    'comanda'      => ['vista' => 'comanda', 'roles' => ['ADMIN', 'GERENTE', 'CAJERO', 'MESERO', 'COCINA']],
    'salon_config' => ['vista' => 'salon_config', 'roles' => ['ADMIN', 'GERENTE']],
    'configuracion'=> ['vista' => 'configuracion', 'roles' => ['ADMIN', 'GERENTE']],
    'personal'     => ['vista' => 'personal', 'roles' => ['ADMIN', 'GERENTE']],
    'menu_qr'      => ['vista' => 'menu_qr', 'roles' => ['ADMIN', 'GERENTE']],
];

// Sin página: cada rol entra a su pantalla (caja, salón, cocina o tablero)
$p = ($_GET['p'] ?? '') ?: (Auth::usuario() ? Auth::inicio(Auth::usuario()['rol']) : 'login');

if ($p === 'logout') {
    session_destroy();
    redirigir('login');
}

// Cambio de tienda (solo usuarios sin tienda fija)
if ($p === 'tienda' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = Auth::requerir(['ADMIN', 'GERENTE']);
    Auth::verificarCsrf($_POST['csrf'] ?? null);
    if ($u['tienda_id'] === null) {
        $_SESSION['tienda_id'] = (int) $_POST['tienda_id'];
    }
    redirigir($_POST['volver'] ?? 'pos');
}

$ruta = $rutas[$p] ?? $rutas[Auth::usuario() ? Auth::inicio(Auth::usuario()['rol']) : 'login'];
$usuario = $ruta['roles'] ? Auth::requerir($ruta['roles']) : null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $p !== 'login') {
    Auth::verificarCsrf($_POST['csrf'] ?? null);
}

$db = $usuario || $p === 'login' ? Database::pdo() : null;
$vistas = dirname(__DIR__) . '/views/';
require $vistas . $ruta['vista'] . '.php';
