<?php
declare(strict_types=1);

namespace App\Inventario;

use App\Support\Csv;
use App\Support\Database;
use App\Support\Money;
use DomainException;
use PDO;

/**
 * Ingredientes (lo que se compra y se gasta) y preparaciones (lo que hace la cocina por tandas).
 * Son filas de `productos` que no se venden, así que compras, traslados, mermas y kárdex ya sirven para ellos.
 */
final class IngredientesService
{
    public const COLUMNAS_CSV = ['sku', 'nombre', 'mostrar_en', 'minimo', 'presentacion', 'trae', 'unidad', 'precio', 'impuesto', 'tipo'];
    public const TIPOS = ['INGREDIENTE' => 'Se compra', 'PREPARACION' => 'Se prepara aquí'];

    public function __construct(private PDO $db, private InventarioService $inventario, private RecetasService $recetas)
    {
    }

    /** Ingredientes y preparaciones con sus presentaciones, costo y existencia en la tienda. */
    public function lista(int $tiendaId, string $buscar = ''): array
    {
        $st = $this->db->prepare(
            "SELECT p.*, i.existencia, i.minimo FROM productos p LEFT JOIN inventario i ON i.producto_id = p.id AND i.tienda_id = ?
             WHERE p.tipo <> 'VENTA' AND (? = '' OR p.nombre LIKE ? OR p.sku LIKE ?) ORDER BY p.activo DESC, p.tipo, p.nombre"
        );
        $st->execute([$tiendaId, $buscar, "%$buscar%", "%$buscar%"]);
        $filas = $st->fetchAll();
        $pres = $this->presentaciones();
        $costos = $this->recetas->costos($tiendaId);
        foreach ($filas as &$f) {
            $f['presentaciones'] = $pres[(int) $f['id']] ?? [];
            $f['costo'] = $costos[(int) $f['id']] ?? null; // centavos por unidad base
        }
        unset($f);
        return $filas;
    }

    /** @return array<int,list<array{id:int,nombre:string,factor:float}>> producto_id => presentaciones activas */
    public function presentaciones(): array
    {
        $r = [];
        foreach ($this->db->query('SELECT id, producto_id, nombre, factor FROM presentaciones WHERE activa = 1 ORDER BY factor DESC, nombre')->fetchAll() as $p) {
            $r[(int) $p['producto_id']][] = ['id' => (int) $p['id'], 'nombre' => $p['nombre'], 'factor' => (float) $p['factor']];
        }
        return $r;
    }

