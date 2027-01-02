<?php
use App\Catalogo\CatalogoRepository;
use App\Catalogo\CombosService;
use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Support\Auth;
use App\Support\Parametros;

$repo = new CatalogoRepository($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['alternar'])) {
        $db->prepare('UPDATE combos SET activo = 1 - activo WHERE id = ?')->execute([(int) $_POST['alternar']]);
        redirigir('combos', 'Estado del combo actualizado.');
    }

    try {
        $nuevo = empty($_POST['id']);
        (new CombosService($db))->guardar($_POST);
        redirigir('combos', 'Combo "' . trim($_POST['nombre']) . '" ' . ($nuevo ? 'creado.' : 'actualizado. Las cuentas ya abiertas conservan lo que pidieron.'));
    } catch (DomainException $e) {
        $_SESSION['form_combo'] = $_POST;
        redirigir('combos' . (!empty($_POST['id']) ? '&editar=' . (int) $_POST['id'] : ''), $e->getMessage(), true);
    }
}

$combos = $repo->combos(false);
$productos = $repo->productos(Auth::tiendaId(), false);
$categorias = $db->query('SELECT * FROM categorias ORDER BY orden')->fetchAll();
$recetas = new RecetasService($db, new InventarioService($db));
$meta = Parametros::entero('costo_meta');

$editar = array_column($combos, null, 'id')[(int) ($_GET['editar'] ?? 0)] ?? null;
$f = $_SESSION['form_combo'] ?? ($editar ? [
    'id' => $editar['id'], 'nombre' => $editar['nombre'], 'descripcion' => $editar['descripcion'], 'tipo_impuesto' => $editar['tipo_impuesto'],
    'precio' => number_format($editar['precio'] / 100, 2, '.', ''), 'categoria_id' => $editar['categoria_id'],
    'grupos' => array_map(fn ($g) => [
        'id' => $g['id'], 'nombre' => $g['nombre'], 'min' => $g['min'], 'max' => $g['max'],
        'defecto' => array_values(array_filter($g['opciones'], fn ($o) => $o['por_defecto']))[0]['producto_id'] ?? '',
        'opciones' => array_map(fn ($o) => ['on' => 1, 'recargo' => $o['recargo'] ? number_format($o['recargo'] / 100, 2, '.', '') : ''], array_column($g['opciones'], null, 'producto_id')),
    ], $editar['grupos']),
] : []);
unset($_SESSION['form_combo']);
// Una opción que hoy está desactivada se sigue viendo al editar: si no, al guardar se perdería sin avisar
if ($editar) {
    foreach (array_merge(...array_column($editar['grupos'], 'opciones') ?: [[]]) as $o) {
        if (!in_array($o['producto_id'], array_column($productos, 'id'))) {
            $productos[] = ['id' => $o['producto_id'], 'nombre' => $o['nombre'] . ' (desactivado)', 'categoria' => ''];
        }
    }
}

