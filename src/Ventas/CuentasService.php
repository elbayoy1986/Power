<?php
declare(strict_types=1);

namespace App\Ventas;

use App\Inventario\RecetasService;
use DateTimeImmutable;
use DomainException;
use PDO;
use Throwable;

/**
 * Mesas y cuentas en espera: se pide en varias rondas y se factura al final.
 *
 *  - Una mesa puede tener varias cuentas abiertas a la vez (cada quien paga lo suyo).
 *  - Cada línea guarda el precio del momento en que se pidió y conserva las promociones de esa hora,
 *    aunque se pague después.
 *  - Lo que se quita de una cuenta guardada exige motivo y queda registrado. Si ya se había preparado,
 *    su material sale del inventario como merma.
 *  - Una cuenta solo se cobra completa: para cobrar una parte, primero se divide.
 */
final class CuentasService
{
    private RecetasService $recetas;

    public function __construct(private PDO $db, private CarritoService $carrito, ?RecetasService $recetas = null)
    {
        $this->recetas = $recetas ?? new RecetasService($db);
    }

    // ---------- Consulta ----------

    /** Mesas activas de la tienda con sus cuentas abiertas; las cuentas sin mesa van en 'sin_mesa'. */
    public function tablero(int $tiendaId): array
    {
        $st = $this->db->prepare('SELECT * FROM mesas WHERE tienda_id = ? ORDER BY orden, nombre');
        $st->execute([$tiendaId]);
        $mesas = array_map(fn ($m) => $m + ['cuentas' => []], array_column($st->fetchAll(), null, 'id'));

        $st = $this->db->prepare(
            "SELECT c.*, m.nombre AS mesa, u.nombre AS abrio FROM cuentas c JOIN usuarios u ON u.id = c.usuario_id
             LEFT JOIN mesas m ON m.id = c.mesa_id WHERE c.tienda_id = ? AND c.estado = 'ABIERTA' ORDER BY c.abierta_en, c.id"
        );
        $st->execute([$tiendaId]);
        $sinMesa = [];
        foreach ($st->fetchAll() as $c) {
            $lineas = $this->lineas((int) $c['id']);
            $c['articulos'] = array_sum(array_column($lineas, 'cantidad'));
            $c['total'] = $this->total($tiendaId, $lineas);
            $c['titulo'] = self::titulo($c);
            if ($c['mesa_id'] === null) {
                $sinMesa[] = $c;
            } else {
                $mesas[$c['mesa_id']]['cuentas'][] = $c;
            }
        }
        // Una mesa desactivada solo se muestra si todavía tiene cuentas por cobrar
        return ['mesas' => array_values(array_filter($mesas, fn ($m) => $m['activa'] || $m['cuentas'])), 'sin_mesa' => $sinMesa];
    }

    /** Cuenta con sus líneas, o null si no existe o es de otra tienda. */
    public function obtener(int $cuentaId, int $tiendaId): ?array
    {
        $st = $this->db->prepare(
            'SELECT c.*, m.nombre AS mesa, u.nombre AS abrio FROM cuentas c JOIN usuarios u ON u.id = c.usuario_id
             LEFT JOIN mesas m ON m.id = c.mesa_id WHERE c.id = ? AND c.tienda_id = ?'
        );
        $st->execute([$cuentaId, $tiendaId]);
        $c = $st->fetch();
        return $c ? $c + ['titulo' => self::titulo($c), 'lineas' => $this->lineas($cuentaId)] : null;
    }

    /** Líneas vigentes de la cuenta (id => línea) en el formato de CarritoService. */
    public function lineas(int $cuentaId): array
    {
        $st = $this->db->prepare('SELECT * FROM cuenta_lineas WHERE cuenta_id = ? AND cantidad > 0 ORDER BY id');
        $st->execute([$cuentaId]);
        $lineas = [];
        foreach ($st->fetchAll() as $l) {
            $lineas[(int) $l['id']] = [
                'cuenta_linea_id' => (int) $l['id'], 'tipo' => $l['tipo'], 'ref_id' => (int) $l['ref_id'],
                'categoria_id' => (int) $l['categoria_id'], 'descripcion' => $l['descripcion'], 'cantidad' => (int) $l['cantidad'],
                'precio_unitario' => (int) $l['precio_unitario'], 'tipo_impuesto' => $l['tipo_impuesto'],
                'opciones' => $l['opciones'] ? json_decode($l['opciones'], true) : [], 'pedida_en' => $l['pedida_en'],
            ];
        }
        return $lineas;
    }

