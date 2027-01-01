<?php
declare(strict_types=1);

namespace App\Mesas;

use PDO;

/**
 * Avisos para el personal, en cualquier pantalla y en el teléfono con la pantalla apagada:
 * - Del menú QR: pedido por confirmar, la mesa llama al mesero, la mesa pide la cuenta.
 * - De cocina: lo de una mesa está listo para servir (al mesero de esa mesa).
 * - De cocina: el pedido de mostrador está listo (al cajero que lo vendió, para llamar al cliente).
 *
 * El mesero recibe lo de sus mesas y lo de las mesas libres (cualquiera puede tomarlas);
 * caja, gerencia y administración reciben todo lo del QR.
 */
final class AvisosService
{
    public function __construct(private PDO $db, private MenuQrService $menuQr)
    {
    }

    public function paraUsuario(int $tiendaId, array $usuario): array
    {
        $yo = (int) $usuario['id'];
        $esMesero = $usuario['rol'] === 'MESERO';
        $avisos = [];

        if (MenuQrService::nivel() >= 2) {
            foreach ($this->menuQr->pendientes($tiendaId) as $s) {
                if ($esMesero && $s['mesero_id'] !== null && $s['mesero_id'] !== $yo) {
                    continue;
                }
                $articulos = $s['pedido'] ? array_sum(array_column($s['pedido']['lineas'], 'cantidad')) : 0;
                $avisos[] = [
                    'clave' => 's' . $s['id'], 'id' => $s['id'], 'tipo' => $s['tipo'], 'mesa_id' => $s['mesa_id'],
                    'titulo' => 'Mesa ' . $s['mesa'] . ' · ' . match ($s['tipo']) {
                        'PEDIDO' => 'pedido por confirmar',
                        'MESERO' => 'llama al mesero',
                        default => 'pide la cuenta',
                    },
                    'texto' => match ($s['tipo']) {
                        'PEDIDO' => ($articulos === 1 ? '1 artículo' : "$articulos artículos") . ' desde el QR' . ($s['mesero'] ? '' : ' · mesa libre'),
                        'MESERO' => 'El cliente pidió que se acerque' . ($s['mesero'] ? '' : ' · mesa libre'),
                        default => 'Lleve la pre-cuenta a la mesa',
                    },
                    'url' => 'index.php?p=mesa&id=' . $s['mesa_id'], 'segundos' => $s['segundos'],
                ];
            }
        }

        // Listo para servir: comandas de mesa terminadas en cocina, al mesero de esa mesa
        $st = $this->db->prepare(
            "SELECT k.id, k.referencia, e.nombre AS estacion, c.mesa_id, TIMESTAMPDIFF(SECOND, k.lista_en, NOW()) AS segundos
             FROM comandas k JOIN cuentas c ON c.id = k.cuenta_id JOIN estaciones e ON e.id = k.estacion_id
             WHERE k.tienda_id = ? AND k.tipo = 'PEDIDO' AND k.estado = 'LISTA' AND k.lista_en >= NOW() - INTERVAL 6 HOUR
               AND c.estado IN ('ABIERTA', 'POR_COBRAR') AND c.mesero_id = ?
             ORDER BY k.lista_en"
        );
        $st->execute([$tiendaId, $yo]);
        foreach ($st->fetchAll() as $k) {
            $avisos[] = [
                'clave' => 'l' . $k['id'], 'id' => (int) $k['id'], 'tipo' => 'LISTO', 'mesa_id' => (int) $k['mesa_id'],
                'titulo' => $k['referencia'] . ' · listo para servir', 'texto' => 'Listo en ' . $k['estacion'],
                'url' => 'index.php?p=mesa&id=' . $k['mesa_id'], 'segundos' => (int) $k['segundos'],
            ];
        }

        // Pedido de mostrador listo: al cajero que lo vendió
        $st = $this->db->prepare(
            "SELECT k.id, k.referencia, e.nombre AS estacion, TIMESTAMPDIFF(SECOND, k.lista_en, NOW()) AS segundos
             FROM comandas k JOIN estaciones e ON e.id = k.estacion_id
             WHERE k.tienda_id = ? AND k.venta_id IS NOT NULL AND k.tipo = 'PEDIDO' AND k.estado = 'LISTA'
               AND k.lista_en >= NOW() - INTERVAL 30 MINUTE AND k.enviada_por = ?
             ORDER BY k.lista_en"
        );
        $st->execute([$tiendaId, $yo]);
        foreach ($st->fetchAll() as $k) {
            $avisos[] = [
                'clave' => 'm' . $k['id'], 'id' => (int) $k['id'], 'tipo' => 'MOSTRADOR', 'mesa_id' => null,
                'titulo' => $k['referencia'] . ' · listo', 'texto' => 'Listo en ' . $k['estacion'] . ': llame al cliente',
                'url' => null, 'segundos' => (int) $k['segundos'],
            ];
        }
        return $avisos;
    }

    /**
     * A quién avisar en su teléfono cuando una mesa pide algo desde el QR:
     * a su mesero; si la mesa está libre, a los meseros de la tienda; si no hay meseros, a caja.
     * @return int[] ids de usuario
     */
    public function destinatariosMesa(int $tiendaId, int $mesaId): array
    {
        $st = $this->db->prepare("SELECT mesero_id FROM cuentas WHERE mesa_activa = ? AND tienda_id = ?");
        $st->execute([$mesaId, $tiendaId]);
        if ($mesero = $st->fetchColumn()) {
            return [(int) $mesero];
        }
        foreach (['MESERO', 'CAJERO'] as $rol) {
            $st = $this->db->prepare('SELECT id FROM usuarios WHERE activo = 1 AND rol = ? AND tienda_id = ?');
            $st->execute([$rol, $tiendaId]);
            if ($ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))) {
                return $ids;
            }
        }
        return [];
    }

    /** A quién avisar cuando una comanda queda lista: al mesero de la mesa o al cajero del mostrador. */
    public function destinatariosComanda(int $comandaId): array
    {
        $st = $this->db->prepare(
            "SELECT k.estado, k.tipo, c.mesero_id, IF(k.venta_id IS NOT NULL, k.enviada_por, NULL) AS cajero
             FROM comandas k LEFT JOIN cuentas c ON c.id = k.cuenta_id WHERE k.id = ?"
        );
        $st->execute([$comandaId]);
        $k = $st->fetch();
        if (!$k || $k['estado'] !== 'LISTA' || $k['tipo'] !== 'PEDIDO') {
            return [];
        }
        return array_values(array_filter([(int) ($k['mesero_id'] ?? 0), (int) ($k['cajero'] ?? 0)]));
    }
}