require __DIR__ . '/_medidas.php';
require __DIR__ . '/_layout.php';
layout_inicio('Combos', 'combos', $db);
?>
<h1>Combos</h1>
<div class="columnas">
  <section>
    <?php foreach ($combos as $c): ?>
      <article class="tarjeta <?= $c['activo'] ? '' : 'inactivo' ?>">
        <header class="fila-entre">
          <h3><?= e($c['nombre']) ?> <span class="precio"><?= lps($c['precio']) ?></span></h3>
          <form method="post" class="en-linea">
            <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
            <a class="btn texto" href="index.php?p=combos&editar=<?= $c['id'] ?>#form-combo"><i class="bi bi-pencil-square" aria-hidden="true"></i> Editar</a>
            <button class="btn texto" name="alternar" value="<?= $c['id'] ?>"><?= $c['activo'] ? 'Desactivar' : 'Activar' ?></button>
          </form>
        </header>
        <p class="tenue"><?= e($c['descripcion']) ?></p>
        <ul class="grupos">
          <?php foreach ($c['grupos'] as $g): ?>
            <li><b><?= e($g['nombre']) ?></b> <small>(<?= $g['min'] ?>–<?= $g['max'] ?>)</small>:
              <?= implode(', ', array_map(fn ($o) => e($o['nombre']) . ($o['recargo'] ? ' +' . lps($o['recargo']) : '') . ($o['por_defecto'] ? ' ★' : ''), $g['opciones'])) ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php $k = CombosService::costo($c, Auth::tiendaId(), $recetas); ?>
        <?php if ($k['costo'] !== null && $k['precio_sin_isv'] > 0): ?>
          <p class="chico">Cuesta <b><?= lps($k['costo']) ?></b> <?= pill_costo($k['costo'], $k['precio_sin_isv'], $meta) ?> y quedan <?= lps($k['precio_sin_isv'] - $k['costo']) ?> <span class="tenue">con lo marcado ★ (o lo primero de cada grupo)</span></p>
          <?php if ($k['baja']): ?><details class="bloque"><summary>Qué baja al cobrarlo</summary><ul class="baja"><?php foreach ($k['baja'] as $b): ?><li><span><?= e($b['nombre']) ?></span><span><?= e($b['cantidad']) ?></span></li><?php endforeach; ?></ul></details><?php endif; ?>
        <?php else: ?>
          <p class="chico tenue">Costo pendiente: <?= $k['sin_receta'] ? 'falta la receta de ' . e(implode(', ', $k['sin_receta'])) : 'falta el costo de un producto o ingrediente' ?>.</p>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </section>

  <section class="tarjeta" id="form-combo">
    <h2><?= !empty($f['id']) ? 'Editar ' . e($f['nombre'] ?? 'combo') : 'Nuevo combo' ?></h2>
    <form method="post" id="form-nuevo-combo">
      <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
      <?php if (!empty($f['id'])): ?><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><?php endif; ?>
      <label>Nombre <input name="nombre" required maxlength="120" value="<?= e($f['nombre'] ?? '') ?>" placeholder="Combo 6 Alitas"></label>
      <label>Descripción <input name="descripcion" maxlength="255" value="<?= e($f['descripcion'] ?? '') ?>" placeholder="6 alitas + papas + refresco"></label>
      <div class="fila">
        <label>Precio (L, con ISV) <input name="precio" inputmode="decimal" required value="<?= e($f['precio'] ?? '') ?>" placeholder="185.00"></label>
        <label>Impuesto
          <select name="tipo_impuesto"><?php foreach (['G15' => 'ISV 15%', 'G18' => 'ISV 18%', 'EXE' => 'Exento'] as $k => $t): ?><option value="<?= $k ?>" <?= ($f['tipo_impuesto'] ?? 'G15') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
        </label>
        <label>Categoría
          <select name="categoria_id"><?php foreach ($categorias as $cat): ?><option value="<?= $cat['id'] ?>" <?= (int) ($f['categoria_id'] ?? 0) === (int) $cat['id'] ? 'selected' : '' ?>><?= e($cat['nombre']) ?></option><?php endforeach; ?></select>
        </label>
      </div>

      <p class="ayuda">Arme un grupo por cada parte del combo, también la que no se elige: si las alitas no están en un grupo, no bajan del inventario. Si un grupo tiene un solo producto y mínimo 1, queda fijo: en la caja ya sale elegido.</p>
      <div id="grupos-nuevos"></div>
      <div class="acciones">
        <button type="button" class="btn" id="agregar-grupo"><i class="bi bi-plus-lg" aria-hidden="true"></i> Agregar grupo</button>
        <button class="btn primario"><i class="bi bi-check-lg" aria-hidden="true"></i> Guardar combo</button>
        <?php if (!empty($f['id'])): ?><a class="btn texto" href="index.php?p=combos">Cancelar</a><?php endif; ?>
      </div>
    </form>

    <template id="tpl-grupo">
      <fieldset class="grupo">
        <legend>Grupo <span class="n"></span></legend>
        <input type="hidden" data-campo="id">
        <div class="fila">
          <label>Nombre <input data-campo="nombre" placeholder="Elige tu bebida"></label>
          <label>Mín. <input data-campo="min" type="number" min="0" value="1"></label>
          <label>Máx. <input data-campo="max" type="number" min="1" value="1"></label>
        </div>
        <button type="button" class="btn texto quitar-grupo">Quitar este grupo</button>
        <input type="search" class="filtro-op" placeholder="Filtrar productos…" aria-label="Filtrar productos">
        <div class="opciones-tabla">
          <?php foreach ($productos as $p): ?>
            <div class="opcion-fila" data-nombre="<?= e(mb_strtolower($p['nombre'] . ' ' . $p['categoria'])) ?>">
              <label><input type="checkbox" data-op="<?= $p['id'] ?>" data-sub="on" value="1"> <?= e($p['nombre']) ?></label>
              <input data-op="<?= $p['id'] ?>" data-sub="recargo" inputmode="decimal" placeholder="Recargo L" aria-label="Recargo" disabled>
              <label class="chico"><input type="radio" data-def="<?= $p['id'] ?>" disabled> Defecto</label>
            </div>
          <?php endforeach; ?>
        </div>
      </fieldset>
    </template>
  </section>