    /**
     * Crea o actualiza un ingrediente o preparación.
     * $d: id?, sku? (se genera), nombre, tipo, unidad_ver, minimo (en unidad_ver, para las tiendas que no tienen),
     *     impuesto, presentaciones = [{nombre, trae, unidad}], precio = L sin ISV de la primera presentación (opcional)
     */
    public function guardar(array $d, ?int $tiendaId = null): int
    {
        $id = (int) ($d['id'] ?? 0);
        $nombre = trim((string) ($d['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            throw new DomainException('Escriba el nombre (máximo 120 caracteres).');
        }
        $tipo = isset(self::TIPOS[$d['tipo'] ?? '']) ? $d['tipo'] : 'INGREDIENTE';
        $ver = Unidades::leer((string) ($d['unidad_ver'] ?? 'u'));
        $base = Unidades::base($ver);
        $imp = in_array($d['impuesto'] ?? '', ['G15', 'G18', 'EXE'], true) ? $d['impuesto'] : 'G15';

        $previo = null;
        if ($id) {
            $st = $this->db->prepare("SELECT * FROM productos WHERE id = ? AND tipo <> 'VENTA'");
            $st->execute([$id]);
            $previo = $st->fetch() ?: throw new DomainException('Ingrediente no encontrado.');
            if ($previo['unidad_base'] !== $base) {
                $this->exigirSinMovimientos($id, "{$nombre} ya tiene movimientos o recetas en {$previo['unidad_ver']}: no puede pasar a $ver. Cree otro ingrediente.");
            }
            if ($previo['tipo'] !== $tipo && $this->recetas->obtener($id) && $tipo === 'INGREDIENTE' && $this->recetas->obtener($id)['ingredientes']) {
                throw new DomainException("$nombre tiene receta: no puede pasar a ingrediente comprado.");
            }
        }
        $st = $this->db->prepare("SELECT nombre FROM productos WHERE nombre = ? AND tipo <> 'VENTA' AND id <> ?");
        $st->execute([$nombre, $id]);
        if ($st->fetchColumn()) {
            throw new DomainException("Ya existe \"$nombre\" en Ingredientes.");
        }
        $sku = strtoupper(trim((string) ($d['sku'] ?? ''))) ?: ($previo['sku'] ?? $this->skuNuevo($nombre, $tipo));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,29}$/', $sku)) {
            throw new DomainException('SKU inválido: use letras, números, guion o punto (máx. 30).');
        }
        $st = $this->db->prepare('SELECT nombre FROM productos WHERE sku = ? AND id <> ?');
        $st->execute([$sku, $id]);
        if ($otro = $st->fetchColumn()) {
            throw new DomainException("El SKU $sku ya lo usa $otro.");
        }

        return Database::transaccion($this->db, function () use ($d, $id, $sku, $nombre, $tipo, $ver, $base, $imp, $tiendaId): int {
            if ($id) {
                $this->db->prepare('UPDATE productos SET sku = ?, nombre = ?, tipo = ?, unidad_base = ?, unidad_ver = ?, tipo_impuesto = ? WHERE id = ?')
                    ->execute([$sku, $nombre, $tipo, $base, $ver, $imp, $id]);
            } else {
                $this->db->prepare(
                    'INSERT INTO productos (categoria_id, sku, nombre, tipo, unidad_base, unidad_ver, precio_centavos, tipo_impuesto, vendible_solo, controla_stock)
                     VALUES (NULL,?,?,?,?,?,0,?,0,1)'
                )->execute([$sku, $nombre, $tipo, $base, $ver, $imp]);
                $id = (int) $this->db->lastInsertId();
            }
            $this->inventario->asegurarFilas($id);
            if (trim((string) ($d['minimo'] ?? '')) !== '') {
                $min = Unidades::aBase(max(0, Unidades::leerNumero($d['minimo'])), $ver);
                $this->db->prepare('UPDATE inventario SET minimo = ? WHERE producto_id = ?' . ($tiendaId ? ' AND (tienda_id = ? OR minimo = 0)' : ''))
                    ->execute($tiendaId ? [$min, $id, $tiendaId] : [$min, $id]);
            }
            $primera = isset($d['presentaciones']) ? $this->guardarPresentaciones($id, $base, $tipo === 'PREPARACION' ? [] : $d['presentaciones']) : null;
            $this->costoInicial($id, $d['precio'] ?? '', $primera ?? Unidades::factor($ver));
            return $id;
        });
    }

    /**
     * Cómo se compra un artículo. Las que ya no vienen se desactivan (las compras viejas las siguen citando).
     * @return ?float factor de la primera presentación
     */
    public function guardarPresentaciones(int $productoId, string $base, array $lista): ?float
    {
        $filas = [];
        foreach ($lista as $p) {
            $nombre = trim((string) ($p['nombre'] ?? ''));
            $trae = Unidades::leerNumero($p['trae'] ?? '');
            if ($nombre === '' && $trae == 0) {
                continue;
            }
            $unidad = Unidades::leer((string) ($p['unidad'] ?? ''));
            if ($nombre === '' || mb_strlen($nombre) > 40) {
                throw new DomainException('Cada presentación lleva un nombre de hasta 40 letras (por ejemplo: Caja 24 lb).');
            }
            if (Unidades::base($unidad) !== $base) {
                throw new DomainException("\"$nombre\": use una de estas unidades: " . implode(', ', Unidades::de($base)) . '.');
            }
            if ($trae <= 0) {
                throw new DomainException("\"$nombre\": escriba cuánto trae.");
            }
            if (isset($filas[mb_strtolower($nombre)])) {
                throw new DomainException("\"$nombre\" está repetida.");
            }
            $filas[mb_strtolower($nombre)] = [$nombre, round($trae * Unidades::factor($unidad), 4)];
        }
        $this->db->prepare('UPDATE presentaciones SET activa = 0 WHERE producto_id = ?')->execute([$productoId]);
        $st = $this->db->prepare('INSERT INTO presentaciones (producto_id, nombre, factor) VALUES (?,?,?) ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), factor = VALUES(factor), activa = 1');
        foreach ($filas as [$nombre, $factor]) {
            $st->execute([$productoId, $nombre, $factor]);
        }
        return $filas ? reset($filas)[1] : null;
    }

    /** Precio conocido antes de la primera compra: sirve para costear recetas. No toca a quien ya tiene costo. */
    private function costoInicial(int $productoId, mixed $precio, float $factor): void
    {
        if (trim((string) $precio) === '') {
            return;
        }
        $centavos = Money::aCentavos($precio);
        if ($centavos <= 0) {
            throw new DomainException('El precio de compra debe ser mayor que cero.');
        }
        $this->db->prepare('UPDATE inventario SET costo_promedio = ? WHERE producto_id = ? AND costo_promedio = 0')->execute([round($centavos / $factor, 4), $productoId]);
    }

