<?php
use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Inventario\Unidades;
use App\Support\Auth;
use App\Support\Parametros;

$recetas = new RecetasService($db, new InventarioService($db));
$tiendaId = Auth::tiendaId();
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($_POST['accion'] ?? '') === 'importar') {
            $csv = !empty($_FILES['archivo']['tmp_name']) && is_uploaded_file($_FILES['archivo']['tmp_name'])
                ? (string) file_get_contents($_FILES['archivo']['tmp_name']) : (string) ($_POST['csv'] ?? '');
            $r = $recetas->importarCsv($csv, $usuario['id']);
            redirigir('recetas', "Carga lista: {$r['recetas']} recetas. Desde la próxima venta bajan sus ingredientes.");
        }
        $recetas->guardar($id, $_POST, $usuario['id']);
        $p = $recetas->obtener($id);
        redirigir('recetas', $p['ingredientes']
            ? "Receta de {$p['nombre']} guardada." . ($p['tipo'] === 'VENTA' ? ' Desde la próxima venta bajan sus ingredientes.' : ' Regístrela en Producción cada vez que la cocina haga una tanda.')
            : "{$p['nombre']} quedó sin receta: al venderlo no baja nada.");
    } catch (DomainException $e) {
        $_SESSION['form_receta'] = $_POST;
        redirigir('recetas' . ($id ? '&id=' . $id : ''), $e->getMessage(), true);
    }
}

$meta = Parametros::entero('costo_meta');
$lista = $recetas->lista($tiendaId);
$plato = $id ? $recetas->obtener($id) : null;
$tiendaNombre = (string) $db->query('SELECT nombre FROM tiendas WHERE id = ' . $tiendaId)->fetchColumn();
require __DIR__ . '/_medidas.php';
require __DIR__ . '/_layout.php';

