<?php
use App\Catalogo\PromocionesService;
use App\Support\Auth;

$servicio = new PromocionesService($db);
$tipos = PromocionesService::TIPOS;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['alternar'])) {
            $servicio->alternar((int) $_POST['alternar']);
            redirigir('promociones', 'Estado de la promoción actualizado.');
        }
        $servicio->guardar($_POST);
        redirigir('promociones', empty($_POST['id']) ? 'Promoción creada.' : 'Promoción actualizada.');
    } catch (DomainException $e) {
        $_SESSION['form_promo'] = array_diff_key($_POST, ['csrf' => 1]);
        redirigir('promociones' . (!empty($_POST['id']) ? '&editar=' . (int) $_POST['id'] : ''), $e->getMessage());
    }
}

$promos = $db->query(
    "SELECT p.*,
       (SELECT GROUP_CONCAT(CONCAT(i.grupo, ': ', COALESCE(pr.nombre, co.nombre, CONCAT(ca.nombre, ' (toda la familia)'))) SEPARATOR ' · ')
          FROM promocion_items i LEFT JOIN productos pr ON pr.id = i.producto_id
          LEFT JOIN combos co ON co.id = i.combo_id LEFT JOIN categorias ca ON ca.id = i.categoria_id
         WHERE i.promocion_id = p.id) AS articulos,
       (SELECT GROUP_CONCAT(t.nombre SEPARATOR ', ') FROM promocion_tiendas pt JOIN tiendas t ON t.id = pt.tienda_id
         WHERE pt.promocion_id = p.id) AS tiendas
     FROM promociones p ORDER BY p.activa DESC, p.prioridad"
)->fetchAll();
$familias = $servicio->familias();
$tiendas = $db->query('SELECT id, nombre FROM tiendas WHERE activa = 1')->fetchAll();
$diasNombre = ['1' => 'Lun', '2' => 'Mar', '3' => 'Mié', '4' => 'Jue', '5' => 'Vie', '6' => 'Sáb', '7' => 'Dom'];

$editar = !empty($_GET['editar']) ? $servicio->obtener((int) $_GET['editar']) : null;
$f = $_SESSION['form_promo'] ?? ($editar ? [
    'id' => $editar['id'], 'nombre' => $editar['nombre'], 'tipo' => $editar['tipo'], 'cantidad_n' => $editar['cantidad_n'], 'cantidad_m' => $editar['cantidad_m'],
    'precio' => $editar['precio_centavos'] !== null ? number_format($editar['precio_centavos'] / 100, 2, '.', '') : '',
    'porcentaje' => $editar['porcentaje'] !== null ? (float) $editar['porcentaje'] : '', 'prioridad' => $editar['prioridad'],
    'fecha_inicio' => $editar['fecha_inicio'], 'fecha_fin' => $editar['fecha_fin'], 'hora_inicio' => substr($editar['hora_inicio'], 0, 5),
    'hora_fin' => substr($editar['hora_fin'], 0, 5), 'dias' => str_split($editar['dias_semana']), 'tiendas' => $editar['tiendas'],
    'items_a' => $editar['items_a'], 'items_b' => $editar['items_b'],
] : ['prioridad' => 100, 'fecha_inicio' => date('Y-m-d'), 'fecha_fin' => date('Y-m-d', strtotime('+30 days')), 'hora_inicio' => '00:00', 'hora_fin' => '23:59',
    'dias' => array_keys($diasNombre), 'tiendas' => [], 'items_a' => [], 'items_b' => []]);
unset($_SESSION['form_promo']);

/**
 * Selector de artículos por familia: la familia completa (incluye lo que se agregue después)
 * o artículos sueltos de ella, con buscador.
 */
$selector = function (string $nombre, array $elegidos) use ($familias): string {
    $elegidos = array_flip(array_map('strval', $elegidos));
    $h = '<div class="selector-articulos"><div class="sa-cab"><span class="sa-buscar"><i class="bi bi-search"></i>'
        . '<input type="search" placeholder="Buscar artículo o familia…" aria-label="Buscar artículo"></span>'
        . '<div class="sa-resumen" aria-live="polite"></div></div><div class="sa-familias">';
    foreach ($familias as $fam) {
        $refFam = 'K:' . $fam['id'];
        $abierta = isset($elegidos[$refFam]) || array_filter($fam['articulos'], fn ($a) => isset($elegidos[$a['ref']]));
        $h .= '<details class="sa-familia"' . ($abierta ? ' open' : '') . '><summary><i class="bi bi-chevron-right flecha"></i><b>' . e($fam['nombre']) . '</b>'
            . '<small class="tenue">' . count($fam['articulos']) . ' artículos</small><span class="sa-cuenta"></span></summary><div class="sa-items">'
            . '<label class="sa-todo"><input type="checkbox" name="' . $nombre . '[]" value="' . $refFam . '" data-familia' . (isset($elegidos[$refFam]) ? ' checked' : '') . '>'
            . ' <span><b>Toda la familia</b><small>Incluye los artículos que agregue después a ' . e($fam['nombre']) . '</small></span></label>';
        foreach ($fam['articulos'] as $a) {
            $h .= '<label class="sa-articulo"><input type="checkbox" name="' . $nombre . '[]" value="' . e($a['ref']) . '" data-nombre="' . e($a['nombre']) . '"'
                . (isset($elegidos[$a['ref']]) ? ' checked' : '') . '> <span>' . e($a['nombre'])
                . ($a['clase'] === 'combo' ? ' <small class="pill neutro">Combo</small>' : '') . ($a['clase'] === 'componente' ? ' <small class="pill neutro">Solo en combos</small>' : '')
                . '</span><span class="sa-precio">' . lps($a['precio']) . '</span></label>';
        }
        $h .= '</div></details>';
    }
    return $h . '</div></div>';
};

