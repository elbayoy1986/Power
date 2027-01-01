<?php
declare(strict_types=1);

namespace App\Mesas;

use App\Catalogo\CatalogoRepository;
use App\Pricing\PricingEngine;
use App\Support\Money;
use App\Ventas\CarritoService;
use DateTimeImmutable;
use DomainException;
use PDO;
use Throwable;

/**
 * Menú QR en la mesa (módulo adicional).
 *
 * Nivel 1: el cliente escanea el QR de su mesa y ve el menú con precios y promociones de hoy.
 * Nivel 2: además arma su pedido, llama al mesero o pide la cuenta. El pedido NO va directo a cocina:
 * queda como solicitud y el mesero lo confirma con un toque (así no entran pedidos de broma).
 *
 * El QR lleva un código secreto por mesa (no el número de mesa), que se puede regenerar.
 */
final class MenuQrService
{
    public const PEDIDOS_EN_ESPERA_MAX = 3;
    public const LINEAS_MAX = 30;
    public const CANTIDAD_MAX = 20;
    /** Una solicitud sigue viva si se hizo después del último cierre de cuenta de esa mesa y hace menos de 4 horas. */
    private const VIGENTE = "s.creada_en >= NOW() - INTERVAL 4 HOUR
        AND s.creada_en > COALESCE((SELECT MAX(cc.cerrada_en) FROM cuentas cc WHERE cc.mesa_id = s.mesa_id), '2000-01-01')";

    public function __construct(
        private PDO $db,
        private CatalogoRepository $catalogo,
        private CarritoService $carrito,
        private CuentasService $cuentas,
    ) {
    }

    /** 0 = apagado, 1 = solo menú, 2 = menú y pedidos (config.php → 'menu_qr'). */
    public static function nivel(): int
    {
        return max(0, min(2, (int) ($GLOBALS['config']['menu_qr'] ?? 0)));
    }

    // ---------- Códigos QR de las mesas ----------

