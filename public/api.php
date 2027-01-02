<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Caja\CajaService;
use App\Catalogo\CatalogoRepository;
use App\Support\Auth;
use App\Support\Database;
use App\Ventas\CarritoService;
use App\Ventas\CuentasService;
use App\Ventas\FacturacionService;

header('Content-Type: application/json; charset=utf-8');
Auth::iniciar();

function responder(array $data, int $codigo = 200): never
{
    http_response_code($codigo);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$usuario = Auth::refrescar() ?? responder(['error' => 'Sesión expirada.'], 401);
$tiendaId = Auth::tiendaId();
$db = Database::pdo();
$catalogo = new CatalogoRepository($db);
$carrito = new CarritoService($catalogo);
$cuentas = new CuentasService($db, $carrito);
$entrada = json_decode(file_get_contents('php://input') ?: '[]', true) ?: [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::verificarCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
}

try {
    switch ($_GET['a'] ?? '') {
        case 'catalogo':
            responder([
                'productos' => $catalogo->productos($tiendaId),
                'combos' => $catalogo->combos(),
                'descuentos_legales' => $catalogo->descuentosLegales(),
                'promociones' => array_map(
                    fn ($p) => ['id' => $p['id'], 'nombre' => $p['nombre']],
                    $catalogo->promocionesVigentes($tiendaId, new DateTimeImmutable())
                ),
            ]);

        case 'cotizar':
            $legalId = !empty($entrada['descuento_legal_id']) ? (int) $entrada['descuento_legal_id'] : null;
            $guardadas = !empty($entrada['cuenta_id']) && $cuentas->obtener((int) $entrada['cuenta_id'], $tiendaId)
                ? $cuentas->lineas((int) $entrada['cuenta_id']) : [];
            responder($carrito->cotizar($tiendaId, $entrada['items'] ?? [], $legalId, null, $guardadas));

        // ---------- Mesas y cuentas en espera ----------
        case 'cuenta_guardar':
            $id = $cuentas->guardar($tiendaId, $usuario['id'], $entrada);
            $_SESSION['flash'] = $cuentas->obtener($id, $tiendaId)['titulo'] . ': pedido guardado en espera.';
            responder(['cuenta_id' => $id]);

        case 'cuenta_retirar':
            $id = (int) ($entrada['cuenta_id'] ?? 0);
            $cuentas->retirar($id, $tiendaId, (int) ($entrada['linea_id'] ?? 0), (int) ($entrada['cantidad'] ?? 0), (string) ($entrada['motivo'] ?? ''), $usuario['id'], !empty($entrada['preparado']));
            responder(['abierta' => $cuentas->obtener($id, $tiendaId)['estado'] === 'ABIERTA']);

        case 'cuenta_cancelar':
            $cuentas->cancelar((int) ($entrada['cuenta_id'] ?? 0), $tiendaId, (string) ($entrada['motivo'] ?? ''), $usuario['id'], !empty($entrada['preparado']));
            $_SESSION['flash'] = 'Cuenta cancelada. Quedó registrada con su motivo.' . (!empty($entrada['preparado']) ? ' El material salió como merma.' : '');
            responder(['ok' => true]);

        case 'cuenta_material': // qué se perdería si ya se preparó; el costo solo lo ven gerente y administrador
            $m = $cuentas->material((int) ($entrada['cuenta_id'] ?? 0), $tiendaId, !empty($entrada['linea_id']) ? (int) $entrada['linea_id'] : null, (int) ($entrada['cantidad'] ?? 1));
            responder(['baja' => $m['baja'], 'costo' => $usuario['rol'] === 'CAJERO' || $m['costo'] === null ? null : (int) round($m['costo'])]);

        case 'cuenta_pidio':
            $cuentas->pidioCuenta((int) ($entrada['cuenta_id'] ?? 0), $tiendaId, !empty($entrada['pidio']));
            responder(['ok' => true]);

        case 'cuenta_mover':
            $id = (int) ($entrada['cuenta_id'] ?? 0);
            $cuentas->mover($id, $tiendaId, !empty($entrada['mesa_id']) ? (int) $entrada['mesa_id'] : null, (string) ($entrada['nombre'] ?? ''));
            $_SESSION['flash'] = 'La cuenta ahora está en ' . $cuentas->obtener($id, $tiendaId)['titulo'] . '.';
            responder(['ok' => true]);

        case 'cuenta_dividir':
            $destino = $cuentas->dividir((int) ($entrada['cuenta_id'] ?? 0), $tiendaId, (array) ($entrada['cantidades'] ?? []),
                !empty($entrada['destino_id']) ? (int) $entrada['destino_id'] : null, (string) ($entrada['nombre'] ?? ''), $usuario['id']);
            $_SESSION['flash'] = 'Artículos pasados a la cuenta ' . $cuentas->obtener($destino, $tiendaId)['titulo'] . '.';
            responder(['destino_id' => $destino, 'abierta' => $cuentas->obtener((int) $entrada['cuenta_id'], $tiendaId)['estado'] === 'ABIERTA']);

        case 'facturar':
            $turno = (new CajaService($db))->turnoAbierto($usuario['id']);
            if (!$turno) {
                throw new DomainException('Abra su turno de caja antes de facturar.');
            }
            responder((new FacturacionService($db, $carrito))->emitir($tiendaId, $usuario['id'], (int) $turno['id'], $entrada));

        default:
            responder(['error' => 'Acción desconocida.'], 404);
    }
} catch (InvalidArgumentException | DomainException $e) {
    responder(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log((string) $e);
    responder(['error' => 'Error interno. Intente de nuevo.'], 500);
}