    /** Cotización de lo guardado en la cuenta (para la pre-cuenta y los totales de las mesas). */
    public function cotizar(int $tiendaId, array $lineas): array
    {
        return $this->carrito->cotizar($tiendaId, array_map(fn ($id) => ['cuenta_linea_id' => $id], array_keys($lineas)), null, null, $lineas);
    }

    private function total(int $tiendaId, array $lineas): int
    {
        return $lineas ? $this->cotizar($tiendaId, $lineas)['resumen']['total'] : 0;
    }

    public static function titulo(array $c): string
    {
        return implode(' · ', array_filter([$c['mesa'] ?? null, $c['nombre'] ?? null])) ?: 'En espera #' . ($c['id'] ?? '');
    }

    // ---------- Pedir ----------

    /**
     * Guarda artículos nuevos en una cuenta. Abre la cuenta si no viene cuenta_id.
     * $d: cuenta_id | mesa_id (null = sin mesa) + nombre; otra = true permite una segunda cuenta en la mesa;
     *     items = mismos items de CarritoService (solo los nuevos).
     */
    public function guardar(int $tiendaId, int $usuarioId, array $d, ?DateTimeImmutable $ahora = null): int
    {
        $items = array_values(array_filter($d['items'] ?? [], fn ($i) => !isset($i['cuenta_linea_id'])));
        if (!$items) {
            throw new DomainException('No hay artículos nuevos que guardar.');
        }
        $lineas = $this->carrito->construirLineas($tiendaId, $items);
        $ahora ??= new DateTimeImmutable();

        return $this->enTransaccion(function () use ($tiendaId, $usuarioId, $d, $lineas, $ahora): int {
            if (!empty($d['cuenta_id'])) {
                $cuentaId = (int) $this->bloquear((int) $d['cuenta_id'], $tiendaId)['id'];
                $this->db->prepare('UPDATE cuentas SET pidio_en = NULL WHERE id = ?')->execute([$cuentaId]); // pidió algo más: ya no espera pagar
            } else {
                $mesaId = !empty($d['mesa_id']) ? $this->bloquearMesa((int) $d['mesa_id'], $tiendaId, !empty($d['otra'])) : null;
                $cuentaId = $this->crear($tiendaId, $mesaId, (string) ($d['nombre'] ?? ''), $usuarioId);
            }
            $st = $this->db->prepare(
                'INSERT INTO cuenta_lineas (cuenta_id, tipo, ref_id, categoria_id, descripcion, cantidad, precio_unitario, tipo_impuesto, opciones, usuario_id, pedida_en)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)'
            );
            foreach ($lineas as $l) {
                $st->execute([$cuentaId, $l['tipo'], $l['ref_id'], $l['categoria_id'], $l['descripcion'], $l['cantidad'], $l['precio_unitario'],
                    $l['tipo_impuesto'], $l['opciones'] ? json_encode($l['opciones'], JSON_UNESCAPED_UNICODE) : null, $usuarioId, $ahora->format('Y-m-d H:i:s')]);
            }
            return $cuentaId;
        });
    }

    /**
     * Quita unidades de una línea ya guardada. Exige motivo y deja registro.
     * $preparado = ya se cocinó o se sirvió: el material sale como merma.
     */
    public function retirar(int $cuentaId, int $tiendaId, int $lineaId, int $cantidad, string $motivo, int $usuarioId, bool $preparado = false): void
    {
        $motivo = self::motivo($motivo);
        $this->enTransaccion(function () use ($cuentaId, $tiendaId, $lineaId, $cantidad, $motivo, $usuarioId, $preparado): void {
            $this->bloquear($cuentaId, $tiendaId);
            $l = $this->lineas($cuentaId)[$lineaId] ?? throw new DomainException('Ese artículo ya no está en la cuenta.');
            if ($cantidad < 1 || $cantidad > $l['cantidad']) {
                throw new DomainException("Indique cuántas unidades quitar (de 1 a {$l['cantidad']}).");
            }
            $this->db->prepare('UPDATE cuenta_lineas SET cantidad = cantidad - ? WHERE id = ?')->execute([$cantidad, $lineaId]);
            $this->registrarRetiros($cuentaId, $tiendaId, [['cantidad' => $cantidad] + $l], $motivo, $usuarioId, $preparado);
            if (!$this->lineas($cuentaId)) {
                $this->cerrar($cuentaId, 'CANCELADA', $usuarioId, null, $motivo); // quedó vacía: se libera la mesa
            }
        });
    }

