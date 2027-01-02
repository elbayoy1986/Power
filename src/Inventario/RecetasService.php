<?php
declare(strict_types=1);

namespace App\Inventario;

use App\Support\Csv;
use App\Support\Database;
use DomainException;
use PDO;

/**
 * Recetas: qué material baja al vender un plato, cuánto cuesta y las tandas de preparaciones.
 *
 * Regla única al vender un producto:
 *   1. si lleva existencia (controla_stock = 1) baja él mismo: cerveza, agua;
 *   2. si no, y tiene receta, bajan sus ingredientes: hamburguesa, alitas;
 *   3. si no tiene receta, no baja nada.
 * Solo lo que lleva existencia puede ser ingrediente, así que al vender nunca se recorren recetas
 * dentro de recetas: una salsa de la casa baja como salsa, porque su tanda ya gastó lo suyo.
 */
final class RecetasService
{
    public const COLUMNAS_CSV = ['plato', 'ingrediente', 'cantidad', 'unidad', 'se_pierde', 'rinde', 'rinde_unidad'];

    private InventarioService $inventario;

    public function __construct(private PDO $db, ?InventarioService $inventario = null)
    {
        $this->inventario = $inventario ?? new InventarioService($db);
    }

    // ---------- Qué baja y cuánto cuesta ----------

