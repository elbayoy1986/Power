<?php
// Configuración: una tarjeta por sección con su estado y, arriba, lo que falta para operar.
use App\Catalogo\CatalogoRepository;
use App\Support\Auth;
use App\Usuarios\UsuariosService;

$tiendaId = Auth::tiendaId();
$esAdmin = $usuario['rol'] === 'ADMIN';
$uno = fn (string $sql, array $p = []) => (function () use ($db, $sql, $p) { $st = $db->prepare($sql); $st->execute($p); return $st->fetchColumn(); })();
$tienda = $uno('SELECT nombre FROM tiendas WHERE id = ?', [$tiendaId]);

$productos = (int) $uno('SELECT COUNT(*) FROM productos WHERE activo = 1');
$categorias = (int) $uno('SELECT COUNT(*) FROM categorias');
$combos = (int) $uno('SELECT COUNT(*) FROM combos WHERE activo = 1');
$promosHoy = count((new CatalogoRepository($db))->promocionesVigentes($tiendaId, new DateTimeImmutable()));
$promosActivas = (int) $uno('SELECT COUNT(*) FROM promociones WHERE activa = 1');
$descuentos = (int) $uno('SELECT COUNT(*) FROM descuentos_legales WHERE activo = 1');
$zonas = (int) $uno('SELECT COUNT(*) FROM zonas WHERE tienda_id = ? AND activa = 1', [$tiendaId]);
$mesas = (int) $uno('SELECT COUNT(*) FROM mesas m JOIN zonas z ON z.id = m.zona_id WHERE m.tienda_id = ? AND m.activa = 1 AND z.activa = 1', [$tiendaId]);
$estaciones = (int) $uno('SELECT COUNT(*) FROM estaciones WHERE activa = 1');
$personal = array_filter((new UsuariosService($db))->listar($usuario), fn ($u) => $u['activo']);
$meseros = count(array_filter($personal, fn ($u) => $u['rol'] === 'MESERO' && (int) $u['tienda_id'] === $tiendaId));

// Tiendas que hoy no pueden facturar: sin CAI activo, vencido o agotado
$sinCai = $db->query(
    "SELECT t.id, t.nombre FROM tiendas t WHERE t.activa = 1 AND NOT EXISTS (
        SELECT 1 FROM cai c WHERE c.tienda_id = t.id AND c.activo = 1 AND c.fecha_limite >= CURDATE() AND c.correlativo_actual < c.rango_final)
     ORDER BY t.id"
)->fetchAll();
$cfg = $GLOBALS['config'];
$st = $db->prepare('SELECT * FROM v_estado_cai WHERE dias_restantes >= 0 AND (dias_restantes <= ? OR disponibles <= ?)');
$st->execute([$cfg['cai_alerta_dias'], $cfg['cai_alerta_facturas']]);
$caiPorVencer = $st->fetchAll();
$caiVigentes = (int) $uno('SELECT COUNT(*) FROM cai WHERE activo = 1 AND fecha_limite >= CURDATE() AND correlativo_actual < rango_final');

$pendientes = [];
foreach ($sinCai as $t) {
    $pendientes[] = ['bi-receipt', '<b>' . e($t['nombre']) . "</b> no puede facturar: no tiene un CAI activo y vigente.", $esAdmin ? 'cai' : null,
        $esAdmin ? 'Activar o registrar CAI' : 'Pida al administrador que registre o active el CAI'];
}
foreach ($caiPorVencer as $c) {
    $pendientes[] = ['bi-hourglass-split', sprintf('El CAI de <b>%s</b> (PE %s) vence en %d días o le quedan %s números.', e($c['tienda']), e($c['punto_emision']), $c['dias_restantes'], number_format((float) $c['disponibles'])),
        $esAdmin ? 'cai' : null, 'Solicitar CAI nuevo a la SAR'];
}
if ($estaciones === 0) {
    $pendientes[] = ['bi-fire', 'No hay estaciones de cocina activas: los pedidos no salen a cocina.', 'salon_config', 'Crear estación'];
}
if ($mesas > 0 && $meseros === 0) {
    $pendientes[] = ['bi-person-badge', '<b>' . e($tienda) . "</b> tiene $mesas mesas pero ningún mesero.", 'personal', 'Agregar meseros'];
}
if ($promosHoy === 0 && $promosActivas > 0) {
    $pendientes[] = ['bi-percent', 'Hay promociones activas pero ninguna aplica hoy (revise fechas, días u horario).', 'promociones', 'Revisar promociones'];
}

