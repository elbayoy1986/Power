<?php
// Mesas y cuentas en espera de la sucursal. Gerentes y administradores también administran las mesas aquí.
use App\Catalogo\CatalogoRepository;
use App\Support\Auth;
use App\Support\Menu;
use App\Ventas\CarritoService;
use App\Ventas\CuentasService;

$cuentas = new CuentasService($db, new CarritoService(new CatalogoRepository($db)));
$tiendaId = Auth::tiendaId();
$gestiona = in_array($usuario['rol'], Menu::GESTION, true);
$admin = $gestiona && !empty($_GET['admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $gestiona) {
    try {
        switch ($_POST['accion'] ?? '') {
            case 'agregar':
                $n = $cuentas->agregarMesas($tiendaId, (string) ($_POST['prefijo'] ?? ''), (string) ($_POST['zona'] ?? ''), (int) ($_POST['cuantas'] ?? 0));
                redirigir('mesas&admin=1', "$n mesa(s) agregadas.");
            case 'editar':
                $cuentas->editarMesa((int) $_POST['id'], $tiendaId, (string) $_POST['nombre'], (string) $_POST['zona'], (int) $_POST['orden']);
                redirigir('mesas&admin=1', 'Mesa actualizada.');
            case 'alternar':
                $cuentas->alternarMesa((int) $_POST['id'], $tiendaId);
                redirigir('mesas&admin=1', 'Mesa actualizada.');
        }
    } catch (DomainException $e) {
        redirigir('mesas&admin=1', $e->getMessage(), true);
    }
}

$st = $db->prepare('SELECT nombre FROM tiendas WHERE id = ?');
$st->execute([$tiendaId]);
$tienda = $st->fetchColumn();
$minutos = fn (string $f) => max(0, intdiv(time() - strtotime($f), 60));
$tiempo = fn (int $m) => $m < 60 ? "$m min" : intdiv($m, 60) . ' h ' . ($m % 60 ? $m % 60 . ' min' : '');

require __DIR__ . '/_layout.php';
layout_inicio('Mesas', 'mesas', $db);

if ($admin):
    $st = $db->prepare('SELECT * FROM mesas WHERE tienda_id = ? ORDER BY activa DESC, orden, nombre');
    $st->execute([$tiendaId]);
    $todas = $st->fetchAll();
?>
<nav class="migas"><a href="index.php?p=mesas">Mesas</a> › Administrar</nav>
<h1>Mesas de <?= e($tienda) ?></h1>
<div class="columnas ancha">
  <section>
    <div class="tabla-scroll"><table class="tabla apilada admin-mesas">
      <thead><tr><th>Nombre</th><th>Zona</th><th class="num">Orden</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($todas as $m): $fid = 'mesa-' . (int) $m['id']; ?>
        <tr class="<?= $m['activa'] ? '' : 'inactivo' ?>">
          <td data-l="Nombre"><input form="<?= $fid ?>" name="nombre" value="<?= e($m['nombre']) ?>" required maxlength="40" aria-label="Nombre"></td>
          <td data-l="Zona"><input form="<?= $fid ?>" name="zona" value="<?= e($m['zona']) ?>" maxlength="40" aria-label="Zona"></td>
          <td class="num" data-l="Orden"><input form="<?= $fid ?>" name="orden" type="number" value="<?= (int) $m['orden'] ?>" class="corto" aria-label="Orden"></td>
          <td class="num botones">
            <form method="post" id="<?= $fid ?>"><input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
              <button class="btn" name="accion" value="editar"><i class="bi bi-check-lg" aria-hidden="true"></i> Guardar</button>
              <button class="btn texto" name="accion" value="alternar"><?= $m['activa'] ? 'Desactivar' : 'Activar' ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$todas): ?><tr><td colspan="4" class="tenue">Aún no hay mesas en esta sucursal.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>
  <section class="tarjeta">
    <h2>Agregar mesas</h2>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="agregar">
      <div class="fila">
        <label>Se llaman <input name="prefijo" value="Mesa" required maxlength="30" id="mesa-prefijo"></label>
        <label>Cuántas <input name="cuantas" type="number" min="1" max="100" value="10" required id="mesa-cuantas"></label>
        <label>Zona <input name="zona" value="Salón" maxlength="40" id="mesa-zona"></label>
      </div>
      <button class="btn primario"><i class="bi bi-plus-lg" aria-hidden="true"></i> Agregar mesas</button>
    </form>
    <p class="tenue chico">Se numeran solas y continúan donde quedaron. Use zonas para agrupar: Salón, Terraza, Barra, VIP…</p>
  </section>