    /**
     * Lo que baja al vender UNA unidad de cada producto.
     * @return array<int,?array<int,float>> producto_id => [ingrediente_id => unidades base];
     *         [] = no baja nada a propósito; null = le falta la receta
     */
    public function porUnidad(array $productoIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productoIds)));
        if (!$ids) {
            return [];
        }
        $st = $this->db->prepare('SELECT id, controla_stock, sin_material FROM productos WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $r = $conReceta = [];
        foreach ($st->fetchAll() as $p) {
            $id = (int) $p['id'];
            $r[$id] = $p['controla_stock'] ? [$id => 1.0] : ($p['sin_material'] ? [] : null);
            if ($r[$id] === null) {
                $conReceta[] = $id;
            }
        }
        foreach ($this->recetas($conReceta) as $id => $ingredientes) {
            $r[$id] = $ingredientes;
        }
        return $r;
    }

    /**
     * Recetas ya convertidas: lo que sale del inventario por plato (o por unidad base de la preparación),
     * contando lo que se pierde al limpiar. @return array<int,array<int,float>>
     */
    private function recetas(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $st = $this->db->prepare(
            'SELECT r.producto_id, i.ingrediente_id, i.cantidad / (1 - i.merma_pct / 100) / r.rendimiento AS sale
             FROM recetas r JOIN receta_ingredientes i ON i.receta_id = r.producto_id
             WHERE r.producto_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY i.id'
        );
        $st->execute(array_values($ids));
        $r = [];
        foreach ($st->fetchAll() as $f) {
            $r[(int) $f['producto_id']][(int) $f['ingrediente_id']] = (float) $f['sale'];
        }
        return $r;
    }

    /**
     * Material de una línea vendida (un producto, o las partes de un combo con sus repetidos).
     * @return array{0:array<int,float>,1:?float} [lo que baja, costo en centavos o null si falta una receta o un costo]
     */
    public static function material(array $productoIds, array $porUnidad, array $costos): array
    {
        $baja = [];
        $completo = true;
        foreach ($productoIds as $id) {
            $completo = $completo && isset($porUnidad[(int) $id]);
            foreach ($porUnidad[(int) $id] ?? [] as $ing => $n) {
                $baja[$ing] = ($baja[$ing] ?? 0) + $n;
            }
        }
        return [$baja, $completo ? self::costo($baja, $costos) : null];
    }

    /** Costo en centavos de un material; null si algún ingrediente todavía no tiene costo. */
    public static function costo(array $baja, array $costos): ?float
    {
        $t = 0.0;
        foreach ($baja as $ing => $n) {
            if (!isset($costos[$ing])) {
                return null;
            }
            $t += $n * $costos[$ing];
        }
        return $t;
    }

    /**
     * Costo de cada artículo en la tienda, en centavos por unidad base. Solo vienen los que se conocen.
     * Una preparación que aún no se ha hecho toma el costo de su receta.
     * @return array<int,float>
     */
    public function costos(int $tiendaId): array
    {
        $st = $this->db->prepare('SELECT producto_id, costo_promedio FROM inventario WHERE tienda_id = ? AND costo_promedio > 0');
        $st->execute([$tiendaId]);
        $costos = array_map('floatval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
        $preparaciones = array_map('intval', $this->db->query("SELECT id FROM productos WHERE tipo = 'PREPARACION'")->fetchAll(PDO::FETCH_COLUMN));
        $faltan = $this->recetas(array_values(array_diff($preparaciones, array_keys($costos))));
        // Una preparación puede llevar otra: se resuelven por vueltas hasta que ninguna avance
        do {
            $avanzo = false;
            foreach ($faltan as $id => $ingredientes) {
                $c = self::costo($ingredientes, $costos);
                if ($c !== null) {
                    $costos[$id] = $c;
                    unset($faltan[$id]);
                    $avanzo = true;
                }
            }
        } while ($avanzo && $faltan);
        return $costos;
    }

    // ---------- Consulta ----------

    /**
     * Platos y preparaciones con su costo, lo que dejan y para cuántos alcanza lo que hay hoy.
     * @return list<array> costo y queda en centavos; costo null = sin receta o con ingredientes sin costo
     */
    public function lista(int $tiendaId): array
    {
        $st = $this->db->prepare(
            "SELECT p.id, p.sku, p.nombre, p.tipo, p.unidad_base, p.unidad_ver, p.tipo_impuesto, c.nombre AS categoria,
                    COALESCE(pt.precio_centavos, p.precio_centavos) AS precio, r.rendimiento, COALESCE(i.existencia, 0) AS existencia
             FROM productos p LEFT JOIN categorias c ON c.id = p.categoria_id LEFT JOIN recetas r ON r.producto_id = p.id
             LEFT JOIN inventario i ON i.producto_id = p.id AND i.tienda_id = ? LEFT JOIN precios_tienda pt ON pt.producto_id = p.id AND pt.tienda_id = ?
             WHERE p.activo = 1 AND (p.tipo = 'PREPARACION' OR (p.tipo = 'VENTA' AND p.controla_stock = 0 AND p.sin_material = 0))
             ORDER BY c.orden, p.nombre"
        );
        $st->execute([$tiendaId, $tiendaId]);
        $filas = $st->fetchAll();
        $recetas = $this->recetas(array_column($filas, 'id'));
        $costos = $this->costos($tiendaId);
        $st = $this->db->prepare('SELECT p.id, p.nombre, COALESCE(i.existencia, 0) AS existencia FROM productos p LEFT JOIN inventario i ON i.producto_id = p.id AND i.tienda_id = ? WHERE p.controla_stock = 1');
        $st->execute([$tiendaId]);
        $articulos = array_column($st->fetchAll(), null, 'id');

        foreach ($filas as &$f) {
            $receta = $recetas[(int) $f['id']] ?? null;
            $f['con_receta'] = $receta !== null;
            $f['costo'] = $receta !== null ? self::costo($receta, $costos) : null;   // por plato o por unidad base
            $f['precio_sin_isv'] = self::sinIsv((int) $f['precio'], $f['tipo_impuesto']);
            [$f['alcanza'], $f['por']] = $receta ? self::alcanza($receta, $articulos) : [null, null];
        }
        unset($f);
        return $filas;
    }

    /** @return array{0:int,1:string} cuántos se pueden hacer y qué ingrediente se acaba primero */
    private static function alcanza(array $receta, array $articulos): array
    {
        $r = [PHP_INT_MAX, ''];
        foreach ($receta as $id => $n) {
            $hay = (int) floor(max(0.0, (float) ($articulos[$id]['existencia'] ?? 0)) / $n + 1e-6);
            if ($hay < $r[0]) {
                $r = [$hay, $articulos[$id]['nombre'] ?? ''];
            }
        }
        return $r;
    }

    public static function sinIsv(int $precio, string $impuesto): float
    {
        return $precio / (1 + \App\Pricing\PricingEngine::TASAS[$impuesto]);
    }

    /** Producto con su receta tal como se escribió, para el editor. */
    public function obtener(int $productoId): ?array
    {
        $st = $this->db->prepare(
            "SELECT p.*, r.rendimiento, r.notas, r.actualizada_en, u.nombre AS actualizada_por FROM productos p
             LEFT JOIN recetas r ON r.producto_id = p.id LEFT JOIN usuarios u ON u.id = r.actualizada_por
             WHERE p.id = ? AND p.tipo IN ('VENTA','PREPARACION')"
        );
        $st->execute([$productoId]);
        if (!$p = $st->fetch()) {
            return null;
        }
        $st = $this->db->prepare('SELECT ingrediente_id, cantidad, unidad, merma_pct FROM receta_ingredientes WHERE receta_id = ? ORDER BY id');
        $st->execute([$productoId]);
        $p['ingredientes'] = array_map(fn ($i) => [
            'ingrediente_id' => (int) $i['ingrediente_id'], 'cantidad' => Unidades::num($i['cantidad'], $i['unidad']),
            'unidad' => $i['unidad'], 'se_pierde' => Unidades::corto((float) $i['merma_pct']),
        ], $st->fetchAll());
        return $p;
    }

    /** Platos que usan el artículo (para no dejar una receta coja). @return list<string> */
    public function usadoEn(int $productoId): array
    {
        $st = $this->db->prepare('SELECT p.nombre FROM receta_ingredientes i JOIN productos p ON p.id = i.receta_id WHERE i.ingrediente_id = ? ORDER BY p.nombre');
        $st->execute([$productoId]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public function exigirSinUso(int $productoId, string $que): void
    {
        if ($en = $this->usadoEn($productoId)) {
            throw new DomainException("No se puede $que: es ingrediente de " . implode(', ', array_slice($en, 0, 5)) . (count($en) > 5 ? ' y ' . (count($en) - 5) . ' más' : '') . '.');
        }
    }

    // ---------- Guardar ----------

    /**
     * Guarda la receta completa (reemplaza la anterior). Un plato sin ingredientes queda sin receta.
     * $d: ingredientes = [{ingrediente_id, cantidad, unidad, se_pierde}], notas,
     *     y en preparaciones rinde + rinde_unidad (cuánto sale por tanda).
     */
    public function guardar(int $productoId, array $d, int $usuarioId): void
    {
        $p = $this->obtener($productoId) ?? throw new DomainException('Ese producto no lleva receta.');
        $esPreparacion = $p['tipo'] === 'PREPARACION';
        $lineas = $this->validar($p, $d['ingredientes'] ?? []);
        $rinde = 1.0;
        if ($esPreparacion) {
            $unidad = Unidades::leer((string) ($d['rinde_unidad'] ?? $p['unidad_ver']));
            if (Unidades::base($unidad) !== $p['unidad_base']) {
                throw new DomainException("{$p['nombre']} se mide en {$p['unidad_ver']}: escriba cuánto rinde en esa medida.");
            }
            $rinde = Unidades::aBase(Unidades::leerNumero($d['rinde'] ?? ''), $unidad);
            if ($rinde <= 0) {
                throw new DomainException("Escriba cuánto sale por tanda de {$p['nombre']}.");
            }
            if (!$lineas) {
                throw new DomainException("Agregue al menos un ingrediente a {$p['nombre']}.");
            }
        }
        $notas = trim((string) ($d['notas'] ?? '')) ?: null;
        if ($notas !== null && mb_strlen($notas) > 500) {
            throw new DomainException('Las notas para cocina admiten hasta 500 caracteres.');
        }

        Database::transaccion($this->db, function () use ($p, $productoId, $lineas, $rinde, $notas, $usuarioId, $esPreparacion): void {
            $this->db->prepare('DELETE FROM receta_ingredientes WHERE receta_id = ?')->execute([$productoId]);
            if (!$lineas) {
                $this->db->prepare('DELETE FROM recetas WHERE producto_id = ?')->execute([$productoId]);
                return;
            }
            $this->db->prepare(
                'INSERT INTO recetas (producto_id, rendimiento, notas, actualizada_por) VALUES (?,?,?,?)
                 ON DUPLICATE KEY UPDATE rendimiento = VALUES(rendimiento), notas = VALUES(notas), actualizada_por = VALUES(actualizada_por), actualizada_en = NOW()'
            )->execute([$productoId, $rinde, $notas, $usuarioId]);
            $st = $this->db->prepare('INSERT INTO receta_ingredientes (receta_id, ingrediente_id, cantidad, unidad, merma_pct) VALUES (?,?,?,?,?)');
            foreach ($lineas as $l) {
                $st->execute([$productoId, $l['ingrediente_id'], $l['cantidad'], $l['unidad'], $l['merma']]);
            }
            if (!$esPreparacion) {
                $this->pasarAReceta($p, $usuarioId);
            }
        });
    }

    /** El plato deja de llevar existencia propia: desde ahora bajan sus ingredientes. */
    private function pasarAReceta(array $p, int $usuarioId): void
    {
        if ($p['controla_stock']) {
            $this->exigirSinUso((int) $p['id'], "pasar {$p['nombre']} a receta");
            $this->inventario->vaciar((int) $p['id'], 'Pasa a receta', $usuarioId);
        }
        $this->db->prepare('UPDATE productos SET controla_stock = 0, sin_material = 0 WHERE id = ?')->execute([$p['id']]);
    }

    /** @return list<array{ingrediente_id:int,cantidad:float,unidad:string,merma:float}> */
    private function validar(array $p, array $lineas): array
    {
        $articulos = array_column($this->db->query('SELECT id, nombre, tipo, unidad_base, controla_stock, activo FROM productos')->fetchAll(), null, 'id');
        $ok = [];
        foreach ($lineas as $l) {
            $id = (int) ($l['ingrediente_id'] ?? 0);
            $cantidad = Unidades::leerNumero($l['cantidad'] ?? '');
            if ($id === 0 && $cantidad == 0) {
                continue; // renglón vacío
            }
            $a = $articulos[$id] ?? throw new DomainException('Elija el ingrediente de cada renglón.');
            if ($id === (int) $p['id']) {
                throw new DomainException("{$p['nombre']} no puede ser ingrediente de sí misma.");
            }
            if (!$a['controla_stock'] || !$a['activo']) {
                throw new DomainException("{$a['nombre']} no lleva existencia: no puede ser ingrediente.");
            }
            if (isset($ok[$id])) {
                throw new DomainException("{$a['nombre']} está dos veces en la receta. Deje un solo renglón.");
            }
            $unidad = Unidades::leer((string) ($l['unidad'] ?? ''));
            if (Unidades::base($unidad) !== $a['unidad_base']) {
                throw new DomainException("{$a['nombre']} no se mide en $unidad. Use: " . implode(', ', Unidades::de($a['unidad_base'])) . '.');
            }
            $base = Unidades::aBase($cantidad, $unidad);
            if ($base <= 0 || $base > 9999999) {
                throw new DomainException("Escriba la cantidad de {$a['nombre']}.");
            }
            $merma = Unidades::leerNumero(rtrim((string) ($l['se_pierde'] ?? '0'), ' %'));
            if ($merma < 0 || $merma > 95) {
                throw new DomainException("{$a['nombre']}: lo que se pierde debe estar entre 0 y 95 %.");
            }
            $ok[$id] = ['ingrediente_id' => $id, 'cantidad' => $base, 'unidad' => $unidad, 'merma' => round($merma, 2)];
        }
        if ($p['tipo'] === 'PREPARACION') {
            $this->exigirSinCirculo($p, array_keys($ok), $articulos);
        }
        return array_values($ok);
    }

    /** La salsa A no puede llevar la salsa B si la B, directa o indirectamente, lleva la A. */
    private function exigirSinCirculo(array $p, array $ingredientes, array $articulos): void
    {
        $lleva = [];
        foreach ($this->db->query("SELECT i.receta_id, i.ingrediente_id FROM receta_ingredientes i JOIN productos p ON p.id = i.ingrediente_id AND p.tipo = 'PREPARACION'")->fetchAll() as $f) {
            $lleva[(int) $f['receta_id']][] = (int) $f['ingrediente_id'];
        }
        foreach ($ingredientes as $inicio) {
            $pendientes = [$inicio];
            $vistos = [];
            while ($pendientes) {
                $x = array_pop($pendientes);
                if ($x === (int) $p['id']) {
                    throw new DomainException("{$articulos[$inicio]['nombre']} ya lleva {$p['nombre']}: una no puede ser ingrediente de la otra.");
                }
                if (!isset($vistos[$x])) {
                    $vistos[$x] = true;
                    array_push($pendientes, ...($lleva[$x] ?? []));
                }
            }
        }
    }

    /**
     * Carga masiva: un renglón por ingrediente. plato e ingrediente aceptan el SKU o el nombre exacto.
     * Cada plato del archivo reemplaza su receta completa; los que no vienen quedan igual.
     * @return array{recetas:int, renglones:int}
     */
    public function importarCsv(string $contenido, int $usuarioId): array
    {
        $filas = Csv::leer($contenido, ['plato', 'ingrediente', 'cantidad', 'unidad'], self::COLUMNAS_CSV);
        $indice = [];
        foreach ($this->db->query('SELECT id, sku, nombre FROM productos ORDER BY activo')->fetchAll() as $a) {
            $indice[mb_strtolower($a['nombre'])] = (int) $a['id'];
        }
        foreach ($this->db->query('SELECT id, sku FROM productos')->fetchAll() as $a) {
            $indice[mb_strtolower($a['sku'])] = (int) $a['id']; // el SKU manda sobre un nombre igual
        }
        $recetas = $primera = $errores = [];
        foreach ($filas as $n => $f) {
            $plato = $indice[mb_strtolower($f['plato'])] ?? null;
            $ing = $indice[mb_strtolower($f['ingrediente'])] ?? null;
            if (!$plato || !$ing) {
                $errores[] = "Fila $n: no existe \"" . ($plato ? $f['ingrediente'] : $f['plato']) . '"';
                continue;
            }
            $primera[$plato] ??= $n;
            $recetas[$plato]['ingredientes'][] = ['ingrediente_id' => $ing, 'cantidad' => $f['cantidad'], 'unidad' => $f['unidad'], 'se_pierde' => $f['se_pierde'] ?? 0];
            if (($f['rinde'] ?? '') !== '') {
                $recetas[$plato]['rinde'] = $f['rinde'];
                $recetas[$plato] += ($f['rinde_unidad'] ?? '') !== '' ? ['rinde_unidad' => $f['rinde_unidad']] : [];
            }
        }
        Csv::rechazar($errores);
        Database::transaccion($this->db, function () use ($recetas, $primera, $usuarioId): void {
            $errores = [];
            foreach ($recetas as $plato => $d) {
                try {
                    $this->guardar($plato, $d + ['notas' => $this->obtener($plato)['notas'] ?? ''], $usuarioId);
                } catch (DomainException $e) {
                    $errores[] = "Fila {$primera[$plato]}: " . $e->getMessage();
                }
            }
            Csv::rechazar($errores); // deshace también las que sí estaban bien
        });
        return ['recetas' => count($recetas), 'renglones' => count($filas)];
    }

    // ---------- Merma y producción ----------

    /**
     * Material de $cantidad unidades de una línea (producto o partes de combo) con los costos de la tienda.
     * @return array{0:array<int,float>,1:?float} [artículo => unidades base, costo en centavos o null]
     */
    public function gasto(int $tiendaId, array $partes, float $cantidad): array
    {
        [$baja, $costo] = self::material($partes, $this->porUnidad($partes), $this->costos($tiendaId));
        return [array_map(fn ($n) => $n * $cantidad, $baja), $costo === null ? null : $costo * $cantidad];
    }

    /** @param array<int,float> $material artículo => unidades base que se botaron */
    public function sacarMerma(int $tiendaId, array $material, string $ref, string $motivo, int $usuarioId): void
    {
        Database::transaccion($this->db, fn () => $this->inventario->descontar($tiendaId, $material, 'MERMA', $ref, $usuarioId, mb_substr($motivo, 0, 150), $this->costos($tiendaId)));
    }

    /** Merma de un plato del menú (devuelto, se cayó): sale el material de su receta. @return ?float costo en centavos */
    public function botarPlato(int $tiendaId, int $productoId, float $cantidad, string $motivo, int $usuarioId): ?float
    {
        $p = $this->obtener($productoId) ?? throw new DomainException('Elija un plato del menú.');
        if ($cantidad <= 0 || $cantidad > 999) {
            throw new DomainException('Escriba cuántos platos se botaron.');
        }
        if (trim($motivo) === '') {
            throw new DomainException('Escriba el motivo de la merma (ej.: plato devuelto).');
        }
        [$gasto, $costo] = $this->gasto($tiendaId, [$productoId], $cantidad);
        if (!$gasto) {
            throw new DomainException("{$p['nombre']} no tiene receta: no hay material que descontar.");
        }
        $this->sacarMerma($tiendaId, $gasto, 'PLATO ' . $p['sku'], Unidades::corto($cantidad) . " × {$p['nombre']}: " . trim($motivo), $usuarioId);
        return $costo;
    }

    /**
     * Lo que baja al vender (o botar) esos productos, en palabras de cocina.
     * @return array{baja:list<array{nombre:string,cantidad:string}>, costo:?float, sin_receta:list<string>}
     */
    public function describir(int $tiendaId, array $productoIds): array
    {
        $porUnidad = $this->porUnidad($productoIds);
        [$baja, $costo] = self::material($productoIds, $porUnidad, $this->costos($tiendaId));
        $ids = array_merge(array_keys($baja), array_keys($porUnidad));
        $nombres = [];
        if ($ids) {
            $st = $this->db->prepare('SELECT id, nombre, unidad_base FROM productos WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute($ids);
            $nombres = array_column($st->fetchAll(), null, 'id');
        }
        $filas = [];
        foreach ($baja as $id => $n) {
            $filas[] = ['nombre' => $nombres[$id]['nombre'], 'cantidad' => Unidades::enCocina($n, $nombres[$id]['unidad_base'])];
        }
        return ['baja' => $filas, 'costo' => $costo, 'sin_receta' => array_values(array_map(fn ($id) => $nombres[$id]['nombre'], array_keys($porUnidad, null, true)))];
    }

    /**
     * Registra una tanda: bajan los ingredientes y sube la preparación con ese costo.
     * @param float $salio lo que salió de verdad, en unidad base
     * @return array{id:int, costo:int, cortos:list<string>} cortos = ingredientes que quedaron en negativo
     */
    public function producir(int $tiendaId, int $productoId, float $tandas, float $salio, string $nota, int $usuarioId): array
    {
        $p = $this->obtener($productoId);
        $receta = $this->recetas([$productoId])[$productoId] ?? null;
        if (!$p || $p['tipo'] !== 'PREPARACION' || !$receta) {
            throw new DomainException('Elija una preparación que tenga receta.');
        }
        if ($tandas <= 0 || $tandas > 1000 || $salio <= 0) {
            throw new DomainException('Escriba cuántas tandas hizo y cuánto salió.');
        }
        $gasto = array_map(fn ($n) => round($n * (float) $p['rendimiento'] * $tandas, 3), $receta);

        return Database::transaccion($this->db, function () use ($tiendaId, $productoId, $gasto, $salio, $nota, $usuarioId): array {
            $this->inventario->bloquearVarios($tiendaId, [$productoId, ...array_keys($gasto)]);
            $costos = $this->costos($tiendaId);
            $costo = 0.0;
            foreach ($gasto as $ing => $n) {
                $costo += $n * ($costos[$ing] ?? 0);
            }
            $this->db->prepare('INSERT INTO producciones (tienda_id, producto_id, cantidad, costo_total, usuario_id, nota) VALUES (?,?,?,?,?,?)')
                ->execute([$tiendaId, $productoId, $salio, (int) round($costo), $usuarioId, mb_substr(trim($nota), 0, 150) ?: null]);
            $id = (int) $this->db->lastInsertId();
            $this->inventario->descontar($tiendaId, $gasto, 'PRODUCCION_SALIDA', "TANDA #$id", $usuarioId, null, $costos);
            $this->inventario->entradaConCosto($tiendaId, $productoId, $salio, $costo / $salio, 'PRODUCCION_ENTRADA', "TANDA #$id", $usuarioId);
            $st = $this->db->prepare('SELECT p.nombre FROM inventario i JOIN productos p ON p.id = i.producto_id WHERE i.tienda_id = ? AND i.existencia < 0
                AND i.producto_id IN (' . implode(',', array_fill(0, count($gasto), '?')) . ') ORDER BY p.nombre');
            $st->execute([$tiendaId, ...array_keys($gasto)]);
            return ['id' => $id, 'costo' => (int) round($costo), 'cortos' => $st->fetchAll(PDO::FETCH_COLUMN)];
        });
    }
}
