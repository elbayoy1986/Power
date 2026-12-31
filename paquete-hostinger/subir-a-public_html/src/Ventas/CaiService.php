<?php
declare(strict_types=1);

namespace App\Ventas;

use DomainException;
use PDO;

/**
 * CAI de la SAR: registrar, activar y desactivar rangos de facturación.
 *
 * El número de factura es establecimiento-punto-tipo-correlativo y no se puede repetir, así que
 * dos CAI de la misma tienda, punto de emisión y tipo de documento nunca pueden tener rangos que
 * se crucen, aunque uno esté vencido o desactivado (sus números ya pueden estar usados).
 */
final class CaiService
{
    public const FORMATO = '/^[0-9A-F]{6}(-[0-9A-F]{6}){4}-[0-9A-F]{2}$/';

    public function __construct(private PDO $db)
    {
    }

    public function registrar(array $d): int
    {
        $cai = strtoupper(trim((string) ($d['cai'] ?? '')));
        $tienda = (int) ($d['tienda_id'] ?? 0);
        $punto = trim((string) ($d['punto_emision'] ?? ''));
        $tipo = '01';
        $ini = (int) ($d['rango_inicial'] ?? 0);
        $fin = (int) ($d['rango_final'] ?? 0);
        $limite = (string) ($d['fecha_limite'] ?? '');

        if (!preg_match(self::FORMATO, $cai)) {
            throw new DomainException('El CAI debe tener el formato XXXXXX-XXXXXX-XXXXXX-XXXXXX-XXXXXX-XX (números y letras de la A a la F).');
        }
        $st = $this->db->prepare('SELECT nombre FROM tiendas WHERE id = ? AND activa = 1');
        $st->execute([$tienda]);
        $nombreTienda = $st->fetchColumn() ?: throw new DomainException('Elija una tienda activa.');
        if (!preg_match('/^\d{3}$/', $punto)) {
            throw new DomainException('El punto de emisión son 3 dígitos, por ejemplo 001.');
        }
        if ($ini < 1 || $fin < $ini) {
            throw new DomainException('Rango inválido: "Desde" debe ser 1 o más y "Hasta" no puede ser menor que "Desde".');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $limite) || $limite < date('Y-m-d')) {
            throw new DomainException('La fecha límite de emisión es inválida o ya pasó.');
        }

        $st = $this->db->prepare('SELECT c.id, t.nombre AS tienda FROM cai c JOIN tiendas t ON t.id = c.tienda_id WHERE c.cai = ?');
        $st->execute([$cai]);
        if ($ya = $st->fetch()) {
            throw new DomainException("Ese CAI ya está registrado en {$ya['tienda']}. Si quiere volver a usarlo, búsquelo en la lista y use Activar"
                . ' (solo si no ha vencido); si la SAR le dio uno nuevo, el CAI y el rango son distintos.');
        }

        $st = $this->db->prepare(
            'SELECT cai, rango_inicial, rango_final, fecha_limite, activo FROM cai
             WHERE tienda_id = ? AND punto_emision = ? AND tipo_documento = ? AND rango_inicial <= ? AND rango_final >= ?
             ORDER BY rango_inicial LIMIT 1'
        );
        $st->execute([$tienda, $punto, $tipo, $fin, $ini]);
        if ($cruce = $st->fetch()) {
            throw new DomainException(sprintf(
                'El rango %s–%s se cruza con el CAI %s (%s–%s, %s) de %s, punto %s: los números de factura no se pueden repetir. El siguiente número libre es %s.',
                number_format($ini), number_format($fin), $cruce['cai'], number_format((int) $cruce['rango_inicial']), number_format((int) $cruce['rango_final']),
                $cruce['activo'] ? 'vence ' . $cruce['fecha_limite'] : 'desactivado', $nombreTienda, $punto,
                number_format($this->siguienteLibre($tienda, $punto, $tipo))
            ));
        }

        $this->db->prepare(
            'INSERT INTO cai (tienda_id, cai, punto_emision, tipo_documento, rango_inicial, rango_final, correlativo_actual, fecha_limite)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([$tienda, $cai, $punto, $tipo, $ini, $fin, $ini - 1, $limite]);
        return (int) $this->db->lastInsertId();
    }

    /** Vuelve a habilitar un CAI desactivado, si todavía sirve para facturar. */
    public function activar(int $id): void
    {
        $c = $this->obtener($id);
        if ($c['activo']) {
            return;
        }
        if ($c['fecha_limite'] < date('Y-m-d')) {
            throw new DomainException("Ese CAI venció el {$c['fecha_limite']}: ya no se puede usar. Registre el CAI nuevo que le autorizó la SAR.");
        }
        if ((int) $c['correlativo_actual'] >= (int) $c['rango_final']) {
            throw new DomainException('Ese CAI ya usó todos sus números. Registre el CAI nuevo que le autorizó la SAR.');
        }
        $this->db->prepare('UPDATE cai SET activo = 1 WHERE id = ?')->execute([$id]);
    }

    public function desactivar(int $id): void
    {
        $this->obtener($id);
        $this->db->prepare('UPDATE cai SET activo = 0 WHERE id = ?')->execute([$id]);
    }

    /** Primer número después del último rango registrado para esa tienda, punto y tipo. */
    public function siguienteLibre(int $tiendaId, string $punto, string $tipo = '01'): int
    {
        $st = $this->db->prepare('SELECT COALESCE(MAX(rango_final), 0) + 1 FROM cai WHERE tienda_id = ? AND punto_emision = ? AND tipo_documento = ?');
        $st->execute([$tiendaId, $punto, $tipo]);
        return (int) $st->fetchColumn();
    }

    private function obtener(int $id): array
    {
        $st = $this->db->prepare('SELECT * FROM cai WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch() ?: throw new DomainException('CAI no encontrado.');
    }
}
