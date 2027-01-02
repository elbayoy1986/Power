<?php
declare(strict_types=1);

namespace App\Catalogo;

use DateTimeImmutable;
use PDO;

final class CatalogoRepository
{
    /** @var array<int,array> promociones activas por tienda */
    private array $promos = [];

    public function __construct(private PDO $db)
    {
    }

    /** Productos vendibles con el precio de la tienda (si tiene) o el precio central. */
    public function productos(int $tiendaId, bool $soloVendibles = true): array
    {
        $st = $this->db->prepare(
            'SELECT p.id, p.categoria_id, c.nombre AS categoria, p.sku, p.nombre, p.tipo_impuesto,
                    COALESCE(pt.precio_centavos, p.precio_centavos) AS precio
             FROM productos p
             JOIN categorias c ON c.id = p.categoria_id
             LEFT JOIN precios_tienda pt ON pt.producto_id = p.id AND pt.tienda_id = ?
             WHERE p.activo = 1 AND p.tipo = \'VENTA\'' . ($soloVendibles ? ' AND p.vendible_solo = 1' : '') . '
             ORDER BY c.orden, p.nombre'
        );
        $st->execute([$tiendaId]);
        return array_map(fn ($r) => ['precio' => (int) $r['precio']] + $r, $st->fetchAll());
    }

    /**
     * Combos con sus grupos y opciones, listos para el armador de combos.
     * Con $soloActivos (la caja) se omiten las opciones cuyo producto está desactivado y los combos
     * a los que por eso ya no se les puede completar un grupo obligatorio.
     */
    public function combos(bool $soloActivos = true): array
    {
        $combos = $this->db->query(
            'SELECT id, categoria_id, nombre, descripcion, precio_centavos AS precio, tipo_impuesto, activo
             FROM combos' . ($soloActivos ? ' WHERE activo = 1' : '') . ' ORDER BY nombre'
        )->fetchAll(PDO::FETCH_UNIQUE);
        if (!$combos) {
            return [];
        }
        foreach ($combos as $id => &$c) {
            $c = ['id' => $id, 'precio' => (int) $c['precio'], 'grupos' => []] + $c;
        }
        unset($c);

        $grupos = $this->db->query('SELECT * FROM combo_grupos ORDER BY orden')->fetchAll();
        $opciones = $this->db->query(
            'SELECT o.*, p.nombre FROM combo_opciones o JOIN productos p ON p.id = o.producto_id'
            . ($soloActivos ? ' WHERE p.activo = 1' : '') . ' ORDER BY o.id'
        )->fetchAll();

        $porGrupo = [];
        foreach ($opciones as $o) {
            $porGrupo[$o['grupo_id']][] = [
                'producto_id' => (int) $o['producto_id'], 'nombre' => $o['nombre'],
                'recargo' => (int) $o['recargo_centavos'], 'por_defecto' => (bool) $o['por_defecto'],
            ];
        }
        foreach ($grupos as $g) {
            if (isset($combos[$g['combo_id']])) {
                $combos[$g['combo_id']]['grupos'][] = [
                    'id' => (int) $g['id'], 'nombre' => $g['nombre'],
                    'min' => (int) $g['min_sel'], 'max' => (int) $g['max_sel'],
                    'opciones' => $porGrupo[$g['id']] ?? [],
                ];
            }
        }
        if ($soloActivos) {
            $combos = array_filter($combos, fn ($c) => !array_filter($c['grupos'], fn ($g) => $g['min'] > 0 && !$g['opciones']));
        }
        return array_values($combos);
    }

    /** Promociones vigentes para la tienda en el momento dado, en formato del PricingEngine. */
    public function promocionesVigentes(int $tiendaId, DateTimeImmutable $ahora): array
    {
        $fecha = $ahora->format('Y-m-d');
        $hora = $ahora->format('H:i:s');
        return array_values(array_filter($this->promociones($tiendaId), function (array $p) use ($fecha, $hora, $ahora): bool {
            $enHorario = $p['hora_inicio'] <= $p['hora_fin']
                ? $hora >= $p['hora_inicio'] && $hora <= $p['hora_fin']
                : $hora >= $p['hora_inicio'] || $hora <= $p['hora_fin']; // 18:00 a 02:00 cruza la medianoche
            return $enHorario && $fecha >= $p['fecha_inicio'] && $fecha <= $p['fecha_fin'] && str_contains($p['dias_semana'], $ahora->format('N'));
        }));
    }

    /** Promociones activas de la tienda sin filtrar por fecha u hora (una consulta por instancia). */
    private function promociones(int $tiendaId): array
    {
        if (isset($this->promos[$tiendaId])) {
            return $this->promos[$tiendaId];
        }
        $st = $this->db->prepare(
            'SELECT p.* FROM promociones p
             WHERE p.activa = 1
               AND (NOT EXISTS (SELECT 1 FROM promocion_tiendas x WHERE x.promocion_id = p.id)
                    OR EXISTS (SELECT 1 FROM promocion_tiendas x WHERE x.promocion_id = p.id AND x.tienda_id = ?))'
        );
        $st->execute([$tiendaId]);
        $promos = $st->fetchAll();
        $items = [];
        if ($promos) {
            $ids = implode(',', array_map('intval', array_column($promos, 'id')));
            foreach ($this->db->query("SELECT * FROM promocion_items WHERE promocion_id IN ($ids)") as $it) {
                $items[$it['promocion_id']][$it['grupo']][] = [
                    'producto_id' => $it['producto_id'], 'combo_id' => $it['combo_id'], 'categoria_id' => $it['categoria_id'],
                ];
            }
        }
        return $this->promos[$tiendaId] = array_map(fn ($p) => [
            'id' => (int) $p['id'], 'nombre' => $p['nombre'], 'tipo' => $p['tipo'],
            'prioridad' => (int) $p['prioridad'],
            'cantidad_n' => (int) $p['cantidad_n'], 'cantidad_m' => (int) $p['cantidad_m'],
            'precio' => (int) $p['precio_centavos'], 'porcentaje' => (float) $p['porcentaje'],
            'items_a' => $items[$p['id']]['A'] ?? [], 'items_b' => $items[$p['id']]['B'] ?? [],
            'fecha_inicio' => $p['fecha_inicio'], 'fecha_fin' => $p['fecha_fin'], 'dias_semana' => $p['dias_semana'],
            'hora_inicio' => $p['hora_inicio'], 'hora_fin' => $p['hora_fin'],
        ], $promos);
    }

    public function descuentosLegales(): array
    {
        return $this->db->query('SELECT * FROM descuentos_legales WHERE activo = 1 ORDER BY id')->fetchAll();
    }

    /** Regla de ley en formato del PricingEngine, o null si no existe/inactiva. */
    public function reglaLegal(?int $id): ?array
    {
        if (!$id) {
            return null;
        }
        $st = $this->db->prepare('SELECT * FROM descuentos_legales WHERE id = ? AND activo = 1');
        $st->execute([$id]);
        $r = $st->fetch();
        return $r ? [
            'id' => (int) $r['id'], 'nombre' => $r['nombre'], 'porcentaje' => (float) $r['porcentaje'],
            'tope' => (int) $r['tope_centavos'], 'acumulable' => (bool) $r['acumulable_promos'],
            'exento_isv' => (bool) $r['exento_isv'], 'requiere_documento' => (bool) $r['requiere_documento'],
        ] : null;
    }
}