// ---------- Editor ----------
if ($plato):
    $esPrep = $plato['tipo'] === 'PREPARACION';
    $f = $_SESSION['form_receta'] ?? null;
    unset($_SESSION['form_receta']);
    $rinde = $f['rinde'] ?? ($esPrep && $plato['rendimiento'] ? Unidades::num($plato['rendimiento'], $plato['unidad_ver']) : '');
    $st = $db->prepare("SELECT p.id, p.nombre, p.tipo, p.unidad_base, p.unidad_ver, COALESCE(i.existencia, 0) AS hay FROM productos p LEFT JOIN inventario i ON i.producto_id = p.id AND i.tienda_id = ?
        WHERE p.activo = 1 AND p.controla_stock = 1 AND p.id <> ? ORDER BY p.nombre");
    $st->execute([$tiendaId, $id]);
    $articulos = $st->fetchAll();
    $costos = $recetas->costos($tiendaId);
    $st = $db->prepare('SELECT COALESCE(pt.precio_centavos, p.precio_centavos) FROM productos p LEFT JOIN precios_tienda pt ON pt.producto_id = p.id AND pt.tienda_id = ? WHERE p.id = ?');
    $st->execute([$tiendaId, $id]);
    $precio = (int) $st->fetchColumn();
    $otras = array_values(array_filter($lista, fn ($x) => $x['con_receta'] && (int) $x['id'] !== $id));
    $datos = [
        'unidades' => Unidades::TODAS, 'meta' => $meta, 'prep' => $esPrep, 'ver' => $plato['unidad_ver'], 'precio' => $precio,
        'sinIsv' => RecetasService::sinIsv($precio, $plato['tipo_impuesto']), 'hay' => (float) ($db->query("SELECT existencia FROM inventario WHERE tienda_id = $tiendaId AND producto_id = $id")->fetchColumn() ?: 0),
        'articulos' => array_map(fn ($a) => ['id' => (int) $a['id'], 'nombre' => $a['nombre'], 'grupo' => $a['tipo'], 'medida' => $a['unidad_base'], 'ver' => $a['unidad_ver'],
            'costo' => $costos[(int) $a['id']] ?? null, 'hay' => (float) $a['hay']], $articulos),
        'renglones' => array_values($f['ingredientes'] ?? $plato['ingredientes']),
        'copiar' => array_column(array_map(fn ($x) => ['id' => (int) $x['id'], 'r' => $recetas->obtener((int) $x['id'])['ingredientes']], $otras), 'r', 'id'),
    ];
    layout_inicio($plato['nombre'] . ' · Receta', 'recetas', $db); ?>
<p class="migas"><a href="index.php?p=recetas">Recetas</a> / <?= e($plato['nombre']) ?></p>
<h1><?= e($plato['nombre']) ?> <small class="tenue mono"><?= e($plato['sku']) ?></small></h1>
<?php if ($plato['controla_stock'] && !$esPrep): $hay = (float) $datos['hay']; ?>
  <p class="aviso"><?= e($plato['nombre']) ?> todavía baja como producto<?= $hay ? ': hay ' . e(Unidades::fmt($hay, 'u')) . ' en existencia' : '' ?>. Al guardar la receta deja de llevar existencia<?= $hay ? ' (pasa a 0 con el ajuste "Pasa a receta")' : '' ?> y desde la próxima venta bajan sus ingredientes.</p>
<?php elseif ($plato['sin_material']): ?>
  <p class="aviso">Este producto está marcado "No baja nada". Al guardar la receta empieza a bajar sus ingredientes.</p>
<?php endif; ?>
<?php if (!$articulos): ?>
  <p class="aviso">Primero agregue lo que lleva este plato en <a href="index.php?p=ingredientes">Ingredientes</a>.</p>
<?php endif; ?>
<form method="post" class="receta-cols" id="form-receta">
  <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="id" value="<?= $id ?>">
  <section class="tarjeta">
    <?php if ($esPrep): ?>
      <div class="fila">
        <label>Cada tanda rinde <input name="rinde" id="rinde" inputmode="decimal" required value="<?= e($rinde) ?>" placeholder="80"></label>
        <label>Unidad <select name="rinde_unidad" id="rinde-u"><?= opciones_unidad($plato['unidad_base'], (string) ($f['rinde_unidad'] ?? $plato['unidad_ver'])) ?></select></label>
      </div>
    <?php endif; ?>
    <div class="tabla-scroll"><table class="tabla apilada renglones">
      <thead><tr><th>Ingrediente</th><th class="num">Cantidad limpia</th><th>Unidad</th><th class="num">Se pierde %</th><th class="num">Costo</th><th></th></tr></thead>
      <tbody id="renglones"></tbody>
    </table></div>
    <p class="tenue" id="vacia" hidden>Todavía no lleva nada. Agregue su primer ingrediente<?= $otras ? ' o copie otra receta' : '' ?>.</p>
    <div class="acciones" style="margin-top:.8rem">
      <button type="button" class="btn" id="agregar" <?= $articulos ? '' : 'disabled' ?>><i class="bi bi-plus-lg" aria-hidden="true"></i> Agregar ingrediente</button>
      <?php if ($otras): ?><select id="copiar" aria-label="Copiar de otra receta" style="width:auto;max-width:100%"><option value="">Copiar de otra receta…</option>
        <?php foreach ($otras as $o): ?><option value="<?= (int) $o['id'] ?>"><?= e($o['nombre']) ?></option><?php endforeach; ?></select><?php endif; ?>
    </div>
    <p class="ayuda" style="margin-top:.8rem">"Cantidad limpia" es lo que va en el plato. "Se pierde" es lo que se bota al pelar o limpiar: con 25 %, para 6 oz de papa salen 8.</p>
    <label>Notas para cocina <input name="notas" maxlength="500" id="notas" value="<?= e($f['notas'] ?? $plato['notas'] ?? '') ?>" placeholder="Carne a la plancha, 3 minutos por lado"></label>
    <div class="acciones"><button class="btn primario" id="guardar"><i class="bi bi-check-lg" aria-hidden="true"></i> Guardar receta</button><a class="btn texto" href="index.php?p=recetas">Volver</a></div>
    <?php if ($plato['actualizada_en']): ?><p class="tenue chico">Última vez: <?= e(date('d/m/Y H:i', strtotime($plato['actualizada_en']))) ?><?= $plato['actualizada_por'] ? ' por ' . e($plato['actualizada_por']) : '' ?>. Las facturas ya emitidas conservan el costo de su día.</p><?php endif; ?>
  </section>
  <aside class="tarjeta resumen" id="resumen" aria-live="polite"></aside>
</form>
<script>window.RECETA = <?= json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<?php layout_fin(['assets/recetas.js']);
    return;
endif;

// ---------- Lista ----------
$q = trim($_GET['q'] ?? '');
$filtro = in_array($_GET['ver'] ?? '', ['con', 'sin'], true) ? $_GET['ver'] : 'todos';
$platos = array_values(array_filter($lista, fn ($p) => $p['tipo'] === 'VENTA'));
$preps = array_values(array_filter($lista, fn ($p) => $p['tipo'] === 'PREPARACION'));
$con = array_filter($platos, fn ($p) => $p['con_receta']);
$pct = fn ($p) => $p['costo'] !== null && $p['precio_sin_isv'] > 0 ? round($p['costo'] / $p['precio_sin_isv'] * 100, 1) : null;
$caros = count(array_filter($con, fn ($p) => $pct($p) > $meta));
$pocos = count(array_filter($con, fn ($p) => $p['alcanza'] !== null && $p['alcanza'] < 20));
$st = $db->query("SELECT COUNT(*) FROM productos WHERE tipo = 'VENTA' AND activo = 1 AND controla_stock = 1");
$conExistencia = (int) $st->fetchColumn();
$visibles = array_filter($platos, fn ($p) => ($filtro === 'todos' || ($filtro === 'con') === $p['con_receta'])
    && ($q === '' || mb_stripos($p['nombre'] . ' ' . $p['sku'] . ' ' . $p['categoria'], $q) !== false));
unset($_SESSION['form_receta']);
layout_inicio('Recetas', 'recetas', $db);
?>
<div class="fila-entre"><h1>Recetas</h1><small class="tenue">Costos y existencia de <?= e($tiendaNombre) ?></small></div>
<div class="kpis tres">
  <div class="kpi"><span>Platos con receta</span><b><?= count($con) ?> de <?= count($platos) ?></b></div>
  <div class="kpi"><span>Cuestan más de <?= $meta ?> %</span><b class="<?= $caros ? 'mal-txt' : '' ?>"><?= $caros ?></b></div>
  <div class="kpi"><span>Alcanzan para menos de 20</span><b><?= $pocos ?></b></div>
</div>
<section>
  <form method="get" class="fila buscar">
    <input type="hidden" name="p" value="recetas">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Buscar plato" aria-label="Buscar plato" id="buscar-receta">
    <select name="ver" aria-label="Mostrar" style="width:auto" onchange="this.form.submit()"><?php foreach (['todos' => 'Todos', 'con' => 'Con receta', 'sin' => 'Sin receta'] as $k => $t): ?><option value="<?= $k ?>" <?= $filtro === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
  </form>
  <div class="tabla-scroll"><table class="tabla apilada">
    <thead><tr><th>Plato</th><th class="num">Costo</th><th class="num">Precio sin ISV</th><th class="num">Costo %</th><th class="num">Queda</th><th class="num">Alcanza para</th></tr></thead>
    <tbody>
    <?php foreach ($visibles as $p): $x = $pct($p); ?>
      <tr>
        <td class="titulo"><a href="index.php?p=recetas&id=<?= (int) $p['id'] ?>"><b><?= e($p['nombre']) ?></b></a><small class="tenue"><?= e($p['categoria']) ?></small></td>
        <td class="num" data-l="Costo"><?= $p['costo'] !== null ? lps($p['costo']) : '<span class="pill alerta">' . ($p['con_receta'] ? 'Falta un costo' : 'Sin receta') . '</span>' ?></td>
        <td class="num" data-l="Precio sin ISV"><?= lps($p['precio_sin_isv']) ?></td>
        <td class="num" data-l="Costo %"><?= $x !== null ? pill_costo($p['costo'], $p['precio_sin_isv'], $meta) : '' ?></td>
        <td class="num" data-l="Queda"><?= $x !== null ? lps($p['precio_sin_isv'] - $p['costo']) : '' ?></td>
        <td class="num" data-l="Alcanza para"><?php if ($p['alcanza'] !== null): ?><span><b><?= number_format($p['alcanza']) ?></b><small class="tenue">por <?= e(mb_strtolower($p['por'])) ?></small></span><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$visibles): ?><tr><td colspan="6" class="titulo tenue"><?= $platos ? 'Ningún plato coincide.' : 'Ningún producto baja por receta todavía. En Productos, edite un plato y elija "Baja su receta".' ?></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?php if ($conExistencia): ?><p class="tenue chico"><?= $conExistencia ?> productos no aparecen porque se venden como se compran y bajan ellos mismos (agua, cerveza). Para pasar uno a receta, edítelo en <a href="index.php?p=productos">Productos</a> y elija "Baja su receta".</p><?php endif; ?>