    public function mesaPorToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
            return null;
        }
        $st = $this->db->prepare(
            'SELECT m.id, m.nombre, m.tienda_id, z.nombre AS zona, t.nombre AS tienda, t.telefono, t.qr_pedidos
             FROM mesas m JOIN zonas z ON z.id = m.zona_id JOIN tiendas t ON t.id = m.tienda_id
             WHERE m.qr_token = ? AND m.activa = 1 AND z.activa = 1 AND t.activa = 1'
        );
        $st->execute([$token]);
        $m = $st->fetch();
        return $m ? ['id' => (int) $m['id'], 'tienda_id' => (int) $m['tienda_id'], 'qr_pedidos' => (bool) $m['qr_pedidos']] + $m : null;
    }

    /** Mesas de la tienda con su código; las que no tienen, lo reciben aquí. */
    public function mesasConQr(int $tiendaId): array
    {
        $st = $this->db->prepare('SELECT id FROM mesas WHERE tienda_id = ? AND qr_token IS NULL');
        $st->execute([$tiendaId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->nuevoToken((int) $id);
        }
        $st = $this->db->prepare(
            'SELECT m.id, m.nombre, m.qr_token, m.activa, z.nombre AS zona FROM mesas m JOIN zonas z ON z.id = m.zona_id
             WHERE m.tienda_id = ? AND z.activa = 1 ORDER BY m.activa DESC, z.orden, z.id, m.orden, m.id'
        );
        $st->execute([$tiendaId]);
        return $st->fetchAll();
    }

    /** Cambia el código de una mesa: el QR impreso anterior deja de funcionar. */
    public function regenerarToken(int $tiendaId, int $mesaId): string
    {
        $st = $this->db->prepare('SELECT id FROM mesas WHERE id = ? AND tienda_id = ?');
        $st->execute([$mesaId, $tiendaId]);
        $st->fetchColumn() ?: throw new DomainException('Mesa no encontrada en esta tienda.');
        return $this->nuevoToken($mesaId);
    }

    public function pausarPedidos(int $tiendaId, bool $pausar): void
    {
        $this->db->prepare('UPDATE tiendas SET qr_pedidos = ? WHERE id = ?')->execute([$pausar ? 0 : 1, $tiendaId]);
    }

    private function nuevoToken(int $mesaId): string
    {
        $token = bin2hex(random_bytes(12));
        $this->db->prepare('UPDATE mesas SET qr_token = ? WHERE id = ?')->execute([$token, $mesaId]);
        return $token;
    }

    // ---------- Lo que ve el cliente ----------

    /** Familias con sus productos y combos (precio de la tienda, foto) y las promociones de hoy. */
    public function menu(int $tiendaId, ?DateTimeImmutable $ahora = null): array
    {
        $promos = $this->catalogo->promocionesVigentes($tiendaId, $ahora ?? new DateTimeImmutable());
        $promosDe = function (string $tipo, int $id, int $categoria) use ($promos): array {
            $linea = ['tipo' => $tipo, 'ref_id' => $id, 'categoria_id' => $categoria];
            return array_values(array_map(fn ($p) => $p['nombre'], array_filter(
                $promos,
                fn ($p) => PricingEngine::coincide($linea, $p['items_a']) || PricingEngine::coincide($linea, $p['items_b'])
            )));
        };

        $familias = [];
        foreach ($this->db->query('SELECT id, nombre FROM categorias ORDER BY orden, nombre') as $c) {
            $familias[(int) $c['id']] = ['id' => (int) $c['id'], 'nombre' => $c['nombre'], 'articulos' => []];
        }
        foreach ($this->catalogo->combos() as $c) {
            $familias[(int) $c['categoria_id']]['articulos'][] = [
                'tipo' => 'COMBO', 'id' => (int) $c['id'], 'nombre' => $c['nombre'], 'descripcion' => (string) $c['descripcion'],
                'precio' => (int) $c['precio'], 'foto' => self::foto($c['imagen'] ?? null),
                'promos' => $promosDe('COMBO', (int) $c['id'], (int) $c['categoria_id']),
                'grupos' => array_map(fn ($g) => [
                    'id' => $g['id'], 'nombre' => $g['nombre'], 'min' => $g['min'], 'max' => $g['max'],
                    'opciones' => array_map(fn ($o) => ['producto_id' => $o['producto_id'], 'nombre' => $o['nombre'],
                        'recargo' => $o['recargo'], 'por_defecto' => $o['por_defecto']], $g['opciones']),
                ], $c['grupos']),
            ];
        }
        foreach ($this->catalogo->productos($tiendaId) as $p) {
            $familias[(int) $p['categoria_id']]['articulos'][] = [
                'tipo' => 'PRODUCTO', 'id' => (int) $p['id'], 'nombre' => $p['nombre'], 'descripcion' => '',
                'precio' => (int) $p['precio'], 'foto' => self::foto($p['imagen'] ?? null),
                'promos' => $promosDe('PRODUCTO', (int) $p['id'], (int) $p['categoria_id']),
            ];
        }
        return [
            'familias' => array_values(array_filter($familias, fn ($f) => isset($f['nombre']) && $f['articulos'])),
            'promociones' => array_map(fn ($p) => ['nombre' => $p['nombre'], 'regla' => self::regla($p)], $promos),
        ];
    }

    /** Total real del carrito del cliente (con promociones e ISV), calculado por el mismo motor de la caja. */
    public function cotizar(int $tiendaId, array $items): array
    {
        $r = $this->carrito->cotizar($tiendaId, $this->limpiar($items), null);
        return [
            'lineas' => array_map(fn ($l) => [
                'descripcion' => $l['descripcion'], 'detalle' => implode(', ', array_column($l['opciones'], 'nombre')),
                'cantidad' => (int) $l['cantidad'], 'bruto' => (int) $l['bruto'], 'descuento' => (int) $l['descuento_promo'], 'neto' => (int) $l['neto'],
            ], $r['lineas']),
            'total' => (int) $r['resumen']['total'], 'descuento' => (int) $r['resumen']['descuento_promos'],
            'promociones' => array_values(array_unique(array_column($r['promociones_aplicadas'], 'nombre'))),
        ];
    }

    /** El cliente envía su pedido: queda esperando que el mesero lo confirme. */
    public function pedir(string $token, array $d): array
    {
        $mesa = $this->mesaValida($token);
        if (self::nivel() < 2 || !$mesa['qr_pedidos']) {
            throw new DomainException('En este momento los pedidos se toman con el mesero. Puede llamarlo o ver el menú.');
        }
        $items = $this->limpiar((array) ($d['items'] ?? []));
        $this->carrito->construirLineas($mesa['tienda_id'], $items); // valida productos, combos y opciones antes de guardar
        $personas = ($d['personas'] ?? '') === '' || $d['personas'] === null ? null : (int) $d['personas'];
        if ($personas !== null && ($personas < 1 || $personas > 99)) {
            throw new DomainException('Indique cuántas personas están en la mesa (1 a 99).');
        }
        $nombre = mb_substr(trim(strip_tags((string) ($d['nombre'] ?? ''))), 0, 40);

        $st = $this->db->prepare("SELECT COUNT(*) FROM solicitudes_mesa s WHERE s.mesa_id = ? AND s.tipo = 'PEDIDO' AND s.estado = 'PENDIENTE' AND " . self::VIGENTE);
        $st->execute([$mesa['id']]);
        if ((int) $st->fetchColumn() >= self::PEDIDOS_EN_ESPERA_MAX) {
            throw new DomainException('Ya hay pedidos de esta mesa esperando confirmación. El mesero viene en camino.');
        }
        $this->db->prepare('INSERT INTO solicitudes_mesa (tienda_id, mesa_id, tipo, items, personas, nombre) VALUES (?,?,?,?,?,?)')
            ->execute([$mesa['tienda_id'], $mesa['id'], 'PEDIDO', json_encode($items, JSON_UNESCAPED_UNICODE), $personas, $nombre !== '' ? $nombre : null]);
        return ['id' => (int) $this->db->lastInsertId(), 'tienda_id' => $mesa['tienda_id'], 'mesa_id' => $mesa['id']];
    }

    /** Llamar al mesero o pedir la cuenta. Si ya hay un aviso igual esperando, no se repite. */
    public function llamar(string $token, string $tipo): array
    {
        $mesa = $this->mesaValida($token);
        if (self::nivel() < 2) {
            throw new DomainException('Llame al mesero en persona, por favor.');
        }
        if (!in_array($tipo, ['MESERO', 'CUENTA'], true)) {
            throw new DomainException('Aviso no válido.');
        }
        if ($tipo === 'CUENTA' && !$this->cuentas->activaDeMesa($mesa['tienda_id'], $mesa['id'])) {
            throw new DomainException('Esta mesa todavía no tiene cuenta abierta.');
        }
        $st = $this->db->prepare("SELECT id FROM solicitudes_mesa s WHERE s.mesa_id = ? AND s.tipo = ? AND s.estado = 'PENDIENTE' AND " . self::VIGENTE);
        $st->execute([$mesa['id'], $tipo]);
        if ($id = $st->fetchColumn()) {
            return ['id' => (int) $id, 'tienda_id' => $mesa['tienda_id'], 'mesa_id' => $mesa['id'], 'repetido' => true];
        }
        $this->db->prepare('INSERT INTO solicitudes_mesa (tienda_id, mesa_id, tipo) VALUES (?,?,?)')->execute([$mesa['tienda_id'], $mesa['id'], $tipo]);
        return ['id' => (int) $this->db->lastInsertId(), 'tienda_id' => $mesa['tienda_id'], 'mesa_id' => $mesa['id'], 'repetido' => false];
    }

    /** Lo que el cliente ve en "Mi cuenta": lo pedido con su estado en cocina, el total y sus solicitudes. */
    public function estadoMesa(string $token, array $ids = []): array
    {
        $mesa = $this->mesaValida($token);
        $cuenta = null;
        if ($cuentaId = $this->cuentas->activaDeMesa($mesa['tienda_id'], $mesa['id'])) {
            $c = $this->cuentas->obtener($mesa['tienda_id'], $cuentaId);
            $pendiente = $this->cuentas->cotizar($mesa['tienda_id'], $cuentaId);
            $cuenta = [
                'estado' => $c['estado'], 'mesero' => $c['mesero'],
                'items' => array_values(array_map(fn ($i) => [
                    'descripcion' => $i['descripcion'], 'detalle' => $i['detalle'], 'cantidad' => $i['cantidad'], 'nota' => $i['nota'],
                    'cocina' => $i['cocina'], 'pagado' => $i['estado'] === 'COBRADO',
                ], array_filter($c['items'], fn ($i) => $i['estado'] !== 'ANULADO'))),
                'total' => (int) $pendiente['resumen']['total'],
            ];
        }
        $ids = array_slice(array_values(array_filter(array_map('intval', $ids))), 0, 20);
        $mias = [];
        if ($ids) {
            $st = $this->db->prepare('SELECT id, tipo, estado, motivo FROM solicitudes_mesa WHERE mesa_id = ? AND creada_en >= NOW() - INTERVAL 6 HOUR AND id IN (' . implode(',', $ids) . ')');
            $st->execute([$mesa['id']]);
            $mias = array_map(fn ($s) => ['id' => (int) $s['id'], 'tipo' => $s['tipo'], 'estado' => $s['estado'], 'motivo' => $s['motivo']], $st->fetchAll());
        }
        $st = $this->db->prepare("SELECT DISTINCT s.tipo FROM solicitudes_mesa s WHERE s.mesa_id = ? AND s.tipo <> 'PEDIDO' AND s.estado = 'PENDIENTE' AND " . self::VIGENTE);
        $st->execute([$mesa['id']]);
        return ['cuenta' => $cuenta, 'solicitudes' => $mias, 'llamadas' => $st->fetchAll(PDO::FETCH_COLUMN)];
    }

    // ---------- Lo que atiende el personal ----------

    /** Solicitudes vivas de la tienda (o de una mesa), con el pedido ya calculado para mostrarlo al mesero. */
    public function pendientes(int $tiendaId, ?int $mesaId = null): array
    {
        $st = $this->db->prepare(
            "SELECT s.*, m.nombre AS mesa, c.id AS cuenta_activa, c.mesero_id, u.nombre AS mesero,
                    TIMESTAMPDIFF(SECOND, s.creada_en, NOW()) AS segundos
             FROM solicitudes_mesa s JOIN mesas m ON m.id = s.mesa_id
             LEFT JOIN cuentas c ON c.mesa_activa = s.mesa_id LEFT JOIN usuarios u ON u.id = c.mesero_id
             WHERE s.tienda_id = ? AND s.estado = 'PENDIENTE' AND " . self::VIGENTE . ($mesaId ? ' AND s.mesa_id = ?' : '') . '
             ORDER BY s.id'
        );
        $st->execute($mesaId ? [$tiendaId, $mesaId] : [$tiendaId]);
        return array_map(function (array $s) use ($tiendaId): array {
            $pedido = null;
            if ($s['tipo'] === 'PEDIDO') {
                $items = json_decode((string) $s['items'], true) ?: [];
                try {
                    $pedido = $this->cotizar($tiendaId, $items) + ['notas' => array_values(array_filter(array_map(fn ($i) => $i['nota'] ?? '', $items)))];
                } catch (DomainException $e) {
                    $pedido = ['error' => $e->getMessage(), 'lineas' => [], 'total' => 0];
                }
            }
            return [
                'id' => (int) $s['id'], 'tipo' => $s['tipo'], 'mesa_id' => (int) $s['mesa_id'], 'mesa' => $s['mesa'],
                'personas' => $s['personas'] !== null ? (int) $s['personas'] : null, 'nombre' => $s['nombre'],
                'cuenta_id' => $s['cuenta_activa'] !== null ? (int) $s['cuenta_activa'] : null,
                'mesero_id' => $s['mesero_id'] !== null ? (int) $s['mesero_id'] : null, 'mesero' => $s['mesero'],
                'creada_en' => $s['creada_en'], 'segundos' => (int) $s['segundos'], 'pedido' => $pedido,
            ];
        }, $st->fetchAll());
    }

    /** Cuántos avisos del QR esperan en cada mesa: [mesa_id => ['PEDIDO' => 1, 'MESERO' => 1, ...]] */
    public function pendientesPorMesa(int $tiendaId): array
    {
        if (self::nivel() < 2) {
            return [];
        }
        try {
            $st = $this->db->prepare(
                "SELECT s.mesa_id, s.tipo, COUNT(*) AS n FROM solicitudes_mesa s
                 WHERE s.tienda_id = ? AND s.estado = 'PENDIENTE' AND " . self::VIGENTE . ' GROUP BY s.mesa_id, s.tipo'
            );
            $st->execute([$tiendaId]);
        } catch (\PDOException) {
            return []; // base sin actualizar todavía: el salón sigue funcionando
        }
        $r = [];
        foreach ($st->fetchAll() as $f) {
            $r[(int) $f['mesa_id']][$f['tipo']] = (int) $f['n'];
        }
        return $r;
    }

    /**
     * El mesero confirma el pedido: si la mesa está libre la abre a su nombre (o al mesero elegido por caja/gerencia)
     * y el pedido sale a cocina como una ronda más. Todo o nada.
     */
    public function confirmar(int $tiendaId, int $solicitudId, array $usuario, int $comensales = 0, ?int $meseroId = null): array
    {
        $this->db->beginTransaction();
        try {
            $s = $this->bloquear($tiendaId, $solicitudId);
            if ($s['tipo'] !== 'PEDIDO') {
                throw new DomainException('Ese aviso no es un pedido.');
            }
            $cuentaId = $this->cuentas->activaDeMesa($tiendaId, (int) $s['mesa_id']);
            if (!$cuentaId) {
                $mesero = $usuario['rol'] === 'MESERO' ? (int) $usuario['id'] : ($meseroId ?: (int) $usuario['id']);
                $cuentaId = $this->cuentas->abrir($tiendaId, (int) $s['mesa_id'], $mesero, $comensales ?: (int) ($s['personas'] ?: 1));
            }
            $r = $this->cuentas->enviar($tiendaId, $cuentaId, (int) $usuario['id'], json_decode((string) $s['items'], true) ?: []);
            $this->db->prepare("UPDATE solicitudes_mesa SET estado = 'ATENDIDA', atendida_por = ?, atendida_en = NOW(), cuenta_id = ?, ronda = ? WHERE id = ?")
                ->execute([$usuario['id'], $cuentaId, $r['ronda'], $solicitudId]);
            $this->db->commit();
            return ['cuenta_id' => $cuentaId, 'mesa_id' => (int) $s['mesa_id']] + $r;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function rechazar(int $tiendaId, int $solicitudId, int $usuarioId, string $motivo): void
    {
        $motivo = mb_substr(trim($motivo), 0, 150) ?: 'El mesero pasará a su mesa a tomar el pedido.';
        $this->cerrar($tiendaId, $solicitudId, $usuarioId, 'RECHAZADA', $motivo);
    }

    /** Llamada al mesero o cuenta pedida: ya se atendió. */
    public function atender(int $tiendaId, int $solicitudId, int $usuarioId): void
    {
        $this->cerrar($tiendaId, $solicitudId, $usuarioId, 'ATENDIDA', null);
    }

    // ---------- Apoyo ----------

    /** "2 por L 99", "Lleva 2 paga 1", "15% de descuento"… */
    public static function regla(array $p): string
    {
        return match ($p['tipo']) {
            'MIX_PRECIO' => $p['cantidad_n'] . ' por ' . Money::fmt((int) $p['precio']),
            'NXM' => $p['cantidad_n'] . 'x' . $p['cantidad_m'],
            'PORCENTAJE' => rtrim(rtrim(number_format((float) $p['porcentaje'], 2, '.', ''), '0'), '.') . '% de descuento',
            default => (float) $p['porcentaje'] >= 100 ? 'Regalo con su compra' : rtrim(rtrim(number_format((float) $p['porcentaje'], 2, '.', ''), '0'), '.') . '% en el segundo artículo',
        };
    }

    public static function foto(?string $archivo): ?string
    {
        return $archivo ? 'fotos/' . $archivo : null;
    }

    private function mesaValida(string $token): array
    {
        return $this->mesaPorToken($token) ?? throw new DomainException('Este código QR ya no es válido. Pida ayuda al mesero.');
    }

    /** Solo lo que el carrito entiende, con topes para que nadie mande pedidos gigantes. */
    private function limpiar(array $items): array
    {
        if (!$items) {
            throw new DomainException('Agregue al menos un artículo.');
        }
        if (count($items) > self::LINEAS_MAX) {
            throw new DomainException('El pedido es muy grande. Pida una parte y el resto con el mesero.');
        }
        return array_map(function ($it): array {
            $it = (array) $it;
            $tipo = ($it['tipo'] ?? '') === 'COMBO' ? 'COMBO' : 'PRODUCTO';
            $cantidad = (int) ($it['cantidad'] ?? 1);
            if ($cantidad < 1 || $cantidad > self::CANTIDAD_MAX) {
                throw new DomainException('La cantidad de cada artículo va de 1 a ' . self::CANTIDAD_MAX . '.');
            }
            $linea = ['tipo' => $tipo, 'cantidad' => $cantidad, 'nota' => mb_substr(trim(strip_tags((string) ($it['nota'] ?? ''))), 0, 150)];
            if ($tipo === 'COMBO') {
                $linea['combo_id'] = (int) ($it['combo_id'] ?? 0);
                $linea['opciones'] = array_values(array_map('intval', array_slice((array) ($it['opciones'] ?? []), 0, 20)));
            } else {
                $linea['producto_id'] = (int) ($it['producto_id'] ?? 0);
            }
            return $linea;
        }, array_values($items));
    }

    private function bloquear(int $tiendaId, int $solicitudId): array
    {
        $st = $this->db->prepare('SELECT * FROM solicitudes_mesa WHERE id = ? AND tienda_id = ? FOR UPDATE');
        $st->execute([$solicitudId, $tiendaId]);
        $s = $st->fetch() ?: throw new DomainException('Aviso no encontrado en esta tienda.');
        if ($s['estado'] !== 'PENDIENTE') {
            throw new DomainException('Otro compañero ya atendió este aviso.');
        }
        return $s;
    }

    private function cerrar(int $tiendaId, int $solicitudId, int $usuarioId, string $estado, ?string $motivo): void
    {
        $st = $this->db->prepare("UPDATE solicitudes_mesa SET estado = ?, atendida_por = ?, atendida_en = NOW(), motivo = ? WHERE id = ? AND tienda_id = ? AND estado = 'PENDIENTE'");
        $st->execute([$estado, $usuarioId, $motivo, $solicitudId, $tiendaId]);
        if ($st->rowCount() !== 1) {
            throw new DomainException('Otro compañero ya atendió este aviso.');
        }
    }
}