    public function alternar(int $id): void
    {
        $st = $this->db->prepare("SELECT nombre, activo FROM productos WHERE id = ? AND tipo <> 'VENTA'");
        $st->execute([$id]);
        $p = $st->fetch() ?: throw new DomainException('Ingrediente no encontrado.');
        if ($p['activo']) {
            $this->recetas->exigirSinUso($id, "desactivar {$p['nombre']}");
        }
        $this->db->prepare('UPDATE productos SET activo = 1 - activo WHERE id = ?')->execute([$id]);
    }

    /**
     * Carga masiva. Un renglón por ingrediente; si se compra de varias formas, se repite el SKU con otra presentación.
     * precio = L sin ISV de esa presentación (opcional), para costear recetas desde el primer día.
     * @return array{creados:int, actualizados:int}
     */
    public function importarCsv(string $contenido): array
    {
        $filas = Csv::leer($contenido, ['sku', 'nombre', 'mostrar_en'], self::COLUMNAS_CSV);
        $items = $linea = $errores = [];
        foreach ($filas as $n => $f) {
            $sku = strtoupper($f['sku']);
            if ($sku === '') {
                $errores[] = "Fila $n: falta el SKU";
                continue;
            }
            $linea[$sku] ??= $n;
            $items[$sku] ??= [
                'sku' => $sku, 'nombre' => $f['nombre'], 'unidad_ver' => $f['mostrar_en'], 'minimo' => $f['minimo'] ?? '',
                'precio' => $f['precio'] ?? '', 'impuesto' => strtoupper($f['impuesto'] ?? '') ?: 'G15',
                'tipo' => str_starts_with(strtoupper($f['tipo'] ?? ''), 'PREP') ? 'PREPARACION' : 'INGREDIENTE',
            ] + (isset($f['presentacion']) ? ['presentaciones' => []] : []); // sin esa columna no se tocan las que ya tiene
            if (($f['presentacion'] ?? '') !== '') {
                $items[$sku]['presentaciones'][] = ['nombre' => $f['presentacion'], 'trae' => $f['trae'] ?? '', 'unidad' => $f['unidad'] ?? ''];
            }
        }
        Csv::rechazar($errores);
        return Database::transaccion($this->db, function () use ($items, $linea): array {
            $r = ['creados' => 0, 'actualizados' => 0];
            $errores = [];
            $st = $this->db->prepare('SELECT id, tipo FROM productos WHERE sku = ?');
            foreach ($items as $sku => $d) {
                $st->execute([$sku]);
                $previo = $st->fetch();
                try {
                    if ($previo && $previo['tipo'] === 'VENTA') {
                        throw new DomainException("$sku es un producto del menú, no un ingrediente.");
                    }
                    $this->guardar($previo ? ['id' => $previo['id']] + $d : $d);
                    $r[$previo ? 'actualizados' : 'creados']++;
                } catch (DomainException $e) {
                    $errores[] = "Fila {$linea[$sku]}: " . $e->getMessage();
                }
            }
            Csv::rechazar($errores);
            return $r;
        });
    }

    private function exigirSinMovimientos(int $id, string $mensaje): void
    {
        $st = $this->db->prepare('SELECT EXISTS (SELECT 1 FROM inventario_movimientos WHERE producto_id = ?) OR EXISTS (SELECT 1 FROM receta_ingredientes WHERE ingrediente_id = ?) OR EXISTS (SELECT 1 FROM recetas WHERE producto_id = ?)');
        $st->execute([$id, $id, $id]);
        if ($st->fetchColumn()) {
            throw new DomainException($mensaje);
        }
    }

    /** "Carne molida" → ING-CAR, y si ya existe ING-CAR2, ING-CAR3... */
    private function skuNuevo(string $nombre, string $tipo): string
    {
        $limpio = strtr(mb_strtoupper($nombre), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N']);
        $raiz = ($tipo === 'PREPARACION' ? 'PRE-' : 'ING-') . (substr(preg_replace('/[^A-Z0-9]/', '', $limpio), 0, 3) ?: 'X');
        $st = $this->db->prepare('SELECT 1 FROM productos WHERE sku = ?');
        for ($i = 1, $sku = $raiz; ; $sku = $raiz . ++$i) {
            $st->execute([$sku]);
            if (!$st->fetchColumn()) {
                return $sku;
            }
        }
    }
}