require __DIR__ . '/_layout.php';
layout_inicio('Promociones', 'promociones', $db);
?>
<h1>Promociones mix &amp; match</h1>
<div class="columnas">
  <section>
    <div class="tabla-scroll">
    <table class="tabla">
      <thead><tr><th>Promoción</th><th>Regla</th><th>Vigencia</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($promos as $p): ?>
        <tr class="<?= $p['activa'] ? '' : 'inactivo' ?>">
          <td><b><?= e($p['nombre']) ?></b><br><small class="tenue"><?= e($p['articulos']) ?></small></td>
          <td><?= e($tipos[$p['tipo']]) ?><br><small>
            <?= match ($p['tipo']) {
                'MIX_PRECIO' => $p['cantidad_n'] . ' por ' . lps($p['precio_centavos']),
                'NXM' => 'Lleva ' . $p['cantidad_n'] . ' paga ' . $p['cantidad_m'],
                default => (float) $p['porcentaje'] . '%',
            } ?> · prioridad <?= (int) $p['prioridad'] ?></small></td>
          <td><small><?= e($p['fecha_inicio']) ?> → <?= e($p['fecha_fin']) ?><br>
            <?= e(implode(' ', array_map(fn ($d) => $diasNombre[$d], str_split($p['dias_semana'])))) ?>
            · <?= e(substr($p['hora_inicio'], 0, 5)) ?>–<?= e(substr($p['hora_fin'], 0, 5)) ?><br>
            <?= e($p['tiendas'] ?: 'Todas las tiendas') ?></small></td>
          <td class="num"><a href="index.php?p=promociones&editar=<?= (int) $p['id'] ?>#form-promo">Editar</a>
            <form method="post" class="en-linea"><input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
            <button class="btn texto" name="alternar" value="<?= $p['id'] ?>"><?= $p['activa'] ? 'Pausar' : 'Activar' ?></button></form></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </section>

  <section class="tarjeta" id="form-promo">
    <h2><?= !empty($f['id']) ? 'Editar promoción' : 'Nueva promoción' ?></h2>
    <form method="post">
      <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
      <?php if (!empty($f['id'])): ?><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><?php endif; ?>
      <label>Nombre <input name="nombre" required maxlength="120" placeholder="2 cervezas nacionales por L 99" value="<?= e($f['nombre'] ?? '') ?>" id="promo-nombre"></label>
      <label>Tipo
        <select name="tipo" id="promo-tipo"><?php foreach ($tipos as $k => $t): ?><option value="<?= $k ?>" <?= ($f['tipo'] ?? '') === $k ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
      </label>
      <div class="fila">
        <label data-para="MIX_PRECIO NXM">Lleva (N) <input type="number" name="cantidad_n" min="2" value="<?= e($f['cantidad_n'] ?? '') ?>" id="promo-n"></label>
        <label data-para="NXM">Paga (M) <input type="number" name="cantidad_m" min="0" value="<?= e($f['cantidad_m'] ?? '') ?>" id="promo-m"></label>
        <label data-para="MIX_PRECIO">Precio del grupo (L) <input name="precio" inputmode="decimal" value="<?= e($f['precio'] ?? '') ?>" id="promo-precio"></label>
        <label data-para="PORCENTAJE X_LLEVA_Y">Porcentaje % <input name="porcentaje" inputmode="decimal" value="<?= e($f['porcentaje'] ?? '') ?>" id="promo-porcentaje"></label>
        <label>Prioridad <input type="number" name="prioridad" value="<?= e($f['prioridad'] ?? 100) ?>"></label>
      </div>
      <div class="campo"><span class="etiqueta" id="lbl-a">Artículos participantes</span>
        <?= $selector('items_a', $f['items_a'] ?? []) ?></div>
      <div class="campo" data-para="X_LLEVA_Y"><span class="etiqueta">Artículos premio (Y)</span>
        <?= $selector('items_b', $f['items_b'] ?? []) ?></div>
      <div class="fila">
        <label>Desde <input type="date" name="fecha_inicio" required value="<?= e($f['fecha_inicio'] ?? '') ?>"></label>
        <label>Hasta <input type="date" name="fecha_fin" required value="<?= e($f['fecha_fin'] ?? '') ?>"></label>
        <label>Hora inicio <input type="time" name="hora_inicio" value="<?= e($f['hora_inicio'] ?? '00:00') ?>"></label>
        <label>Hora fin <input type="time" name="hora_fin" value="<?= e($f['hora_fin'] ?? '23:59') ?>"></label>
      </div>
      <fieldset class="chips"><legend>Días</legend>
        <?php foreach ($diasNombre as $n => $d): ?><label><input type="checkbox" name="dias[]" value="<?= $n ?>" <?= in_array((string) $n, array_map('strval', $f['dias'] ?? []), true) ? 'checked' : '' ?>> <?= $d ?></label><?php endforeach; ?>
      </fieldset>
      <fieldset class="chips"><legend>Tiendas (ninguna = todas)</legend>
        <?php foreach ($tiendas as $t): ?><label><input type="checkbox" name="tiendas[]" value="<?= $t['id'] ?>" <?= in_array((int) $t['id'], array_map('intval', $f['tiendas'] ?? []), true) ? 'checked' : '' ?>> <?= e($t['nombre']) ?></label><?php endforeach; ?>
      </fieldset>
      <div class="fila">
        <?php if (!empty($f['id'])): ?><a class="btn texto" href="index.php?p=promociones">Cancelar</a><?php endif; ?>
        <button class="btn primario"><i class="bi bi-check-lg"></i> <?= !empty($f['id']) ? 'Guardar cambios' : 'Guardar promoción' ?></button>
      </div>
    </form>
  </section>
