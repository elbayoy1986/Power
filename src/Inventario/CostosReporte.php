<?php
declare(strict_types=1);

namespace App\Inventario;

use PDO;

/**
 * Qué parte de la venta se va en material. Usa el costo guardado en cada factura, así que cambiar una
 * receta o subir el precio de la carne no altera los meses anteriores.
 * $tiendaId = null suma todas las tiendas. Fechas AAAA-MM-DD, ambas incluidas.
 */
final class CostosReporte
{
    /** Venta de la línea sin ISV, ya con sus descuentos. */
    private const SIN_ISV = "l.total / CASE l.tipo_impuesto WHEN 'G15' THEN 1.15 WHEN 'G18' THEN 1.18 ELSE 1 END";

    public function __construct(private PDO $db)
    {
    }

    /** @return list<array{nombre:string,unidades:int,venta:float,costo:int,pct:float,queda:float}> del que más se va en material al que menos */
    public function platos(?int $tiendaId, string $desde, string $hasta): array
    {
        $filas = $this->consulta('SELECT MAX(l.descripcion) AS nombre, SUM(l.cantidad) AS unidades, SUM(' . self::SIN_ISV . ') AS venta, SUM(l.costo) AS costo
            FROM venta_lineas l JOIN ventas v ON v.id = l.venta_id WHERE v.estado = \'EMITIDA\' AND l.costo > 0 AND ', 'v', $tiendaId, $desde, $hasta, 'GROUP BY l.tipo, l.producto_id, l.combo_id');
        $r = array_map(fn ($f) => ['nombre' => $f['nombre'], 'unidades' => (int) $f['unidades'], 'venta' => (float) $f['venta'], 'costo' => (int) $f['costo'],
            'pct' => $f['venta'] > 0 ? round($f['costo'] / $f['venta'] * 100, 1) : 100.0, 'queda' => $f['venta'] - $f['costo']], $filas);
        usort($r, fn ($a, $b) => $b['pct'] <=> $a['pct']);
        return $r;
    }

    /** Lo vendido que no entra en el costo porque le falta una receta o el costo de un ingrediente. */
    public function sinCosto(?int $tiendaId, string $desde, string $hasta): array
    {
        return $this->consulta('SELECT MAX(l.descripcion) AS nombre, l.tipo, l.producto_id, SUM(l.cantidad) AS unidades FROM venta_lineas l JOIN ventas v ON v.id = l.venta_id
            WHERE v.estado = \'EMITIDA\' AND l.costo IS NULL AND ', 'v', $tiendaId, $desde, $hasta, 'GROUP BY l.tipo, l.producto_id, l.combo_id ORDER BY unidades DESC');
    }

    /**
     * Material botado. Los ingredientes de un mismo plato se juntan en un renglón ("2 × Alitas BBQ: Devuelto").
     * @return list<array{que:string,motivo:string,costo:float,fecha:string}> lo más caro primero
     */
    public function merma(?int $tiendaId, string $desde, string $hasta): array
    {
        $movs = $this->consulta("SELECT m.tienda_id, m.producto_id, m.referencia, m.motivo, m.cantidad, m.costo_unitario, m.fecha, p.nombre, p.unidad_ver
            FROM inventario_movimientos m JOIN productos p ON p.id = m.producto_id WHERE m.tipo = 'MERMA' AND ", 'm', $tiendaId, $desde, $hasta, 'ORDER BY m.tienda_id, m.id');
        $r = [];
        $i = -1;
        $grupo = '';
        $vistos = [];
        foreach ($movs as $m) {
            $costo = -$m['cantidad'] * (float) $m['costo_unitario'];
            $clave = "{$m['tienda_id']}|{$m['referencia']}|{$m['motivo']}";
            if ($m['referencia'] !== 'MANUAL' && $clave === $grupo && !isset($vistos[$m['producto_id']])) {
                $r[$i]['costo'] += $costo;
            } else {
                $vistos = [];
                // "2 × Alitas BBQ: Devuelto" → qué y por qué
                [$que, $motivo] = $m['referencia'] === 'MANUAL' ? [Unidades::fmt(-$m['cantidad'], $m['unidad_ver']) . ' ' . $m['nombre'], $m['motivo']] : self::partir((string) $m['motivo'], (string) $m['referencia']);
                $r[++$i] = ['que' => $que, 'motivo' => (string) $motivo, 'costo' => $costo, 'fecha' => $m['fecha']];
            }
            $grupo = $clave;
            $vistos[$m['producto_id']] = true;
        }
        usort($r, fn ($a, $b) => $b['costo'] <=> $a['costo']);
        return $r;
    }

    /** Una cuenta cancelada completa no nombra un plato: se identifica por su número. */
    private static function partir(string $motivo, string $ref): array
    {
        $x = mb_strpos($motivo, ': ');
        return $x === false ? [str_replace('CUENTA', 'Cuenta', $ref) . ' completa', $motivo] : [mb_substr($motivo, 0, $x), mb_substr($motivo, $x + 2)];
    }

    /** Diferencia neta de los conteos físicos por artículo, lo que más faltó primero. @return list<array{nombre:string,unidad_ver:string,cantidad:float,costo:float}> */
    public function conteos(?int $tiendaId, string $desde, string $hasta): array
    {
        $filas = $this->consulta("SELECT p.nombre, p.unidad_ver, SUM(m.cantidad) AS cantidad, SUM(m.cantidad * COALESCE(m.costo_unitario, 0)) AS costo
            FROM inventario_movimientos m JOIN productos p ON p.id = m.producto_id WHERE m.tipo = 'AJUSTE' AND m.referencia LIKE 'CONTEO%' AND ", 'm', $tiendaId, $desde, $hasta, 'GROUP BY p.id, p.nombre, p.unidad_ver ORDER BY costo');
        return array_map(fn ($f) => ['cantidad' => (float) $f['cantidad'], 'costo' => (float) $f['costo']] + $f, $filas);
    }

    private function consulta(string $sql, string $t, ?int $tiendaId, string $desde, string $hasta, string $fin): array
    {
        $st = $this->db->prepare("$sql $t.fecha >= ? AND $t.fecha < DATE_ADD(?, INTERVAL 1 DAY)" . ($tiendaId ? " AND $t.tienda_id = ?" : '') . " $fin");
        $st->execute(array_merge([$desde, $hasta], $tiendaId ? [$tiendaId] : []));
        return $st->fetchAll();
    }
}
