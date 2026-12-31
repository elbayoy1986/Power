<?php
use App\Support\Auth;
use App\Ventas\CaiService;

$servicio = new CaiService($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['desactivar'])) {
            $servicio->desactivar((int) $_POST['desactivar']);
            redirigir('cai', 'CAI desactivado: esa tienda no factura con él hasta que lo active de nuevo.');
        }
        if (isset($_POST['activar'])) {
            $servicio->activar((int) $_POST['activar']);
            redirigir('cai', 'CAI activado: la tienda ya puede facturar con él.');
        }
        $servicio->registrar($_POST);
        redirigir('cai', 'CAI registrado y activo.');
    } catch (DomainException $e) {
        $_SESSION['form_cai'] = array_diff_key($_POST, ['csrf' => 1]);
        redirigir('cai', $e->getMessage());
    }
}

$cfg = $GLOBALS['config'];
$lista = $db->query(
    'SELECT c.*, t.nombre AS tienda, t.codigo_establecimiento,
            c.rango_final - c.correlativo_actual AS disponibles, DATEDIFF(c.fecha_limite, CURDATE()) AS dias
     FROM cai c JOIN tiendas t ON t.id = c.tienda_id ORDER BY c.activo DESC, t.id, c.fecha_limite'
)->fetchAll();
$tiendas = $db->query('SELECT id, nombre FROM tiendas WHERE activa = 1')->fetchAll();
$f = $_SESSION['form_cai'] ?? ['punto_emision' => '001'];
unset($_SESSION['form_cai']);
// Siguiente número libre de cada tienda en el punto 001, para proponerlo en "Desde"
$siguiente = array_combine(array_column($tiendas, 'id'), array_map(fn ($t) => $servicio->siguienteLibre((int) $t['id'], '001'), $tiendas));

require __DIR__ . '/_layout.php';
layout_inicio('CAI', 'cai', $db);
?>
<h1>Facturación · CAI (SAR)</h1>
<div class="columnas">
  <section>
    <?php foreach ($lista as $c):
        $pref = "{$c['codigo_establecimiento']}-{$c['punto_emision']}-{$c['tipo_documento']}-";
        $usados = $c['correlativo_actual'] - $c['rango_inicial'] + 1;
        $total = $c['rango_final'] - $c['rango_inicial'] + 1;
        $alerta = match (true) {
            !$c['activo'] => '',
            $c['dias'] < 0 || $c['disponibles'] <= 0 => 'error',
            $c['dias'] <= $cfg['cai_alerta_dias'] || $c['disponibles'] <= $cfg['cai_alerta_facturas'] => 'alerta',
            default => '',
        };
    ?>
      <article class="tarjeta <?= $c['activo'] ? '' : 'inactivo' ?> <?= $alerta ?: '' ?>">
        <header class="fila-entre">
          <h3><?= e($c['tienda']) ?> · PE <?= e($c['punto_emision']) ?></h3>
          <?php if ($c['activo']): ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
              <button class="btn texto" name="desactivar" value="<?= $c['id'] ?>" onclick="return confirm('¿Desactivar este CAI? La tienda no podrá facturar con él.')">Desactivar</button></form>
          <?php elseif ($c['dias'] < 0): ?>
            <span class="pill mal">Vencido</span>
          <?php elseif ($c['disponibles'] <= 0): ?>
            <span class="pill mal">Agotado</span>
          <?php else: ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
              <button class="btn exito" name="activar" value="<?= $c['id'] ?>"><i class="bi bi-power"></i> Activar</button></form>
          <?php endif; ?>
        </header>
        <p class="mono"><?= e($c['cai']) ?></p>
        <p class="chico">Rango: <?= e($pref . sprintf('%08d', $c['rango_inicial'])) ?> al <?= e($pref . sprintf('%08d', $c['rango_final'])) ?><br>
          Último emitido: <?= $usados > 0 ? e($pref . sprintf('%08d', $c['correlativo_actual'])) : '—' ?><br>
          Fecha límite: <?= e($c['fecha_limite']) ?> (<?= (int) $c['dias'] ?> días) · Disponibles: <?= number_format((int) $c['disponibles']) ?></p>
        <progress max="<?= $total ?>" value="<?= max(0, $usados) ?>"></progress>
      </article>
    <?php endforeach; ?>
  </section>

  <section class="tarjeta">
    <h2>Registrar CAI</h2>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
      <label>Tienda (establecimiento)
        <select name="tienda_id" id="cai-tienda"><?php foreach ($tiendas as $t): ?><option value="<?= $t['id'] ?>" data-siguiente="<?= (int) $siguiente[$t['id']] ?>" <?= (int) ($f['tienda_id'] ?? 0) === (int) $t['id'] ? 'selected' : '' ?>><?= e($t['nombre']) ?></option><?php endforeach; ?></select>
      </label>
      <label>CAI <input name="cai" required maxlength="37" class="mono" placeholder="XXXXXX-XXXXXX-XXXXXX-XXXXXX-XXXXXX-XX" value="<?= e($f['cai'] ?? '') ?>" id="cai-numero"></label>
      <div class="fila">
        <label>Punto de emisión <input name="punto_emision" value="<?= e($f['punto_emision'] ?? '001') ?>" maxlength="3" inputmode="numeric"></label>
        <label>Desde <input type="number" name="rango_inicial" min="1" required value="<?= e($f['rango_inicial'] ?? '') ?>" id="cai-desde"></label>
        <label>Hasta <input type="number" name="rango_final" min="1" required value="<?= e($f['rango_final'] ?? '') ?>" id="cai-hasta"></label>
      </div>
      <p class="tenue chico" id="cai-pista"></p>
      <label>Fecha límite de emisión <input type="date" name="fecha_limite" required value="<?= e($f['fecha_limite'] ?? '') ?>" id="cai-limite"></label>
      <button class="btn primario"><i class="bi bi-check-lg"></i> Guardar CAI</button>
    </form>
    <p class="tenue chico">Al agotarse el rango o vencer la fecha, la caja bloquea la facturación de esa tienda hasta registrar un CAI nuevo.
      Un CAI desactivado que todavía no vence se vuelve a usar con <b>Activar</b>.</p>
  </section>
</div>
<script>
  // Propone en "Desde" el siguiente número libre de la tienda elegida (punto 001)
  (() => {
    const tienda = document.getElementById('cai-tienda');
    const desde = document.getElementById('cai-desde');
    let propuesto = '';
    const sync = () => {
      const n = tienda.selectedOptions[0]?.dataset.siguiente || '1';
      if (desde.value === '' || desde.value === propuesto) desde.value = propuesto = n;
      document.getElementById('cai-pista').textContent = 'Siguiente número libre en esta tienda (punto 001): ' + Number(n).toLocaleString('en-US') + '.';
    };
    tienda.addEventListener('change', sync);
    sync();
  })();
</script>
<?php layout_fin(); ?>
