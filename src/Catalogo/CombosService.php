<?php
declare(strict_types=1);

namespace App\Catalogo;

use App\Inventario\RecetasService;
use App\Support\Database;
use App\Support\Money;
use DomainException;
use PDO;

/** Alta y edición de combos. El combo no lleva receta: su costo es el de las partes que el cliente elige. */
final class CombosService
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Crea el combo, o lo actualiza si trae id. Los grupos que siguen conservan su id, así una caja que
     * tiene el combo abierto no pierde lo elegido.
     * $d: id?, nombre, descripcion, precio (L), tipo_impuesto, categoria_id,
     *     grupos = [{id?, nombre, min, max, defecto?, opciones: {producto_id: {on, recargo}}}]
     */
    public function guardar(array $d): int
    {
        $id = (int) ($d['id'] ?? 0);
        $nombre = trim((string) ($d['nombre'] ?? ''));
        $precio = Money::aCentavos(($d['precio'] ?? '') ?: 0);
        $imp = in_array($d['tipo_impuesto'] ?? '', ['G15', 'G18', 'EXE'], true) ? $d['tipo_impuesto'] : 'G15';
        $grupos = [];
        foreach ($d['grupos'] ?? [] as $g) {
            $opciones = array_filter((array) ($g['opciones'] ?? []), fn ($o) => !empty($o['on']));
            $nombreGrupo = trim((string) ($g['nombre'] ?? ''));
            if ($nombreGrupo === '' && !$opciones) {
                continue;
            }
            if ($nombreGrupo === '' || !$opciones) {
                throw new DomainException($nombreGrupo === '' ? 'Escriba el nombre de cada grupo (por ejemplo: Elige tu bebida).' : "Marque al menos un producto en el grupo \"$nombreGrupo\".");
            }
            $min = max(0, min(20, (int) ($g['min'] ?? 1)));
            $grupos[] = ['id' => (int) ($g['id'] ?? 0), 'nombre' => mb_substr($nombreGrupo, 0, 80), 'min' => $min, 'max' => max($min, 1, min(20, (int) ($g['max'] ?? 1))),
                'opciones' => $opciones, 'defecto' => (string) ($g['defecto'] ?? '')];
        }
        if ($nombre === '' || mb_strlen($nombre) > 120 || $precio <= 0 || !$grupos) {
            throw new DomainException('Complete nombre, precio y al menos un grupo con opciones.');
        }
        $vendibles = $this->db->query("SELECT id FROM productos WHERE tipo = 'VENTA'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($grupos as $g) {
            if (array_diff(array_keys($g['opciones']), $vendibles)) {
                throw new DomainException("El grupo \"{$g['nombre']}\" tiene un producto que no se vende.");
            }
        }

        return Database::transaccion($this->db, function () use ($id, $d, $nombre, $precio, $imp, $grupos): int {
            $valores = [(int) ($d['categoria_id'] ?? 0), $nombre, mb_substr(trim((string) ($d['descripcion'] ?? '')), 0, 255), $precio, $imp];
            $previos = [];
            if ($id) {
                $st = $this->db->prepare('SELECT id FROM combos WHERE id = ? FOR UPDATE');
                $st->execute([$id]);
                if (!$st->fetchColumn()) {
                    throw new DomainException('Combo no encontrado.');
                }
                $this->db->prepare('UPDATE combos SET categoria_id = ?, nombre = ?, descripcion = ?, precio_centavos = ?, tipo_impuesto = ? WHERE id = ?')->execute([...$valores, $id]);
                $st = $this->db->prepare('SELECT id FROM combo_grupos WHERE combo_id = ?');
                $st->execute([$id]);
                $previos = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            } else {
                $this->db->prepare('INSERT INTO combos (categoria_id, nombre, descripcion, precio_centavos, tipo_impuesto) VALUES (?,?,?,?,?)')->execute($valores);
                $id = (int) $this->db->lastInsertId();
            }
            foreach (array_diff($previos, array_column($grupos, 'id')) as $sobra) {
                $this->db->prepare('DELETE FROM combo_grupos WHERE id = ?')->execute([$sobra]); // sus opciones se van con él
            }
            $stO = $this->db->prepare('INSERT INTO combo_opciones (grupo_id, producto_id, recargo_centavos, por_defecto) VALUES (?,?,?,?)');
            foreach ($grupos as $orden => $g) {
                if (in_array($g['id'], $previos, true)) {
                    $grupoId = $g['id'];
                    $this->db->prepare('UPDATE combo_grupos SET nombre = ?, min_sel = ?, max_sel = ?, orden = ? WHERE id = ?')->execute([$g['nombre'], $g['min'], $g['max'], $orden + 1, $grupoId]);
                    $this->db->prepare('DELETE FROM combo_opciones WHERE grupo_id = ?')->execute([$grupoId]);
                } else {
                    $this->db->prepare('INSERT INTO combo_grupos (combo_id, nombre, min_sel, max_sel, orden) VALUES (?,?,?,?,?)')->execute([$id, $g['nombre'], $g['min'], $g['max'], $orden + 1]);
                    $grupoId = (int) $this->db->lastInsertId();
                }
                foreach ($g['opciones'] as $pid => $o) {
                    $stO->execute([$grupoId, (int) $pid, max(0, Money::aCentavos(($o['recargo'] ?? '') ?: 0)), (int) ($g['defecto'] === (string) $pid)]);
                }
            }
            return $id;
        });
    }

    /** Productos que trae el combo si el cliente no cambia nada: la opción por defecto (o la primera) de cada grupo obligatorio. */
    public static function porDefecto(array $combo): array
    {
        $partes = [];
        $recargo = 0;
        foreach ($combo['grupos'] as $g) {
            $o = array_values(array_filter($g['opciones'], fn ($o) => $o['por_defecto']))[0] ?? $g['opciones'][0] ?? null;
            for ($i = 0; $o && $i < $g['min']; $i++) {
                $partes[] = $o['producto_id'];
                $recargo += $o['recargo'];
            }
        }
        return [$partes, $recargo];
    }

    /** Costo, precio sin ISV y material del combo con sus opciones por defecto. */
    public static function costo(array $combo, int $tiendaId, RecetasService $recetas): array
    {
        [$partes, $recargo] = self::porDefecto($combo);
        return $recetas->describir($tiendaId, $partes) + ['precio_sin_isv' => RecetasService::sinIsv($combo['precio'] + $recargo, $combo['tipo_impuesto'])];
    }
}