</section>

<div class="columnas" style="margin-top:1rem">
  <section class="tarjeta">
    <div class="fila-entre"><h2>Preparaciones</h2><a class="btn" href="index.php?p=ingredientes&tipo=preparacion#form-ing"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nueva preparación</a></div>
    <div class="tabla-scroll"><table class="tabla apilada">
      <thead><tr><th>Preparación</th><th class="num">Sale por tanda</th><th class="num">Costo</th><th class="num">Hay</th></tr></thead>
      <tbody>
      <?php foreach ($preps as $p): $u = $p['unidad_ver']; ?>
        <tr><td class="titulo"><a href="index.php?p=recetas&id=<?= (int) $p['id'] ?>"><b><?= e($p['nombre']) ?></b></a></td>
          <td class="num" data-l="Sale por tanda"><?= $p['con_receta'] ? e(Unidades::fmt($p['rendimiento'], $u)) : '<span class="pill alerta">Sin receta</span>' ?></td>
          <td class="num" data-l="Costo"><?= $p['costo'] !== null ? lps($p['costo'] * Unidades::factor($u)) . ' / ' . e($u) : '' ?></td>
          <td class="num <?= $p['existencia'] < 0 ? 'mal-txt' : '' ?>" data-l="Hay"><?= e(Unidades::fmt($p['existencia'], $u)) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$preps): ?><tr><td colspan="4" class="titulo tenue">Salsas, masas o carnes sazonadas que la cocina hace por tandas.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>
  <section class="tarjeta" id="cargar">
    <h2>Cargar recetas desde Excel</h2>
    <p class="tenue chico">Un renglón por ingrediente. Plato e ingrediente pueden ser el SKU o el nombre exacto. Cada plato del archivo reemplaza su receta completa; los demás quedan igual. "rinde" solo va en preparaciones.</p>
    <pre class="mono ejemplo-csv">plato,ingrediente,cantidad,unidad,se_pierde,rinde,rinde_unidad
HAM-CLA,ING-PAN,1,u,0,,
HAM-CLA,ING-CAR,4,oz,0,,
PRE-SAL,ING-MAY,3,lb,0,80,oz</pre>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="importar">
      <label>Archivo CSV <input type="file" name="archivo" accept=".csv,text/csv" id="rec-archivo"></label>
      <label>…o pegue el contenido aquí <textarea name="csv" rows="4" class="mono" id="rec-csv"></textarea></label>
      <button class="btn primario"><i class="bi bi-upload" aria-hidden="true"></i> Cargar recetas</button>
    </form>
  </section>
</div>
<?php layout_fin(); ?>