</div>
<?php layout_fin(); return; endif;

$t = $cuentas->tablero($tiendaId);
$zonas = [];
foreach ($t['mesas'] as $m) {
    $zonas[$m['zona']][] = $m;
}
$todasCuentas = array_merge($t['sin_mesa'], ...array_column($t['mesas'], 'cuentas'));
$ocupadas = count(array_filter($t['mesas'], fn ($m) => $m['cuentas']));
$retiros = [];
if ($gestiona) {
    $st = $db->prepare('SELECT r.*, u.nombre AS usuario, c.nombre AS cuenta, m.nombre AS mesa FROM cuenta_retiros r JOIN cuentas c ON c.id = r.cuenta_id
                        JOIN usuarios u ON u.id = r.usuario_id LEFT JOIN mesas m ON m.id = c.mesa_id
                        WHERE c.tienda_id = ? AND r.fecha >= ? ORDER BY r.id DESC LIMIT 100');
    $st->execute([$tiendaId, date('Y-m-d 00:00:00')]);
    $retiros = $st->fetchAll();
}
$porPagar = count(array_filter($todasCuentas, fn ($c) => $c['pidio_en'] !== null));
// "Mesa 12" se muestra con el número grande; los demás nombres (Barra, VIP…), completos
$nombreMesa = function (string $n): string {
    return preg_match('/^(.+)\s+(\d+)$/u', $n, $p) ? '<b class="mesa-num"><small>' . e($p[1]) . '</small> ' . e($p[2]) . '</b>' : '<b class="mesa-num largo">' . e($n) . '</b>';
};
$cuentaHtml = function (array $c, string $texto) use ($minutos, $tiempo): void { ?>
    <a class="cuenta-link" href="index.php?p=pos&cuenta=<?= (int) $c['id'] ?>">
      <small><b><?= e($c['abrio']) ?></b><br><?= (int) $c['articulos'] ?> art. · <?= e($tiempo($minutos($c['abierta_en']))) ?></small>
      <?php if ($texto !== ''): ?><span><?= e($texto) ?></span><?php endif; ?><b><?= lps($c['total']) ?></b>
      <?php if ($c['pidio_en']): ?><span class="pidio"><i class="bi bi-bell-fill" aria-hidden="true"></i> Pidió la cuenta</span><?php endif; ?>
    </a>
<?php };
$clases = fn (array $cs) => 'mesa ocupada' . (count($cs) === 1 ? ' una' : '') . (array_filter($cs, fn ($c) => $c['pidio_en'] !== null) ? ' cobrar' : '');
$mias = fn (array $cs) => array_filter($cs, fn ($c) => (int) $c['usuario_id'] === $usuario['id']) ? ' data-mia' : '';
?>
<div class="fila-entre">
  <h1>Mesas</h1>
  <div class="acciones">
    <label class="check-linea"><input type="checkbox" id="solo-mias"> Solo mis mesas</label>
    <a class="btn primario" href="index.php?p=pos&espera=1"><i class="bi bi-bag-fill" aria-hidden="true"></i> Para llevar / en espera</a>
    <?php if ($gestiona): ?><a class="btn" href="index.php?p=mesas&admin=1"><i class="bi bi-gear-fill" aria-hidden="true"></i> Administrar mesas</a><?php endif; ?>
  </div>
</div>
<p class="leyenda">
  <span><i class="punto"></i>Libre</span><span><i class="punto ocupada"></i>Ocupada</span><span><i class="punto cobrar"></i>Pidió la cuenta</span>
  <span class="tenue">· <?= count($t['mesas']) - $ocupadas ?> libres · <?= $ocupadas ?> ocupadas<?= $porPagar ? " · $porPagar por pagar" : '' ?></span>
  <span>Por cobrar: <b><?= lps(array_sum(array_column($todasCuentas, 'total'))) ?></b></span>
</p>

<?php if ($t['sin_mesa']): ?>
  <section class="zona"><h2>En espera, sin mesa</h2>
  <div class="mesas">
    <?php foreach ($t['sin_mesa'] as $c): ?><article class="<?= $clases([$c]) ?>"<?= $mias([$c]) ?>><b class="mesa-num largo"><?= e($c['titulo']) ?></b><?php $cuentaHtml($c, ''); ?></article><?php endforeach; ?>
  </div></section>
<?php endif; ?>

<?php foreach ($zonas as $zona => $mesas): ?>
  <section class="zona"><h2><?= e($zona) ?></h2>
  <div class="mesas">
    <?php foreach ($mesas as $m): ?>
      <?php if (!$m['cuentas']): ?>
        <a class="mesa libre" href="index.php?p=pos&mesa=<?= (int) $m['id'] ?>"><?= $nombreMesa($m['nombre']) ?><span class="mesa-info">Libre</span></a>
      <?php else: ?>
        <article class="<?= $clases($m['cuentas']) ?>"<?= $mias($m['cuentas']) ?>>
          <?= $nombreMesa($m['nombre']) ?>
          <?php foreach ($m['cuentas'] as $i => $c) { $cuentaHtml($c, $c['nombre'] ?? (count($m['cuentas']) > 1 ? 'Cuenta ' . ($i + 1) : '')); } ?>
          <a class="otra" href="index.php?p=pos&mesa=<?= (int) $m['id'] ?>&otra=1"><i class="bi bi-plus-lg" aria-hidden="true"></i> Otra cuenta</a>
        </article>
      <?php endif; ?>
    <?php endforeach; ?>
  </div></section>
<?php endforeach; ?>

<?php if (!$t['mesas']): ?>
  <p class="aviso">Esta sucursal todavía no tiene mesas. <?php if ($gestiona): ?><a href="index.php?p=mesas&admin=1">Agréguelas aquí</a>.<?php else: ?>Pida a su gerente que las agregue.<?php endif; ?></p>
<?php endif; ?>

<?php if ($retiros): ?>
  <section class="tarjeta" style="margin-top:1rem">
    <h2>Artículos quitados de cuentas hoy</h2>
    <div class="tabla-scroll"><table class="tabla">
      <thead><tr><th>Hora</th><th>Cuenta</th><th>Artículo</th><th>Motivo</th><th>Quién</th><th class="num">Monto</th></tr></thead>
      <tbody><?php foreach ($retiros as $r): ?>
        <tr><td><?= e(date('H:i', strtotime($r['fecha']))) ?></td><td><?= e(implode(' · ', array_filter([$r['mesa'], $r['cuenta']])) ?: '#' . $r['cuenta_id']) ?></td>
          <td><?= (int) $r['cantidad'] ?> × <?= e($r['descripcion']) ?></td><td><?= e($r['motivo']) ?></td><td><?= e($r['usuario']) ?></td><td class="num"><?= lps($r['monto']) ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
<?php endif; ?>
<script>
  // "Solo mis mesas": las libres siempre se ven; de las ocupadas, solo las que abrió esta persona
  (() => {
    const c = document.getElementById('solo-mias');
    const aplicar = () => document.querySelectorAll('.mesa.ocupada').forEach((m) => { m.hidden = c.checked && !('mia' in m.dataset); });
    try { c.checked = localStorage.getItem('mesas-solo-mias') === '1'; } catch { /* sin almacenamiento */ }
    c.addEventListener('change', () => { try { localStorage.setItem('mesas-solo-mias', c.checked ? '1' : '0'); } catch { /* sin almacenamiento */ } aplicar(); });
    aplicar();
  })();
  // Se actualiza sola para ver lo que otros equipos abren o cobran
  setInterval(() => { if (document.visibilityState === 'visible' && !document.querySelector('details[open]')) location.reload(); }, 30000);
</script>
<?php layout_fin(); ?>
