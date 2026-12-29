<?php
declare(strict_types=1);

namespace App\Catalogo;

use App\Support\Money;
use DomainException;
use PDO;
use Throwable;

/**
 * Alta de promociones. Valida que la regla esté completa según su tipo: una promoción sin precio,
 * sin cantidades o con un porcentaje fuera de rango regalaría producto en la caja.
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

    /** $d: datos del formulario. items_a / items_b: "P:12" (producto), "C:3" (combo) o "K:2" (categoría). */
    public function crear(array $d): int
    {
        $p = $this->validar($d);
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT INTO promociones (nombre, tipo, cantidad_n, cantidad_m, precio_centavos, porcentaje, prioridad,
                                          fecha_inicio, fecha_fin, dias_semana, hora_inicio, hora_fin)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([$p['nombre'], $p['tipo'], $p['n'], $p['m'], $p['precio'], $p['porcentaje'], $p['prioridad'],
                $p['desde'], $p['hasta'], $p['dias'], $p['hora_inicio'], $p['hora_fin']]);
            $id = (int) $this->db->lastInsertId();

            $st = $this->db->prepare('INSERT INTO promocion_items (promocion_id, grupo, producto_id, combo_id, categoria_id) VALUES (?,?,?,?,?)');
            foreach (['A' => $p['items_a'], 'B' => $p['items_b']] as $grupo => $lista) {
                foreach ($lista as [$clase, $ref]) {
                    $st->execute([$id, $grupo, $clase === 'P' ? $ref : null, $clase === 'C' ? $ref : null, $clase === 'K' ? $ref : null]);
                }
            }
            $st = $this->db->prepare('INSERT INTO promocion_tiendas (promocion_id, tienda_id) VALUES (?, ?)');
            foreach (array_unique(array_map('intval', $d['tiendas'] ?? [])) as $t) {
                $st->execute([$id, $t]);
            }
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function validar(array $d): array
    {
        $nombre = trim((string) ($d['nombre'] ?? ''));
        $tipo = (string) ($d['tipo'] ?? '');
        if ($nombre === '' || mb_strlen($nombre) > 120) {
            throw new DomainException('Escriba el nombre de la promoción (máx. 120 caracteres).');
        }
        if (!isset(self::TIPOS[$tipo])) {
            throw new DomainException('Elija el tipo de promoción.');
        }
        $n = $m = $precio = $porcentaje = null;
        if ($tipo === 'MIX_PRECIO') {
            $n = self::entero($d['cantidad_n'] ?? '');
            $precio = preg_match('/^[\d,]{1,9}(\.\d{1,2})?$/', trim((string) ($d['precio'] ?? ''))) ? Money::aCentavos($d['precio']) : 0;
            if ($n < 1 || $n > 50) {
                throw new DomainException('Escriba cuántos artículos lleva la promoción (Lleva N).');
            }
            if ($precio <= 0) {
                throw new DomainException('Escriba el precio del grupo: sin precio la promoción regalaría los artículos.');
            }
        } elseif ($tipo === 'NXM') {
            $n = self::entero($d['cantidad_n'] ?? '');
            $m = self::entero($d['cantidad_m'] ?? '');
            if ($m < 1 || $n <= $m || $n > 50) {
                throw new DomainException('En "Lleva N paga M", N debe ser mayor que M y M al menos 1 (2x1: lleva 2, paga 1).');
            }
        } else {
            $texto = str_replace(',', '.', trim((string) ($d['porcentaje'] ?? '')));
            $porcentaje = is_numeric($texto) ? (float) $texto : 0.0;
            if ($porcentaje <= 0 || $porcentaje > 100) {
                throw new DomainException('El porcentaje debe ser mayor que 0 y como máximo 100.');
            }
        }

        $itemsA = self::articulos($d['items_a'] ?? []);
        $itemsB = $tipo === 'X_LLEVA_Y' ? self::articulos($d['items_b'] ?? []) : [];
        if (!$itemsA) {
            throw new DomainException('Elija al menos un artículo o categoría que participe.');
        }
        if ($tipo === 'X_LLEVA_Y' && !$itemsB) {
            throw new DomainException('Elija los artículos premio (Y).');
        }
        $desde = (string) ($d['fecha_inicio'] ?? '');
        $hasta = (string) ($d['fecha_fin'] ?? '');
        foreach ([$desde, $hasta] as $f) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) {
                throw new DomainException('Escriba las fechas de inicio y fin.');
            }
        }
        if ($hasta < $desde) {
            throw new DomainException('La fecha final es anterior a la inicial.');
        }
        $hora = fn ($v, string $def) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $v) ? (string) $v : $def;
        return [
            'nombre' => $nombre, 'tipo' => $tipo, 'n' => $n, 'm' => $m, 'precio' => $precio, 'porcentaje' => $porcentaje,
            'prioridad' => is_numeric($d['prioridad'] ?? null) ? (int) $d['prioridad'] : 100,
            'desde' => $desde, 'hasta' => $hasta,
            'dias' => implode('', array_intersect(['1', '2', '3', '4', '5', '6', '7'], $d['dias'] ?? [])) ?: '1234567',
            'hora_inicio' => $hora($d['hora_inicio'] ?? '', '00:00') . ':00', 'hora_fin' => $hora($d['hora_fin'] ?? '', '23:59') . ':59',
            'items_a' => $itemsA, 'items_b' => $itemsB,
        ];
    }

    private static function entero(mixed $v): int
    {
        return ctype_digit(trim((string) $v)) ? (int) $v : 0;
    }

    /** @return array<int,array{0:string,1:int}> */
    private static function articulos(mixed $lista): array
    {
        $r = [];
        foreach (is_array($lista) ? $lista : [] as $ref) {
            if (preg_match('/^([PCK]):(\d+)$/', (string) $ref, $x)) {
                $r[] = [$x[1], (int) $x[2]];
            }
        }
        return $r;
    }
}
