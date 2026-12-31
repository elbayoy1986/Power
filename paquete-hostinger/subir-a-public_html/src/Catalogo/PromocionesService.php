<?php
declare(strict_types=1);

namespace App\Catalogo;

use App\Support\Money;
use DomainException;
use PDO;
use Throwable;

/**
 * Alta y edición de promociones con sus artículos participantes.
 *
 * Los artículos se eligen por familia (categoría): la familia completa ("K:id", incluye lo que se
 * agregue después) o artículos sueltos de ella, productos ("P:id") o combos ("C:id"). Así una
 * promoción puede ser solo para la Cerveza Nacional aunque en la familia haya importadas.
 */
final class PromocionesService
{
    public const TIPOS = [
        'MIX_PRECIO' => 'Mix & match: N artículos por precio fijo',
        'NXM' => 'Lleva N paga M (2x1, 3x2…)',
        'PORCENTAJE' => 'Porcentaje de descuento',
        'X_LLEVA_Y' => 'Compra X y lleva Y con % (100 = gratis)',
    ];

    public function __construct(private PDO $db)
    {
    }

    /** Familias con sus productos y combos activos, para el selector de artículos. */
    public function familias(): array
    {
        $familias = [];
        foreach ($this->db->query('SELECT id, nombre FROM categorias ORDER BY orden, nombre') as $c) {
            $familias[(int) $c['id']] = ['id' => (int) $c['id'], 'nombre' => $c['nombre'], 'articulos' => []];
        }
        $articulos = $this->db->query(
            "SELECT CONCAT('C:', id) AS ref, categoria_id, nombre, precio_centavos AS precio, 'combo' AS clase FROM combos WHERE activo = 1
             UNION ALL
             SELECT CONCAT('P:', id), categoria_id, nombre, precio_centavos, IF(vendible_solo, 'producto', 'componente') FROM productos WHERE activo = 1
             ORDER BY nombre"
        );
        foreach ($articulos as $a) {
            $familias[(int) $a['categoria_id']]['articulos'][] = ['ref' => $a['ref'], 'nombre' => $a['nombre'], 'precio' => (int) $a['precio'], 'clase' => $a['clase']];
        }
        return array_values(array_filter($familias, fn ($f) => $f['articulos']));
    }

    public function obtener(int $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM promociones WHERE id = ?');
        $st->execute([$id]);
        $p = $st->fetch();
        if (!$p) {
            return null;
        }
        $p['items_a'] = $p['items_b'] = [];
        $st = $this->db->prepare('SELECT * FROM promocion_items WHERE promocion_id = ?');
        $st->execute([$id]);
        foreach ($st->fetchAll() as $i) {
            $p['items_' . strtolower($i['grupo'])][] = $i['producto_id'] ? 'P:' . $i['producto_id'] : ($i['combo_id'] ? 'C:' . $i['combo_id'] : 'K:' . $i['categoria_id']);
        }
        $st = $this->db->prepare('SELECT tienda_id FROM promocion_tiendas WHERE promocion_id = ?');
        $st->execute([$id]);
        $p['tiendas'] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        return $p;
    }

