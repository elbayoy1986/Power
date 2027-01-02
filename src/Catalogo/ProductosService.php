<?php
declare(strict_types=1);

namespace App\Catalogo;

use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Support\Csv;
use App\Support\Database;
use App\Support\Money;
use DomainException;
use PDO;
use Throwable;

/** Alta, edición y carga masiva (CSV) del catálogo central. */
final class ProductosService
{
    public const COLUMNAS_CSV = ['sku', 'nombre', 'categoria', 'precio', 'impuesto', 'vendible_solo', 'controla_stock', 'minimo'];

    /** Qué baja del inventario al vender el producto. */
    public const AL_VENDER = [
        'P' => ['Baja este producto', 'Lo que se vende como se compra: cerveza, agua'],
        'R' => ['Baja su receta', 'Lo que se prepara: hamburguesa, alitas, papas'],
        'N' => ['No baja nada', 'Cargos sin material: servicio a domicilio'],
    ];

    private RecetasService $recetas;

    public function __construct(private PDO $db, private InventarioService $inventario, ?RecetasService $recetas = null)
    {
        $this->recetas = $recetas ?? new RecetasService($db, $inventario);
    }

    /** P, R o N según cómo está guardado el producto. */
    public static function alVender(array $producto): string
    {
        return $producto['controla_stock'] ? 'P' : ($producto['sin_material'] ? 'N' : 'R');
    }

    /**
     * Crea o actualiza (si trae id) un producto. Devuelve el id.
     * Qué baja al vender: al_vender (P, R o N) si viene del formulario; si no, controla_stock del Excel.
     */
    public function guardar(array $d, ?int $usuarioId = null): int
    {
        $p = $this->normalizar($d);
        $id = (int) ($d['id'] ?? 0);

        $st = $this->db->prepare('SELECT id FROM productos WHERE sku = ? AND id <> ?');
        $st->execute([$p['sku'], $id]);
        if ($st->fetchColumn()) {
            throw new DomainException("El SKU {$p['sku']} ya existe en otro producto.");
        }
        $previo = null;
        if ($id) {
            $st = $this->db->prepare('SELECT id, nombre, tipo, controla_stock, sin_material FROM productos WHERE id = ?');
            $st->execute([$id]);
            $previo = $st->fetch() ?: throw new DomainException('Producto no encontrado.');
            if ($previo['tipo'] !== 'VENTA') {
                throw new DomainException("{$p['sku']} es un ingrediente ({$previo['nombre']}): se edita en Ingredientes.");
            }
        }
        $baja = $this->resolverAlVender($p, $previo);
        $p['controla_stock'] = (int) ($baja === 'P');
        $p['sin_material'] = (int) ($baja === 'N');
        return Database::transaccion($this->db, fn () => $this->escribir($id, $p, $d, $previo, $baja, $usuarioId));
    }

    private function escribir(int $id, array $p, array $d, ?array $previo, string $baja, ?int $usuarioId): int
    {
        $p['categoria_id'] = $this->categoriaId($d);
        if ($previo && $previo['controla_stock'] && $baja !== 'P') {
            $this->recetas->exigirSinUso($id, "quitarle la existencia a {$previo['nombre']}");
            $this->inventario->vaciar($id, $baja === 'R' ? 'Pasa a receta' : 'Deja de llevar existencia', $usuarioId);
        }
        if ($id) {
            $this->db->prepare(
                'UPDATE productos SET categoria_id = ?, sku = ?, nombre = ?, precio_centavos = ?, tipo_impuesto = ?,
                        vendible_solo = ?, controla_stock = ?, sin_material = ? WHERE id = ?'
            )->execute([$p['categoria_id'], $p['sku'], $p['nombre'], $p['precio'], $p['impuesto'], $p['vendible_solo'], $p['controla_stock'], $p['sin_material'], $id]);
        } else {
            $this->db->prepare(
                'INSERT INTO productos (categoria_id, sku, nombre, precio_centavos, tipo_impuesto, vendible_solo, controla_stock, sin_material)
                 VALUES (?,?,?,?,?,?,?,?)'
            )->execute([$p['categoria_id'], $p['sku'], $p['nombre'], $p['precio'], $p['impuesto'], $p['vendible_solo'], $p['controla_stock'], $p['sin_material']]);
            $id = (int) $this->db->lastInsertId();
        }
        $this->inventario->asegurarFilas($id);
        return $id;
    }

    /**
     * Volver a cargar el menú desde Excel no debe deshacer las recetas:
     *  - sin la columna controla_stock, el producto queda como estaba;
     *  - con 1, un plato que ya tiene receta la conserva;
     *  - con 0, uno nuevo queda pendiente de receta y uno marcado "no baja nada" sigue igual.
     */
    private function resolverAlVender(array $p, ?array $previo): string
    {
        $actual = $previo ? self::alVender($previo) : null;
        if ($p['al_vender'] !== null) {
            return $p['al_vender'];
        }
        if ($p['controla_stock'] === null) {
            return $actual ?? 'P';
        }
        if ($p['controla_stock'] === 0) {
            return $actual === 'N' ? 'N' : 'R';
        }
        return $actual === 'R' && $this->recetas->obtener((int) $previo['id'])['ingredientes'] ? 'R' : 'P';
    }