</div>
<script>
  (() => {
    // Muestra solo los campos que aplican al tipo de promoción elegido
    const tipo = document.getElementById('promo-tipo');
    const sync = () => {
      document.querySelectorAll('[data-para]').forEach((el) => { el.hidden = !el.dataset.para.split(' ').includes(tipo.value); });
      document.getElementById('lbl-a').textContent = tipo.value === 'X_LLEVA_Y' ? 'Artículos que disparan (X)' : 'Artículos participantes';
    };
    tipo.addEventListener('change', sync);
    sync();

    // Selector por familia: "Toda la familia" marca y bloquea sus artículos; buscador sin acentos
    const sinAcentos = (t) => t.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    document.querySelectorAll('.selector-articulos').forEach((sel) => {
      const familias = [...sel.querySelectorAll('.sa-familia')];
      const pintar = () => {
        const chips = [];
        familias.forEach((fam) => {
          const todo = fam.querySelector('[data-familia]');
          const items = [...fam.querySelectorAll('.sa-articulo input')];
          items.forEach((i) => { i.disabled = todo.checked; if (todo.checked) i.checked = true; });
          const n = items.filter((i) => i.checked).length;
          const nombre = fam.querySelector('summary b').textContent;
          fam.querySelector('.sa-cuenta').textContent = todo.checked ? 'Toda la familia' : (n ? `${n} de ${items.length}` : '');
          fam.classList.toggle('con-seleccion', todo.checked || n > 0);
          if (todo.checked) chips.push(`${nombre} (toda)`);
          else items.filter((i) => i.checked).forEach((i) => chips.push(i.dataset.nombre));
        });
        sel.querySelector('.sa-resumen').innerHTML = chips.length
          ? chips.map((c) => `<span class="chip activo">${c.replace(/[&<>"']/g, (x) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[x]))}</span>`).join('')
          : '<span class="tenue chico">Ningún artículo elegido: abra una familia y marque los artículos o la familia completa.</span>';
      };
      sel.addEventListener('change', (e) => {
        const todo = e.target.closest('[data-familia]');
        if (todo && !todo.checked) todo.closest('.sa-familia').querySelectorAll('.sa-articulo input').forEach((i) => { i.checked = false; });
        pintar();
      });
      sel.querySelector('input[type=search]').addEventListener('input', (e) => {
        const q = sinAcentos(e.target.value.trim());
        familias.forEach((fam) => {
          const famCoincide = sinAcentos(fam.querySelector('summary b').textContent).includes(q);
          let alguno = false;
          fam.querySelectorAll('.sa-articulo').forEach((a) => {
            const ver = !q || famCoincide || sinAcentos(a.textContent).includes(q);
            a.hidden = !ver;
            alguno ||= ver && !!q;
          });
          fam.hidden = !!q && !famCoincide && !alguno;
          if (q) fam.open = famCoincide || alguno;
        });
      });
      pintar();
    });
  })();
</script>
<?php layout_fin(); ?>