$secciones = [
    ['productos', 'Productos', 'bi-tag-fill', 'rojo', 'Catálogo, precios con ISV, carga desde Excel y estación de cocina.', "$productos activos · $categorias categorías", true],
    ['combos', 'Combos', 'bi-collection-fill', 'naranja', 'Combos con grupos de opciones y recargos.', "$combos activos", true],
    ['promociones', 'Promociones', 'bi-percent', 'morado', 'Mix & match, 2x1, porcentajes y “compra X lleva Y”.', "$promosHoy vigentes hoy de $promosActivas activas", true],
    ['descuentos', 'Descuentos de ley', 'bi-person-check-fill', 'azul', 'Tercera y cuarta edad, discapacidad: porcentajes y topes.', "$descuentos activos", $esAdmin],
    ['salon_config', 'Salón y cocina', 'bi-shop', 'verde', "Zonas y mesas de $tienda, estaciones de cocina y rutas por categoría.",
        $mesas ? "$zonas zonas · $mesas mesas · $estaciones estaciones" : "Solo mostrador · $estaciones estaciones", true],
    ...(\App\Mesas\MenuQrService::nivel() > 0 ? [['menu_qr', 'Menú QR', 'bi-qr-code', 'rojo',
        'Códigos QR de las mesas para que el cliente vea el menú' . (\App\Mesas\MenuQrService::nivel() === 2 ? ', pida y llame al mesero.' : '.'),
        \App\Mesas\MenuQrService::nivel() === 2 ? 'Menú y pedidos' : 'Solo menú', true]] : []),
    ['personal', 'Personal', 'bi-people-fill', 'turquesa', 'Usuarios, roles y contraseñas de cajeros, meseros y cocina.', count($personal) . ' usuarios activos', true],
    ['cai', 'Facturación CAI', 'bi-receipt', 'gris', 'Rangos autorizados por la SAR por tienda y punto de emisión.',
        $sinCai ? count($sinCai) . ' tienda(s) sin CAI vigente' : "$caiVigentes vigentes", $esAdmin],
];

require __DIR__ . '/_layout.php';
layout_inicio('Configuración', 'configuracion', $db);
?>
<div class="fila-entre">
  <h1><i class="bi bi-gear-fill tenue"></i> Configuración</h1>
  <span class="tenue chico">Lo que se configura aquí aplica a <?= $usuario['tienda_id'] === null ? 'todas las tiendas; mesas y zonas, a la tienda elegida en el menú' : e($tienda) ?>.</span>
</div>

<?php if ($pendientes): ?>
  <section class="tarjeta pendientes">
    <h2><i class="bi bi-exclamation-triangle-fill"></i> Pendientes para operar</h2>
    <ul>
      <?php foreach ($pendientes as [$icono, $texto, $destino, $accion]): ?>
        <li><i class="bi <?= $icono ?>"></i><span><?= $texto ?></span>
          <?php if ($destino): ?><a class="btn" href="index.php?p=<?= $destino ?>"><?= e($accion) ?> <i class="bi bi-arrow-right"></i></a>
          <?php else: ?><small class="tenue"><?= e($accion) ?></small><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php else: ?>
  <p class="aviso ok-aviso"><i class="bi bi-check-circle-fill"></i> Todo listo para vender: hay CAI vigente en cada tienda y la cocina recibe pedidos.</p>
<?php endif; ?>

<div class="secciones">
  <?php foreach ($secciones as [$pagina, $titulo, $icono, $color, $desc, $estado, $visible]): if (!$visible) {
      continue;
  } ?>
    <a class="seccion" href="index.php?p=<?= $pagina ?>">
      <span class="seccion-icono <?= $color ?>"><i class="bi <?= $icono ?>"></i></span>
      <span class="seccion-texto"><b><?= e($titulo) ?></b><small><?= e($desc) ?></small>
        <span class="seccion-estado"><?= e($estado) ?></span></span>
      <i class="bi bi-chevron-right seccion-ir"></i>
    </a>
  <?php endforeach; ?>
</div>
<?php layout_fin(); ?>