    public function alternar(int $id): void
    {
        $st = $this->db->prepare("SELECT nombre, activo FROM productos WHERE id = ? AND tipo = 'VENTA'");
        $st->execute([$id]);
        $p = $st->fetch() ?: throw new DomainException('Producto no encontrado.');
        if ($p['activo']) {
            $this->recetas->exigirSinUso($id, "desactivar {$p['nombre']}");
        }
        $this->db->prepare('UPDATE productos SET activo = 1 - activo WHERE id = ?')->execute([$id]);
    }

    /**
     * Carga masiva. Columnas (con encabezado): sku,nombre,categoria,precio,impuesto[,vendible_solo,controla_stock,minimo]
     * - Si el SKU existe se actualiza; si no, se crea. La categoría se crea si no existe.
     * - "minimo" se aplica en todas las tiendas.
     * - controla_stock: 1 = al vender baja el producto; 0 = baja su receta. Nunca deshace una receta ya guardada.
     * - Todo o nada: si una fila tiene error no se guarda ninguna y se reportan todas las filas con error.
     * @return array{creados:int, actualizados:int}
     */
    public function importarCsv(string $contenido, ?int $usuarioId = null): array
    {
        $filas = $errores = $skus = [];
        foreach (Csv::leer($contenido, ['sku', 'nombre', 'categoria', 'precio'], self::COLUMNAS_CSV) as $n => $fila) {
            try {
                $p = $this->normalizar($fila);
                if (isset($skus[$p['sku']])) {
                    throw new DomainException("SKU repetido en el archivo (fila {$skus[$p['sku']]}).");
                }
                $skus[$p['sku']] = $n;
                $filas[] = $fila;
            } catch (DomainException $e) {
                $errores[] = "Fila $n: " . $e->getMessage();
            }
        }
        Csv::rechazar($errores);

        $creados = $actualizados = 0;
        $this->db->beginTransaction();
        try {
            $buscar = $this->db->prepare('SELECT id FROM productos WHERE sku = ?');
            foreach ($filas as $fila) {
                $buscar->execute([strtoupper(trim($fila['sku']))]);
                $fila['id'] = (int) $buscar->fetchColumn();
                $fila['id'] ? $actualizados++ : $creados++;
                $id = $this->guardar($fila, $usuarioId);
                if (($fila['minimo'] ?? '') !== '') {
                    $this->db->prepare('UPDATE inventario SET minimo = ? WHERE producto_id = ?')->execute([max(0, (float) $fila['minimo']), $id]);
                }
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['creados' => $creados, 'actualizados' => $actualizados];
    }

    private function normalizar(array $d): array
    {
        $sku = strtoupper(trim((string) ($d['sku'] ?? '')));
        $nombre = trim((string) ($d['nombre'] ?? ''));
        $precioTxt = trim((string) ($d['precio'] ?? ''));
        $imp = strtoupper(trim((string) ($d['impuesto'] ?? $d['tipo_impuesto'] ?? 'G15'))) ?: 'G15';
        $imp = ['15' => 'G15', '18' => 'G18', 'EXENTO' => 'EXE', '0' => 'EXE'][$imp] ?? $imp;

        if (!preg_match('/^[A-Z0-9][A-Z0-9_.-]{0,29}$/', $sku)) {
            throw new DomainException('SKU inválido: use letras, números, guion o punto (máx. 30).');
        }
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            throw new DomainException("Nombre vacío o muy largo ($sku).");
        }
        if (!preg_match('/^\d{1,7}([.,]\d{1,2})?$/', $precioTxt)) {
            throw new DomainException("Precio inválido \"$precioTxt\" ($sku). Use 120.00");
        }
        if (!in_array($imp, ['G15', 'G18', 'EXE'], true)) {
            throw new DomainException("Impuesto \"$imp\" inválido ($sku). Use G15, G18 o EXE.");
        }
        if (trim((string) ($d['categoria'] ?? '')) === '' && empty($d['categoria_id'])) {
            throw new DomainException("Falta la categoría ($sku).");
        }
        $bool = fn ($v, $def) => ($v === null || $v === '') ? $def : (int) in_array(strtolower(trim((string) $v)), ['1', 'si', 'sí', 'true', 'x', 'on'], true);
        return [
            'sku' => $sku, 'nombre' => $nombre, 'impuesto' => $imp,
            'precio' => Money::aCentavos(str_replace(',', '.', $precioTxt)),
            'vendible_solo' => $bool($d['vendible_solo'] ?? null, 1),
            'controla_stock' => $bool($d['controla_stock'] ?? null, null),
            'al_vender' => isset(self::AL_VENDER[$d['al_vender'] ?? '']) ? $d['al_vender'] : null,
        ];
    }

    private function categoriaId(array $d): int
    {
        if (!empty($d['categoria_id'])) {
            return (int) $d['categoria_id'];
        }
        $nombre = trim((string) $d['categoria']);
        $st = $this->db->prepare('SELECT id FROM categorias WHERE nombre = ?');
        $st->execute([$nombre]);
        if ($id = $st->fetchColumn()) {
            return (int) $id;
        }
        $this->db->prepare('INSERT INTO categorias (nombre, orden) SELECT ?, COALESCE(MAX(orden), 0) + 1 FROM categorias')->execute([$nombre]);
        return (int) $this->db->lastInsertId();
    }
}