    /** Crea o actualiza (si trae id). Devuelve el id. */
    public function guardar(array $d): int
    {
        $id = (int) ($d['id'] ?? 0);
        if ($id && !$this->obtener($id)) {
            throw new DomainException('Promoción no encontrada.');
        }
        $nombre = trim((string) ($d['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            throw new DomainException('Escriba el nombre de la promoción (máximo 120 letras).');
        }
        $tipo = (string) ($d['tipo'] ?? '');
        if (!isset(self::TIPOS[$tipo])) {
            throw new DomainException('Elija el tipo de promoción.');
        }
        $n = ($d['cantidad_n'] ?? '') !== '' ? (int) $d['cantidad_n'] : null;
        $m = ($d['cantidad_m'] ?? '') !== '' ? (int) $d['cantidad_m'] : null;
        $precio = ($d['precio'] ?? '') !== '' ? Money::aCentavos($d['precio']) : null;
        $porcentaje = ($d['porcentaje'] ?? '') !== '' ? (float) str_replace(',', '.', (string) $d['porcentaje']) : null;
        $error = match ($tipo) {
            'MIX_PRECIO' => $n >= 2 && $precio > 0 ? null : 'Mix & match: indique cuántos artículos lleva (2 o más) y el precio del grupo.',
            'NXM' => $n >= 2 && $m !== null && $m >= 0 && $m < $n ? null : 'Lleva N paga M: N debe ser 2 o más y M menor que N (2x1 = lleva 2 paga 1).',
            default => $porcentaje > 0 && $porcentaje <= 100 ? null : 'El porcentaje debe ser mayor que 0 y hasta 100 (100 = gratis).',
        };
        if ($error) {
            throw new DomainException($error);
        }
        // Solo se guardan los campos que usa el tipo elegido
        $precio = $tipo === 'MIX_PRECIO' ? $precio : null;
        $m = $tipo === 'NXM' ? $m : null;
        $n = in_array($tipo, ['MIX_PRECIO', 'NXM'], true) ? $n : null;
        $porcentaje = $n === null ? $porcentaje : null;

        $itemsA = $this->validarArticulos((array) ($d['items_a'] ?? []));
        $itemsB = $tipo === 'X_LLEVA_Y' ? $this->validarArticulos((array) ($d['items_b'] ?? [])) : [];
        if (!$itemsA) {
            throw new DomainException($tipo === 'X_LLEVA_Y' ? 'Elija los artículos que disparan la promoción (X).' : 'Elija los artículos que participan.');
        }
        if ($tipo === 'X_LLEVA_Y' && !$itemsB) {
            throw new DomainException('Elija los artículos premio (Y).');
        }

        $desde = (string) ($d['fecha_inicio'] ?? '');
        $hasta = (string) ($d['fecha_fin'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hasta) || $hasta < $desde) {
            throw new DomainException('Revise las fechas: "Hasta" no puede ser antes de "Desde".');
        }
        $horaIni = substr((string) ($d['hora_inicio'] ?? '') ?: '00:00', 0, 5);
        $horaFin = substr((string) ($d['hora_fin'] ?? '') ?: '23:59', 0, 5);
        if (!preg_match('/^\d{2}:\d{2}$/', $horaIni) || !preg_match('/^\d{2}:\d{2}$/', $horaFin) || $horaFin <= $horaIni) {
            throw new DomainException('Revise el horario: la hora de fin debe ser después de la de inicio (en el mismo día).');
        }
        $dias = implode('', array_intersect(['1', '2', '3', '4', '5', '6', '7'], array_map('strval', (array) ($d['dias'] ?? []))));
        if ($dias === '') {
            throw new DomainException('Marque al menos un día de la semana.');
        }
        $tiendasValidas = array_map('intval', $this->db->query('SELECT id FROM tiendas')->fetchAll(PDO::FETCH_COLUMN));
        $tiendas = array_values(array_intersect($tiendasValidas, array_map('intval', (array) ($d['tiendas'] ?? []))));

        $valores = [$nombre, $tipo, $n, $m, $precio, $porcentaje, (int) ($d['prioridad'] ?? 100), $desde, $hasta, $dias, "$horaIni:00", "$horaFin:59"];
        $this->db->beginTransaction();
        try {
            if ($id) {
                $this->db->prepare(
                    'UPDATE promociones SET nombre = ?, tipo = ?, cantidad_n = ?, cantidad_m = ?, precio_centavos = ?, porcentaje = ?, prioridad = ?,
                            fecha_inicio = ?, fecha_fin = ?, dias_semana = ?, hora_inicio = ?, hora_fin = ? WHERE id = ?'
                )->execute([...$valores, $id]);
                $this->db->prepare('DELETE FROM promocion_items WHERE promocion_id = ?')->execute([$id]);
                $this->db->prepare('DELETE FROM promocion_tiendas WHERE promocion_id = ?')->execute([$id]);
            } else {
                $this->db->prepare(
                    'INSERT INTO promociones (nombre, tipo, cantidad_n, cantidad_m, precio_centavos, porcentaje, prioridad,
                                              fecha_inicio, fecha_fin, dias_semana, hora_inicio, hora_fin) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
                )->execute($valores);
                $id = (int) $this->db->lastInsertId();
            }
            $st = $this->db->prepare('INSERT INTO promocion_items (promocion_id, grupo, producto_id, combo_id, categoria_id) VALUES (?,?,?,?,?)');
            foreach (['A' => $itemsA, 'B' => $itemsB] as $grupo => $lista) {
                foreach ($lista as $ref) {
                    [$clase, $ref] = explode(':', $ref);
                    $st->execute([$id, $grupo, $clase === 'P' ? (int) $ref : null, $clase === 'C' ? (int) $ref : null, $clase === 'K' ? (int) $ref : null]);
                }
            }
            $st = $this->db->prepare('INSERT INTO promocion_tiendas (promocion_id, tienda_id) VALUES (?, ?)');
            foreach ($tiendas as $t) {
                $st->execute([$id, $t]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $id;
    }

    public function alternar(int $id): void
    {
        $this->db->prepare('UPDATE promociones SET activa = 1 - activa WHERE id = ?')->execute([$id]);
    }

    /**
     * Solo referencias que existen; si se eligió la familia completa, sobran sus artículos sueltos.
     * @return string[] "K:id", "P:id" o "C:id"
     */
    private function validarArticulos(array $refs): array
    {
        $existen = [];
        foreach ($this->db->query("SELECT CONCAT('K:', id) FROM categorias UNION ALL SELECT CONCAT('P:', id) FROM productos UNION ALL SELECT CONCAT('C:', id) FROM combos")
                 ->fetchAll(PDO::FETCH_COLUMN) as $r) {
            $existen[$r] = true;
        }
        $refs = array_values(array_unique(array_map('strval', $refs)));
        foreach ($refs as $r) {
            if (!isset($existen[$r])) {
                throw new DomainException('Uno de los artículos elegidos ya no existe. Recargue la página.');
            }
        }
        $familias = array_map(fn ($r) => (int) substr($r, 2), array_filter($refs, fn ($r) => $r[0] === 'K'));
        if (!$familias) {
            return $refs;
        }
        $en = implode(',', $familias);
        $cubiertos = array_flip($this->db->query(
            "SELECT CONCAT('P:', id) FROM productos WHERE categoria_id IN ($en) UNION ALL SELECT CONCAT('C:', id) FROM combos WHERE categoria_id IN ($en)"
        )->fetchAll(PDO::FETCH_COLUMN));
        return array_values(array_filter($refs, fn ($r) => $r[0] === 'K' || !isset($cubiertos[$r])));
    }
}