    /** Cancela la cuenta completa (el cliente se fue sin consumir). Todo lo que tenía queda en el registro de retiros. */
    public function cancelar(int $cuentaId, int $tiendaId, string $motivo, int $usuarioId, bool $preparado = false): void
    {
        $motivo = self::motivo($motivo);
        $this->enTransaccion(function () use ($cuentaId, $tiendaId, $motivo, $usuarioId, $preparado): void {
            $this->bloquear($cuentaId, $tiendaId);
            $this->registrarRetiros($cuentaId, $tiendaId, $this->lineas($cuentaId), $motivo, $usuarioId, $preparado);
            $this->db->prepare('UPDATE cuenta_lineas SET cantidad = 0 WHERE cuenta_id = ?')->execute([$cuentaId]);
            $this->cerrar($cuentaId, 'CANCELADA', $usuarioId, null, $motivo);
        });
    }

    // ---------- Mover, dividir y unir ----------

    /** Cambia la cuenta de mesa. $mesaId null la deja en espera sin mesa (entonces necesita nombre). */
    public function mover(int $cuentaId, int $tiendaId, ?int $mesaId, string $nombre = ''): void
    {
        $this->enTransaccion(function () use ($cuentaId, $tiendaId, $mesaId, $nombre): void {
            $c = $this->bloquear($cuentaId, $tiendaId);
            $nombre = self::nombre($nombre) ?? $c['nombre'];
            if ($mesaId !== null) {
                $this->bloquearMesa($mesaId, $tiendaId, true);
            } elseif ($nombre === null) {
                throw new DomainException('Escriba el nombre del cliente para dejar la cuenta sin mesa.');
            }
            $this->db->prepare('UPDATE cuentas SET mesa_id = ?, nombre = ? WHERE id = ?')->execute([$mesaId, $nombre, $cuentaId]);
        });
    }

    /**
     * Divide la cuenta: pasa las unidades indicadas a otra cuenta, nueva (en la misma mesa) o existente.
     * Si pasa todo a una cuenta existente, las dos quedan unidas.
     * @param array<int|string,int|string> $cantidades  id de línea => unidades que se van
     * @return int id de la cuenta que recibió los artículos
     */
    public function dividir(int $cuentaId, int $tiendaId, array $cantidades, ?int $destinoId, string $nombre, int $usuarioId): int
    {
        return $this->enTransaccion(function () use ($cuentaId, $tiendaId, $cantidades, $destinoId, $nombre, $usuarioId): int {
            if ($destinoId === $cuentaId) {
                throw new DomainException('Elija una cuenta distinta.');
            }
            // Bloquear siempre primero la de menor id evita interbloqueos entre divisiones cruzadas
            $origen = $destinoId !== null && $destinoId < $cuentaId
                ? [$this->bloquear($destinoId, $tiendaId), $this->bloquear($cuentaId, $tiendaId)][1]
                : $this->bloquear($cuentaId, $tiendaId);
            if ($destinoId !== null && $destinoId > $cuentaId) {
                $this->bloquear($destinoId, $tiendaId);
            }
            $lineas = $this->lineas($cuentaId);
            $mover = [];
            foreach ($cantidades as $id => $q) {
                $q = (int) $q;
                if ($q === 0) {
                    continue;
                }
                $l = $lineas[(int) $id] ?? throw new DomainException('La cuenta cambió en otro equipo. Vuelva a abrirla desde Mesas.');
                if ($q < 0 || $q > $l['cantidad']) {
                    throw new DomainException("\"{$l['descripcion']}\": puede separar de 1 a {$l['cantidad']}.");
                }
                $mover[(int) $id] = $q;
            }
            if (!$mover) {
                throw new DomainException('Elija qué artículos van en la otra cuenta.');
            }
            $quedan = array_sum(array_column($lineas, 'cantidad')) - array_sum($mover);
            if ($destinoId === null) {
                if ($quedan === 0) {
                    throw new DomainException('Deje al menos un artículo en esta cuenta: para cobrar todo no hace falta dividirla.');
                }
                $destinoId = $this->crear($tiendaId, $origen['mesa_id'] !== null ? (int) $origen['mesa_id'] : null,
                    self::nombre($nombre) ?? $this->siguienteNombre($origen), $usuarioId);
                if ($origen['pidio_en'] ?? null) { // pidieron la cuenta y pagan por separado: todos siguen esperando
                    $this->db->prepare('UPDATE cuentas SET pidio_en = ? WHERE id = ?')->execute([$origen['pidio_en'], $destinoId]);
                }
            }
            foreach ($mover as $id => $q) {
                if ($q === $lineas[$id]['cantidad']) {
                    $this->db->prepare('UPDATE cuenta_lineas SET cuenta_id = ? WHERE id = ?')->execute([$destinoId, $id]);
                } else {
                    $this->db->prepare('UPDATE cuenta_lineas SET cantidad = cantidad - ? WHERE id = ?')->execute([$q, $id]);
                    $this->db->prepare(
                        'INSERT INTO cuenta_lineas (cuenta_id, tipo, ref_id, categoria_id, descripcion, cantidad, precio_unitario, tipo_impuesto, opciones, usuario_id, pedida_en)
                         SELECT ?, tipo, ref_id, categoria_id, descripcion, ?, precio_unitario, tipo_impuesto, opciones, usuario_id, pedida_en FROM cuenta_lineas WHERE id = ?'
                    )->execute([$destinoId, $q, $id]);
                }
            }
            if ($quedan === 0) {
                $this->cerrar($cuentaId, 'CANCELADA', $usuarioId, null, "Unida a la cuenta #$destinoId");
            }
            return $destinoId;
        });
    }

