<?php
use App\Inventario\CostosReporte;
use App\Inventario\Unidades;
use App\Support\Parametros;

// Mismo alcance que el Tablero: un gerente con tienda fija ve la suya; la administración, todas.
$fecha = fn (string $k, string $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET[$k] ?? '')) ? $_GET[$k] : $def;
$desde = $fecha('desde', date('Y-m-01'));
$hasta = $fecha('hasta', date('Y-m-d'));
$tienda = $usuario['tienda_id'] ? (int) $usuario['tienda_id'] : null;
$meta = Parametros::entero('costo_meta');
$rep = new CostosReporte($db);
$platos = $rep->platos($tienda, $desde, $hasta);
$sin = $rep->sinCosto($tienda, $desde, $hasta);
$merma = $rep->merma($tienda, $desde, $hasta);
$conteos = $rep->conteos($tienda, $desde, $hasta);
$venta = array_sum(array_column($platos, 'venta'));
$costo = array_sum(array_column($platos, 'costo'));
$pct = $venta > 0 ? $costo / $venta * 100 : null;
$faltas = array_values(array_filter($conteos, fn ($c) => $c['costo'] < 0));
$max = max(50, ...array_map(fn ($p) => min(100, $p['pct']), $platos ?: [['pct' => 0]]));
$ver = 15;

require __DIR__ . '/_medidas.php';
require __DIR__ . '/_tablero.php';
require __DIR__ . '/_layout.php';
layout_inicio('Costo de la comida', 'erp', $db);
$fila = function (array $p) use ($meta, $max): void { ?>
  <li><span><?= e($p['nombre']) ?> <small class="tenue"><?= number_format($p['unidades']) ?> <?= $p['unidades'] === 1 ? 'vendido' : 'vendidos' ?></small></span>
    <span><b class="<?= $p['pct'] > $meta ? 'mal-txt' : '' ?>"><?= number_format($p['pct'], 1) ?> %</b> · quedaron <?= lps($p['queda']) ?></span>
    <i><b style="width:<?= round(min(100, $p['pct']) / $max * 100, 1) ?>%"></b><u style="left:<?= round($meta / $max * 100, 1) ?>%"></u></i></li>
<?php };
?>
<div class="fila-entre">
  <h1><?= $tienda ? 'Costo de la comida' : 'Costo de la comida · todas las sucursales' ?></h1>
  <form class="fila" method="get">
    <input type="hidden" name="p" value="costos">
    <label>Desde <input type="date" name="desde" value="<?= e($desde) ?>"></label>
    <label>Hasta <input type="date" name="hasta" value="<?= e($hasta) ?>"></label>
    <button class="btn"><i class="bi bi-search" aria-hidden="true"></i> Ver</button>
  </form>
</div>
<?php pestanas_tablero('costos', $desde, $hasta); ?>

<div class="kpis ocho">
  <div class="kpi"><span>De cada L 100 vendidos, en material</span><b class="<?= $pct > $meta ? 'mal-txt' : '' ?>"><?= $pct === null ? '—' : 'L ' . number_format($pct, 2) ?></b><small>meta L <?= $meta ?></small></div>
  <div class="kpi"><span>Venta sin ISV con costo conocido</span><b><?= lps($venta) ?></b><small>material <?= lps($costo) ?></small></div>
  <div class="kpi"><span>Merma</span><b class="<?= $merma ? 'mal-txt' : '' ?>"><?= lps(array_sum(array_column($merma, 'costo'))) ?></b><small><?= count($merma) ?> <?= count($merma) === 1 ? 'registro' : 'registros' ?></small></div>
  <div class="kpi"><span>Faltante en conteos</span><b class="<?= $faltas ? 'mal-txt' : '' ?>"><?= lps(-array_sum(array_column($faltas, 'costo'))) ?></b><small><?= count($faltas) ?> <?= count($faltas) === 1 ? 'artículo' : 'artículos' ?></small></div>
</div>

<?php if ($sin): $u = array_sum(array_column($sin, 'unidades')); ?>
  <details class="aviso"><summary><b><?= number_format($u) ?> artículos vendidos no entran en este costo</b> porque les falta la receta o el costo de un ingrediente, o se vendieron antes de tenerlos.</summary>
    <ul><?php foreach (array_slice($sin, 0, 20) as $s): ?><li><?= $s['tipo'] === 'PRODUCTO' ? '<a href="index.php?p=recetas&id=' . (int) $s['producto_id'] . '">' . e($s['nombre']) . '</a>' : e($s['nombre']) ?>: <?= (int) $s['unidades'] ?></li><?php endforeach; ?></ul></details>
<?php endif; ?>

<div class="columnas">
  <section class="tarjeta">
    <h2>Qué parte del precio se va en material</h2>
    <?php if ($platos): ?>
      <ul class="reparto"><?php foreach (array_slice($platos, 0, $ver) as $p) $fila($p); ?></ul>
      <?php if (count($platos) > $ver): ?><details class="bloque" style="margin-top:.8rem"><summary>Ver los otros <?= count($platos) - $ver ?></summary><ul class="reparto"><?php foreach (array_slice($platos, $ver) as $p) $fila($p); ?></ul></details><?php endif; ?>
      <p class="chico tenue">La línea marca la meta de <?= $meta ?> %. Se cuenta sobre lo cobrado sin ISV, después de descuentos.<?= $usuario['rol'] === 'ADMIN' ? ' La meta se cambia en <a href="index.php?p=configuracion&s=parametros">Parámetros</a>.' : '' ?></p>
    <?php else: ?><p class="tenue">Todavía no hay ventas con costo en estas fechas. Aparecen al cobrar platos que ya tienen receta.</p><?php endif; ?>
  </section>
  <div>
    <section class="tarjeta">
      <h2>Merma</h2>
      <div class="tabla-scroll"><table class="tabla apilada">
        <thead><tr><th>Qué se botó</th><th>Motivo</th><th class="num">Costo</th></tr></thead>
        <tbody><?php foreach (array_slice($merma, 0, 20) as $m): ?>
          <tr><td class="titulo"><b><?= e($m['que']) ?></b><small class="tenue"><?= e(date('d/m H:i', strtotime($m['fecha']))) ?></small></td><td data-l="Motivo"><span><?= e($m['motivo']) ?></span></td><td class="num" data-l="Costo"><?= lps($m['costo']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$merma): ?><tr><td colspan="3" class="titulo tenue">Sin merma registrada.</td></tr><?php endif; ?></tbody>
      </table></div>
      <?php if (count($merma) > 20): ?><p class="chico tenue">Se muestran las 20 más caras.</p><?php endif; ?>
    </section>
    <section class="tarjeta">
      <h2>Faltó en los conteos</h2>
      <div class="tabla-scroll"><table class="tabla apilada">
        <thead><tr><th>Artículo</th><th class="num">Diferencia</th><th class="num">Costo</th></tr></thead>
        <tbody><?php foreach (array_slice($faltas, 0, 20) as $c): ?>
          <tr><td class="titulo"><b><?= e($c['nombre']) ?></b></td><td class="num mal-txt" data-l="Diferencia"><?= e(Unidades::fmt($c['cantidad'], $c['unidad_ver'])) ?></td><td class="num" data-l="Costo"><?= lps(-$c['costo']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$faltas): ?><tr><td colspan="3" class="titulo tenue"><?= $conteos ? 'En los conteos no faltó nada.' : 'Sin conteos en estas fechas.' ?></td></tr><?php endif; ?></tbody>
      </table></div>
    </section>
  </div>
</div>
<?php layout_fin(); ?>
