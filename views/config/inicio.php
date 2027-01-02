<?php
// Resumen de Configuración: una tarjeta por sección con su estado actual.
use App\Support\Menu;
use App\Support\Parametros;

$em = $db->query('SELECT * FROM empresa WHERE id = 1')->fetch() ?: [];
$n = fn (string $sql) => (int) $db->query($sql)->fetchColumn();
$dias = Parametros::entero('cai_alerta_dias');
$nums = Parametros::entero('cai_alerta_facturas');

$alertas = (new App\Configuracion\CaiService($db))->alertas(0, $dias, $nums);
$sinCai = count(array_unique(array_column(array_filter($alertas, fn ($a) => $a['nivel'] === 'error'), 'tienda_id')));
$caiAlerta = count(array_filter($alertas, fn ($a) => $a['nivel'] === 'alerta'));
$sinUsuarios = $n('SELECT COUNT(*) FROM tiendas t WHERE t.activa = 1 AND NOT EXISTS (SELECT 1 FROM usuarios u WHERE u.tienda_id = t.id AND u.activo = 1)');

$pill = fn (string $texto, string $clase = '') => '<span class="pill ' . $clase . '">' . e($texto) . '</span>';
$estado = [
    'empresa' => $pill(($em['nombre_comercial'] ?? 'Sin configurar')) . $pill('RTN ' . ($em['rtn'] ?? '—')),
    'sucursales' => $pill($n('SELECT COUNT(*) FROM tiendas WHERE activa = 1') . ' activas', 'ok')
        . ($n('SELECT COUNT(*) FROM tiendas WHERE activa = 0') ? $pill($n('SELECT COUNT(*) FROM tiendas WHERE activa = 0') . ' inactivas') : ''),
    'cai' => ($sinCai ? $pill("$sinCai sucursal(es) con una caja sin CAI vigente", 'mal') : $pill('Todas las sucursales con CAI', 'ok'))
        . ($caiAlerta ? $pill("$caiAlerta por renovar", 'alerta') : ''),
    'usuarios' => $pill($n('SELECT COUNT(*) FROM usuarios WHERE activo = 1') . ' activos', 'ok')
        . ($sinUsuarios ? $pill("$sinUsuarios sucursal(es) sin usuarios", 'alerta') : ''),
    'descuentos' => $pill($n('SELECT COUNT(*) FROM descuentos_legales WHERE activo = 1') . ' beneficios activos', 'ok'),
    'categorias' => $pill($n('SELECT COUNT(*) FROM categorias') . ' categorías'),
    'proveedores' => $pill($n('SELECT COUNT(*) FROM proveedores WHERE activo = 1') . ' activos'),
    'parametros' => $pill("CAI: $dias días / $nums números") . $pill('Fondo L ' . Parametros::texto('fondo_caja_sugerido')),
];

layout_inicio('Configuración', 'configuracion', $db);
?>
<h1><i class="bi bi-gear-fill tenue" aria-hidden="true"></i> Configuración</h1>
<p class="tenue">Todo lo que se define una vez y aplica a la cadena completa. Solo los administradores entran aquí.</p>

<?php if ($sinCai || $caiAlerta || $sinUsuarios): ?>
  <section class="tarjeta pendientes" role="status">
    <h2><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> Pendientes para operar</h2>
    <ul>
      <?php if ($sinCai): ?><li><i class="bi bi-receipt" aria-hidden="true"></i><span><b><?= $sinCai ?> sucursal(es) tienen una caja que no puede facturar</b>: les falta un CAI vigente.</span>
        <a class="btn" href="index.php?p=configuracion&s=cai">Registrar CAI <i class="bi bi-arrow-right" aria-hidden="true"></i></a></li><?php endif; ?>
      <?php if ($caiAlerta): ?><li><i class="bi bi-hourglass-split" aria-hidden="true"></i><span><b><?= $caiAlerta ?> CAI por renovar</b>: vence pronto o le quedan pocos números.</span>
        <a class="btn" href="index.php?p=configuracion&s=cai">Ver CAI <i class="bi bi-arrow-right" aria-hidden="true"></i></a></li><?php endif; ?>
      <?php if ($sinUsuarios): ?><li><i class="bi bi-person-badge" aria-hidden="true"></i><span><b><?= $sinUsuarios ?> sucursal(es)</b> no tienen usuarios asignados.</span>
        <a class="btn" href="index.php?p=configuracion&s=usuarios">Crear usuarios <i class="bi bi-arrow-right" aria-hidden="true"></i></a></li><?php endif; ?>
    </ul>
  </section>
<?php endif; ?>

<div class="secciones">
  <?php foreach (Menu::CONFIGURACION as $clave => [$titulo, $nota, $icono, $color]): ?>
    <a class="seccion" href="index.php?p=configuracion&s=<?= $clave ?>" id="cfg-<?= $clave ?>">
      <span class="seccion-icono <?= $color ?>"><i class="bi bi-<?= $icono ?>" aria-hidden="true"></i></span>
      <span class="seccion-texto"><b><?= e($titulo) ?></b><small><?= e($nota) ?></small><span class="seccion-estado"><?= $estado[$clave] ?></span></span>
      <i class="bi bi-chevron-right seccion-ir" aria-hidden="true"></i>
    </a>
  <?php endforeach; ?>
</div>

<section class="tarjeta" style="margin-top:1rem">
  <h2>Para abrir una sucursal nueva</h2>
  <ol class="lista-pasos">
    <li><div><b><a href="index.php?p=configuracion&s=sucursales">Sucursales</a></b>: cree la tienda con su código de establecimiento SAR.</div></li>
    <li><div><b><a href="index.php?p=configuracion&s=cai">CAI</a></b>: registre el rango autorizado para esa sucursal y su punto de emisión.</div></li>
    <li><div><b><a href="index.php?p=configuracion&s=usuarios">Usuarios</a></b>: cree al gerente y a los cajeros de la tienda.</div></li>
    <li><div><b>Abastecimiento</b>: cargue su inventario inicial con una compra o un traslado desde otra sucursal.</div></li>
    <li><div>El cajero entra, <b>abre su turno</b> y ya puede facturar.</div></li>
  </ol>
</section>
<?php layout_fin(); ?>