    /** Marca (o quita la marca de) que el cliente pidió la cuenta: la mesa se ve distinta hasta que pague o pida algo más. */
    public function pidioCuenta(int $cuentaId, int $tiendaId, bool $pidio, ?DateTimeImmutable $ahora = null): void
    {
        $this->enTransaccion(function () use ($cuentaId, $tiendaId, $pidio, $ahora): void {
            $this->bloquear($cuentaId, $tiendaId);
            $this->db->prepare('UPDATE cuentas SET pidio_en = ? WHERE id = ?')
                ->execute([$pidio ? ($ahora ?? new DateTimeImmutable())->format('Y-m-d H:i:s') : null, $cuentaId]);
        });
    }

    // ---------- Cobrar (dentro de la transacción de FacturacionService) ----------

    /** Líneas de una cuenta por cobrar; se detiene si no existe, ya se cobró o se canceló. */
    public function porCobrar(int $cuentaId, int $tiendaId): array
    {
        self::exigirAbierta($this->obtener($cuentaId, $tiendaId));
        return $this->lineas($cuentaId);
    }

    /**
     * Bloquea la cuenta y comprueba que lo que se va a facturar es exactamente lo que tiene:
     * si alguien agregó, quitó o dividió algo mientras se cobraba, se detiene.
     * @param array<int,array> $cobradas líneas (id => línea) con que se calculó la factura
     */
    public function verificarCobro(int $cuentaId, int $tiendaId, array $cobradas): void
    {
        $this->bloquear($cuentaId, $tiendaId);
        $cantidades = fn (array $ls) => array_map(fn ($l) => $l['cantidad'], $ls);
        if ($cantidades($this->lineas($cuentaId)) !== $cantidades($cobradas)) {
            throw new DomainException('La cuenta cambió en otro equipo. Vuelva a abrirla desde Mesas y revise el total antes de cobrar.');
        }
    }

    public function marcarCobrada(int $cuentaId, int $ventaId, int $usuarioId): void
    {
        $this->cerrar($cuentaId, 'COBRADA', $usuarioId, $ventaId, null);
    }

    // ---------- Administración de mesas ----------

    /** Agrega $cuantas mesas numeradas ("Mesa 11", "Mesa 12"…) continuando la numeración de ese prefijo. */
    public function agregarMesas(int $tiendaId, string $prefijo, string $zona, int $cuantas): int
    {
        $prefijo = trim($prefijo);
        $zona = trim($zona) ?: 'Salón';
        if ($prefijo === '' || mb_strlen($prefijo) > 30 || mb_strlen($zona) > 40) {
            throw new DomainException('Escriba cómo se llaman las mesas (por ejemplo: Mesa, Barra, VIP).');
        }
        if ($cuantas < 1 || $cuantas > 100) {
            throw new DomainException('Puede agregar de 1 a 100 mesas a la vez.');
        }
        $st = $this->db->prepare('SELECT nombre, orden FROM mesas WHERE tienda_id = ?');
        $st->execute([$tiendaId]);
        $numero = $orden = 0;
        foreach ($st->fetchAll() as $m) {
            $orden = max($orden, (int) $m['orden']);
            if (preg_match('/^' . preg_quote($prefijo, '/') . ' (\d+)$/iu', $m['nombre'], $x)) {
                $numero = max($numero, (int) $x[1]);
            }
        }
        $st = $this->db->prepare('INSERT INTO mesas (tienda_id, nombre, zona, orden) VALUES (?,?,?,?)');
        for ($i = 1; $i <= $cuantas; $i++) {
            $st->execute([$tiendaId, $prefijo . ' ' . ($numero + $i), $zona, $orden + $i]);
        }
        return $cuantas;
    }