</div>
<script>
  // Cada grupo nuevo se clona de la plantilla y se le asignan nombres grupos[i][...]
  (() => {
    let i = 0;
    const agregar = (g = {}) => {
      const n = i++;
      const nodo = document.getElementById('tpl-grupo').content.cloneNode(true);
      nodo.querySelector('.n').textContent = n + 1;
      nodo.querySelectorAll('[data-campo]').forEach((el) => { el.name = `grupos[${n}][${el.dataset.campo}]`; });
      nodo.querySelectorAll('[data-op]').forEach((el) => { el.name = `grupos[${n}][opciones][${el.dataset.op}][${el.dataset.sub}]`; });
      nodo.querySelectorAll('[data-def]').forEach((el) => { el.name = `grupos[${n}][defecto]`; el.value = el.dataset.def; });
      const caja = nodo.querySelector('fieldset');
      ['id', 'nombre', 'min', 'max'].forEach((k) => { if (g[k] !== undefined) caja.querySelector(`[data-campo=${k}]`).value = g[k]; });
      for (const [pid, o] of Object.entries(g.opciones || {})) {
        const on = caja.querySelector(`[data-op="${pid}"][data-sub=on]`);
        if (!on || !o.on) continue;
        const fila = on.closest('.opcion-fila'), def = fila.querySelector('[data-def]'), rec = fila.querySelector('[data-sub=recargo]');
        on.checked = true; def.disabled = rec.disabled = false;
        rec.value = o.recargo ?? ''; def.checked = String(g.defecto) === String(pid);
      }
      // Lo elegido, arriba: con menús grandes no hay que buscarlo
      const lista = caja.querySelector('.opciones-tabla');
      lista.prepend(...[...lista.children].filter((f) => f.querySelector('[data-sub=on]').checked));
      document.getElementById('grupos-nuevos').appendChild(nodo);
    };
    const zona = document.getElementById('grupos-nuevos');
    // Solo viajan los productos marcados: con menús grandes el formulario pasaría el límite de campos de PHP
    zona.addEventListener('change', (e) => {
      if (e.target.dataset.sub !== 'on') return;
      e.target.closest('.opcion-fila').querySelectorAll('[data-sub=recargo], [data-def]').forEach((x) => { x.disabled = !e.target.checked; });
    });
    const plano = (t) => t.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    zona.addEventListener('input', (e) => {
      if (!e.target.classList.contains('filtro-op')) return;
      const q = plano(e.target.value.trim());
      e.target.closest('fieldset').querySelectorAll('.opcion-fila').forEach((f) => {
        f.hidden = q !== '' && !plano(f.dataset.nombre).includes(q) && !f.querySelector('[data-sub=on]').checked;
      });
    });
    zona.addEventListener('click', (e) => { if (e.target.closest('.quitar-grupo')) e.target.closest('fieldset').remove(); });
    document.getElementById('agregar-grupo').addEventListener('click', () => agregar());
    const previos = <?= json_encode(array_values($f['grupos'] ?? []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    if (previos.length) previos.forEach((g) => agregar(g)); else agregar();
  })();
</script>
<?php layout_fin(); ?>
