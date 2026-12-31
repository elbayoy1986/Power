<?php
use App\Mesas\MesasService;
use App\Support\Auth;

// Cada pantalla muestra solo su estación: lo de Cocina en Cocina y lo del Bar en el Bar.
// La vista de todas juntas queda solo para supervisar (administrador y gerente).
$estaciones = (new MesasService($db))->estaciones(true);
$supervisa = in_array(Auth::usuario()['rol'], ['ADMIN', 'GERENTE'], true);
$todas = ($_GET['estacion'] ?? '') === 'todas' && $supervisa;
$estacionId = $todas ? 0 : (int) ($_GET['estacion'] ?? 0);
$actual = current(array_filter($estaciones, fn ($e) => (int) $e['id'] === $estacionId)) ?: null;
$icono = fn (string $nombre) => preg_match('/bar|bebida|cerveza|trago/i', $nombre) ? 'bi-cup-straw' : 'bi-fire';

// Sin estación elegida: con una sola estación se entra directo; con varias, este equipo elige la suya
if (!$todas && !$actual && $estaciones) {
    if (count($estaciones) === 1) {
        header('Location: index.php?p=cocina&estacion=' . (int) $estaciones[0]['id']);
        exit;
    }
    $st = $db->prepare("SELECT estacion_id, COUNT(*) FROM comandas WHERE tienda_id = ? AND estado = 'EN_COCINA' AND creada_en >= NOW() - INTERVAL 1 DAY GROUP BY estacion_id");
    $st->execute([Auth::tiendaId()]);
    $pendientes = $st->fetchAll(PDO::FETCH_KEY_PAIR);

    require __DIR__ . '/_layout.php';
    layout_inicio('Cocina · Elegir estación', 'cocina', $db, 'pantalla-cocina');
    ?>
<section class="elegir-estacion" data-auto="<?= empty($_GET['elegir']) ? 1 : 0 ?>">
  <h1>¿Qué estación es esta pantalla?</h1>
  <p class="tenue">Cada pantalla muestra solo lo suyo: lo de cocina en Cocina y lo del bar en el Bar. Este equipo lo recordará.</p>
  <div class="estaciones-botones">
    <?php foreach ($estaciones as $e): $n = (int) ($pendientes[$e['id']] ?? 0); ?>
      <a class="estacion-boton" href="index.php?p=cocina&estacion=<?= (int) $e['id'] ?>" data-id="<?= (int) $e['id'] ?>">
        <i class="bi <?= $icono($e['nombre']) ?>" aria-hidden="true"></i><b><?= e($e['nombre']) ?></b>
        <small><?= $n ? ($n === 1 ? '1 comanda en preparación' : "$n comandas en preparación") : 'Sin comandas pendientes' ?></small></a>
    <?php endforeach; ?>
  </div>
  <?php if ($supervisa): ?><p><a href="index.php?p=cocina&estacion=todas"><i class="bi bi-grid"></i> Ver todas las estaciones juntas (supervisión)</a></p><?php endif; ?>
</section>
<script>
  // Si este equipo ya eligió su estación, entra directo a ella
  (() => {
    const caja = document.querySelector('.elegir-estacion');
    let guardada = null;
    try { guardada = localStorage.getItem('cocina-estacion'); } catch { /* sin almacenamiento */ }
    const boton = guardada && caja.querySelector(`[data-id="${CSS.escape(guardada)}"]`);
    if (caja.dataset.auto === '1' && boton) location.replace(boton.href);
  })();
</script>
<?php
    layout_fin();
    return;
}

$titulo = $actual ? $actual['nombre'] : 'Todas las estaciones';
require __DIR__ . '/_layout.php';
layout_inicio('Cocina · ' . $titulo, 'cocina', $db, 'pantalla-cocina');
?>
<div class="fila-entre cocina-cab">
  <?php if ($todas): ?>
    <nav class="filtros" aria-label="Estación">
      <span class="chip activo">Todas (supervisión)</span>
      <?php foreach ($estaciones as $e): ?>
        <a class="chip" href="index.php?p=cocina&estacion=<?= (int) $e['id'] ?>"><?= e($e['nombre']) ?></a>
      <?php endforeach; ?>
    </nav>
  <?php elseif ($actual): ?>
    <div class="estacion-titulo">
      <h1><i class="bi <?= $icono($actual['nombre']) ?>" aria-hidden="true"></i> <?= e($actual['nombre']) ?></h1>
      <?php if (count($estaciones) > 1): ?><a class="chico" href="index.php?p=cocina&elegir=1">Cambiar estación</a><?php endif; ?>
    </div>
  <?php endif; ?>
  <div class="fila">
    <span class="tenue chico" id="contador"></span>
    <label class="check-linea"><input type="checkbox" id="sonido"> 🔔 Sonido</label>
    <?php $modo = $actual['impresion'] ?? 'ESTACION'; ?>
    <label class="check-linea" title="Este equipo imprime cada comanda nueva de esta estación" <?= $modo === 'ESTACION' ? '' : 'hidden' ?>><input type="checkbox" id="auto-imprimir"> 🖨 Imprimir automáticamente</label>
    <?php if ($modo === 'CAJA'): ?><span class="tenue chico"><i class="bi bi-printer"></i> Sus comandas se imprimen en la caja</span>
    <?php elseif ($modo === 'NINGUNA'): ?><span class="tenue chico">Solo pantalla: sus comandas no se imprimen</span><?php endif; ?>
  </div>
</div>
<?php if (!$estaciones): ?>
  <section class="tarjeta apertura"><h2>No hay estaciones de cocina activas</h2>
    <p class="tenue">Cree al menos una (Cocina, Bar…) en <a href="index.php?p=salon_config">Configuración → Salón y cocina</a> para recibir comandas.</p></section>
<?php endif; ?>

<div id="cocina" class="kds" data-csrf="<?= e(Auth::csrf()) ?>" data-estacion="<?= $estacionId ?>" data-todas="<?= $estacionId ? 0 : 1 ?>">
  <p class="tenue">Cargando comandas…</p>
</div>
<section class="recientes">
  <h2>Despachadas recientemente</h2>
  <div id="recientes" class="recientes-lista"></div>
</section>
<iframe id="impresora" title="Impresión de comandas" class="oculto-impresion"></iframe>
<?php layout_fin(['assets/comun.js', 'assets/cocina.js']); ?>