    public function editarMesa(int $mesaId, int $tiendaId, string $nombre, string $zona, int $orden): void
    {
        $nombre = trim($nombre);
        if ($nombre === '' || mb_strlen($nombre) > 40 || mb_strlen(trim($zona)) > 40) {
            throw new DomainException('Escriba el nombre de la mesa (máx. 40 caracteres).');
        }
        $st = $this->db->prepare('SELECT 1 FROM mesas WHERE tienda_id = ? AND nombre = ? AND id <> ?');
        $st->execute([$tiendaId, $nombre, $mesaId]);
        if ($st->fetchColumn()) {
            throw new DomainException("Ya existe una mesa llamada \"$nombre\".");
        }
        $this->db->prepare('UPDATE mesas SET nombre = ?, zona = ?, orden = ? WHERE id = ? AND tienda_id = ?')
            ->execute([$nombre, trim($zona) ?: 'Salón', $orden, $mesaId, $tiendaId]);
    }

    public function alternarMesa(int $mesaId, int $tiendaId): void
    {
        $st = $this->db->prepare("SELECT m.activa, (SELECT COUNT(*) FROM cuentas c WHERE c.mesa_id = m.id AND c.estado = 'ABIERTA') AS abiertas
                                  FROM mesas m WHERE m.id = ? AND m.tienda_id = ?");
        $st->execute([$mesaId, $tiendaId]);
        $m = $st->fetch() ?: throw new DomainException('Mesa no encontrada.');
        if ($m['activa'] && $m['abiertas'] > 0) {
            throw new DomainException('La mesa tiene una cuenta abierta: cóbrela o muévala antes de desactivarla.');
        }
        $this->db->prepare('UPDATE mesas SET activa = 1 - activa WHERE id = ?')->execute([$mesaId]);
    }

    public function abiertas(int $tiendaId): int
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM cuentas WHERE tienda_id = ? AND estado = 'ABIERTA'");
        $st->execute([$tiendaId]);
        return (int) $st->fetchColumn();
    }

    // ---------- Internos ----------

    private function crear(int $tiendaId, ?int $mesaId, string $nombre, int $usuarioId): int
    {
        $nombre = self::nombre($nombre);
        if ($mesaId === null && $nombre === null) {
            throw new DomainException('Escriba el nombre del cliente o una referencia para dejar la venta en espera sin mesa.');
        }
        $this->db->prepare('INSERT INTO cuentas (tienda_id, mesa_id, nombre, usuario_id) VALUES (?,?,?,?)')->execute([$tiendaId, $mesaId, $nombre, $usuarioId]);
        return (int) $this->db->lastInsertId();
    }

    /** Nombre automático al dividir: "Cuenta 2", "Cuenta 3"… */
    private function siguienteNombre(array $origen): string
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM cuentas WHERE estado = 'ABIERTA' AND tienda_id = ? AND mesa_id <=> ?");
        $st->execute([$origen['tienda_id'], $origen['mesa_id']]);
        return $origen['mesa_id'] !== null ? 'Cuenta ' . ((int) $st->fetchColumn() + 1) : mb_substr((string) $origen['nombre'], 0, 50) . ' (2)';
    }

    private function bloquear(int $cuentaId, int $tiendaId): array
    {
        $st = $this->db->prepare('SELECT * FROM cuentas WHERE id = ? AND tienda_id = ? FOR UPDATE');
        $st->execute([$cuentaId, $tiendaId]);
        return self::exigirAbierta($st->fetch() ?: null);
    }

    private static function exigirAbierta(?array $c): array
    {
        if (!$c) {
            throw new DomainException('Cuenta no encontrada en esta sucursal.');
        }
        if ($c['estado'] !== 'ABIERTA') {
            throw new DomainException($c['estado'] === 'COBRADA' ? 'Esa cuenta ya se cobró.' : 'Esa cuenta ya se canceló.');
        }
        return $c;
    }

    /** Bloquea la mesa para que dos meseros no abran a la vez dos cuentas en la misma mesa sin querer. */
    private function bloquearMesa(int $mesaId, int $tiendaId, bool $permitirOtra): int
    {
        $st = $this->db->prepare('SELECT nombre, activa FROM mesas WHERE id = ? AND tienda_id = ? FOR UPDATE');
        $st->execute([$mesaId, $tiendaId]);
        $m = $st->fetch();
        if (!$m || !$m['activa']) {
            throw new DomainException('Esa mesa no existe o está desactivada.');
        }
        if (!$permitirOtra) {
            $st = $this->db->prepare("SELECT u.nombre FROM cuentas c JOIN usuarios u ON u.id = c.usuario_id WHERE c.mesa_id = ? AND c.estado = 'ABIERTA' LIMIT 1");
            $st->execute([$mesaId]);
            if ($abrio = $st->fetchColumn()) {
                throw new DomainException("{$m['nombre']} ya tiene una cuenta abierta por $abrio. Ábrala desde Mesas para agregarle, o use \"Otra cuenta\".");
            }
        }
        return $mesaId;
    }

    /** Deja constancia de lo quitado y, si ya estaba preparado, saca su material como merma (una sola vez por artículo). */
    private function registrarRetiros(int $cuentaId, int $tiendaId, array $lineas, string $motivo, int $usuarioId, bool $preparado): void
    {
        $st = $this->db->prepare('INSERT INTO cuenta_retiros (cuenta_id, descripcion, cantidad, monto, motivo, preparado, costo, usuario_id) VALUES (?,?,?,?,?,?,?,?)');
        $botado = [];
        foreach ($lineas as $l) {
            $costo = null;
            if ($preparado) {
                [$gasto, $costo] = $this->recetas->gasto($tiendaId, self::partes($l), $l['cantidad']);
                foreach ($gasto as $articulo => $n) {
                    $botado[$articulo] = ($botado[$articulo] ?? 0) + $n;
                }
            }
            $st->execute([$cuentaId, $l['descripcion'], $l['cantidad'], $l['cantidad'] * $l['precio_unitario'], $motivo, (int) $preparado,
                $costo === null ? null : (int) round($costo), $usuarioId]);
        }
        if ($botado) {
            $que = count($lineas) === 1 ? reset($lineas)['descripcion'] . ': ' : '';
            $this->recetas->sacarMerma($tiendaId, $botado, "CUENTA #$cuentaId", $que . $motivo, $usuarioId);
        }
    }

    /** Productos de una línea: ella misma o las partes elegidas del combo. */
    private static function partes(array $l): array
    {
        return $l['tipo'] === 'COMBO' ? array_column($l['opciones'], 'producto_id') : [$l['ref_id']];
    }

    /** Material que se perdería al quitar unidades ya preparadas de una línea, para mostrarlo antes de confirmar. */
    public function material(int $cuentaId, int $tiendaId, ?int $lineaId, int $cantidad): array
    {
        $lineas = self::exigirAbierta($this->obtener($cuentaId, $tiendaId))['lineas'];
        if ($lineaId !== null) {
            $lineas = isset($lineas[$lineaId]) ? [['cantidad' => max(1, min($cantidad, $lineas[$lineaId]['cantidad']))] + $lineas[$lineaId]] : [];
        }
        $partes = [];
        foreach ($lineas as $l) {
            array_push($partes, ...array_merge(...array_fill(0, $l['cantidad'], self::partes($l))));
        }
        return $this->recetas->describir($tiendaId, $partes);
    }

    private function cerrar(int $cuentaId, string $estado, int $usuarioId, ?int $ventaId, ?string $motivo): void
    {
        $this->db->prepare('UPDATE cuentas SET estado = ?, cerrada_en = NOW(), cerrada_por = ?, venta_id = ?, motivo = ? WHERE id = ?')
            ->execute([$estado, $usuarioId, $ventaId, $motivo, $cuentaId]);
    }

    private static function nombre(string $n): ?string
    {
        return mb_substr(trim($n), 0, 60) ?: null;
    }

    private static function motivo(string $m): string
    {
        $m = trim($m);
        if (mb_strlen($m) < 4) {
            throw new DomainException('Escriba el motivo (por ejemplo: "cliente cambió de opinión").');
        }
        return mb_substr($m, 0, 150);
    }

    private function enTransaccion(callable $fn): mixed
    {
        $this->db->beginTransaction();
        try {
            $r = $fn();
            $this->db->commit();
            return $r;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
