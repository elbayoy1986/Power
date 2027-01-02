<?php
use App\Inventario\IngredientesService;
use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Inventario\Unidades;
use App\Support\Auth;

$inv = new InventarioService($db);
$recetas = new RecetasService($db, $inv);
$servicio = new IngredientesService($db, $inv, $recetas);
$tiendaId = Auth::tiendaId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['alternar'])) {
            $servicio->alternar((int) $_POST['alternar']);
            redirigir('ingredientes', 'Estado del ingrediente actualizado.');
        }
        if (($_POST['accion'] ?? '') === 'importar') {
            $csv = !empty($_FILES['archivo']['tmp_name']) && is_uploaded_file($_FILES['archivo']['tmp_name'])
                ? (string) file_get_contents($_FILES['archivo']['tmp_name']) : (string) ($_POST['csv'] ?? '');
            $r = $servicio->importarCsv($csv);
            redirigir('ingredientes', "Carga lista: {$r['creados']} creados, {$r['actualizados']} actualizados.");
        }
        $id = $servicio->guardar($_POST, $tiendaId);
        $nombre = trim($_POST['nombre']);
        if (($_POST['tipo'] ?? '') === 'PREPARACION') {
            redirigir('recetas&id=' . $id, "\"$nombre\" guardado. Ahora escriba qué lleva cada tanda.");
        }
        redirigir('ingredientes', "\"$nombre\" guardado." . (empty($_POST['id']) ? ' Ya puede comprarlo y agregarlo a sus recetas.' : ''));
    } catch (DomainException $e) {
        $_SESSION['form_ingrediente'] = $_POST;
        redirigir('ingredientes' . (!empty($_POST['id']) ? '&editar=' . (int) $_POST['id'] : ''), $e->getMessage(), true);
    }
}

$buscar = trim($_GET['q'] ?? '');
$filas = $servicio->lista($tiendaId, $buscar);
$editar = !empty($_GET['editar']) ? (array_column($buscar === '' ? $filas : $servicio->lista($tiendaId), null, 'id')[(int) $_GET['editar']] ?? null) : null;
$f = $_SESSION['form_ingrediente'] ?? ($editar ? [
    'id' => $editar['id'], 'sku' => $editar['sku'], 'nombre' => $editar['nombre'], 'tipo' => $editar['tipo'], 'unidad_ver' => $editar['unidad_ver'],
    'minimo' => Unidades::num($editar['minimo'] ?? 0, $editar['unidad_ver']), 'impuesto' => $editar['tipo_impuesto'],
] : ['tipo' => ($_GET['tipo'] ?? '') === 'preparacion' ? 'PREPARACION' : 'INGREDIENTE', 'unidad_ver' => ($_GET['tipo'] ?? '') === 'preparacion' ? 'oz' : 'lb']);
unset($_SESSION['form_ingrediente']);
require __DIR__ . '/_medidas.php';
$ver = isset(Unidades::TODAS[$f['unidad_ver'] ?? '']) ? $f['unidad_ver'] : 'u';
$base = Unidades::base($ver);
$pres = isset($f['presentaciones']) ? array_filter((array) $f['presentaciones'], fn ($p) => isset($p['trae'])) : ($editar ? presentaciones_para_form($editar['presentaciones'], $ver) : [[]]);
$imp = ['EXE' => 'Exento', 'G15' => 'ISV 15%', 'G18' => 'ISV 18%'];

require __DIR__ . '/_layout.php';
layout_inicio('Ingredientes', 'ingredientes', $db);
?>
<h1>Ingredientes</h1>
<div class="columnas ancha">
  <section>
    <form method="get" class="fila buscar">
      <input type="hidden" name="p" value="ingredientes">
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar ingrediente o SKU" aria-label="Buscar" id="buscar-ing">
      <button class="btn"><i class="bi bi-search" aria-hidden="true"></i> Buscar</button>
    </form>
    <div class="tabla-scroll"><table class="tabla apilada">
      <thead><tr><th>Ingrediente</th><th>Se compra como</th><th class="num">Costo</th><th class="num">Mínimo</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($filas as $i): ?>
        <tr class="<?= $i['activo'] ? '' : 'inactivo' ?>">
          <td class="titulo"><a href="index.php?p=ingredientes&editar=<?= (int) $i['id'] ?>#form-ing"><b><?= e($i['nombre']) ?></b></a> <small class="tenue mono"><?= e($i['sku']) ?></small></td>
          <td data-l="Se compra como"><span><?php if ($i['tipo'] === 'PREPARACION'): ?><a href="index.php?p=recetas&id=<?= (int) $i['id'] ?>">Se prepara aquí: ver receta</a>
            <?php else: ?><?= e(implode(', ', array_column($i['presentaciones'], 'nombre')) ?: 'Por ' . Unidades::TODAS[$i['unidad_ver']][2]) ?><?php endif; ?></span></td>
          <td class="num" data-l="Costo"><?= $i['costo'] === null ? '<span class="pill alerta">' . ($i['tipo'] === 'PREPARACION' ? 'Falta su receta' : 'Sin costo') . '</span>' : lps($i['costo'] * Unidades::factor($i['unidad_ver'])) . ' / ' . e($i['unidad_ver']) ?></td>
          <td class="num" data-l="Mínimo"><?= e(Unidades::fmt($i['minimo'] ?? 0, $i['unidad_ver'])) ?></td>
          <td class="num botones" data-l=""><form method="post" class="en-linea"><input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
            <button class="btn texto" name="alternar" value="<?= (int) $i['id'] ?>"><?= $i['activo'] ? 'Desactivar' : 'Activar' ?></button></form></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$filas): ?><tr><td colspan="5" class="titulo tenue"><?= $buscar === '' ? 'Todavía no hay ingredientes. Agregue el primero o cárguelos desde Excel.' : 'Ninguno coincide.' ?></td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <p class="tenue chico">El costo sale de las compras. "Sin costo" se quita al recibir la primera compra, o escribiendo cuánto cuesta hoy.</p>
  </section>

  <div>
    <section class="tarjeta" id="form-ing">
      <h2><?= !empty($f['id']) ? 'Editar ' . e($f['nombre'] ?? '') : 'Nuevo ingrediente' ?></h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
        <?php if (!empty($f['id'])): ?><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><?php endif; ?>
        <label>Nombre <input name="nombre" required maxlength="120" value="<?= e($f['nombre'] ?? '') ?>" placeholder="Carne molida" id="ing-nombre"></label>
        <fieldset class="chips"><legend>¿De dónde sale?</legend>
          <?php foreach (IngredientesService::TIPOS as $k => $t): ?>
            <label><input type="radio" name="tipo" value="<?= $k ?>" <?= ($f['tipo'] ?? 'INGREDIENTE') === $k ? 'checked' : '' ?>> <?= $k === 'PREPARACION' ? 'Se prepara aquí (salsa, masa)' : 'Se compra' ?></label>
          <?php endforeach; ?>
        </fieldset>
        <div class="fila">
          <label>Se mide por <select id="ing-medida"><?php foreach (Unidades::MEDIDAS as $k => $t): ?><option value="<?= $k ?>" <?= $k === $base ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></label>
          <label>Mostrar en <select name="unidad_ver" id="ing-ver"><?= opciones_unidad($base, $ver) ?></select></label>
          <label>Mínimo (<span data-ver-texto><?= e($ver) ?></span>) <input name="minimo" inputmode="decimal" value="<?= e($f['minimo'] ?? '') ?>" placeholder="10" id="ing-min"></label>
        </div>
        <div data-solo-compra>
          <fieldset><legend>Cómo se compra</legend>
            <p class="ayuda" style="margin-top:0">Como viene en la factura del proveedor: nombre, cuánto trae y en qué. Si lo compra por <span data-ver-texto><?= e($ver) ?></span>, déjelo vacío.</p>
            <?php editor_presentaciones($pres, $base, $ver); ?>
          </fieldset>
          <div class="fila">
            <?php if (!$editar || $editar['costo'] === null): ?>
              <label>¿Cuánto cuesta hoy? (L sin ISV) <input name="precio" inputmode="decimal" value="<?= e($f['precio'] ?? '') ?>" placeholder="Opcional" id="ing-precio"></label>
            <?php endif; ?>
            <label>ISV al comprarlo <select name="impuesto" id="ing-imp"><?php foreach ($imp as $k => $t): ?><option value="<?= $k ?>" <?= ($f['impuesto'] ?? 'EXE') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></label>
          </div>
          <?php if (!$editar || $editar['costo'] === null): ?><p class="ayuda">Es el precio de la primera presentación. Sirve para calcular sus recetas antes de registrar una compra.</p><?php endif; ?>
        </div>
        <details class="bloque"><summary>SKU</summary><label>Código para Excel <input name="sku" maxlength="30" class="mono" value="<?= e($f['sku'] ?? '') ?>" placeholder="Se genera solo" id="ing-sku"></label></details>
        <div class="fila">
          <?php if (!empty($f['id'])): ?><a class="btn texto" href="index.php?p=ingredientes">Cancelar</a><?php endif; ?>
          <button class="btn primario" id="ing-ok"><i class="bi bi-check-lg" aria-hidden="true"></i> <span>Guardar ingrediente</span></button>
        </div>
      </form>
    </section>

    <section class="tarjeta">
      <h2>Cargar desde Excel</h2>
      <p class="tenue chico">Guarde su Excel como CSV. Si un ingrediente se compra de dos formas, repita el renglón con la otra presentación. Precio, impuesto y tipo son opcionales. Las recetas se cargan en <a href="index.php?p=recetas#cargar">Recetas</a>.</p>
      <pre class="mono ejemplo-csv">sku,nombre,mostrar_en,minimo,presentacion,trae,unidad,precio,impuesto,tipo
ING-CAR,Carne molida,lb,10,Caja 24 lb,24,lb,2280.00,EXE,
ING-PAN,Pan de hamburguesa,u,24,Bolsa de 8,8,u,40.00,G15,
PRE-SAL,Salsa de la casa,oz,40,,,,,,PREPARACION</pre>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="importar">
        <label>Archivo CSV <input type="file" name="archivo" accept=".csv,text/csv" id="ing-archivo"></label>
        <label>…o pegue el contenido aquí <textarea name="csv" rows="4" class="mono" id="ing-csv"></textarea></label>
        <button class="btn primario"><i class="bi bi-upload" aria-hidden="true"></i> Cargar ingredientes</button>
      </form>
    </section>
  </div>
</div>
<?php layout_fin(['assets/medidas.js']); ?>
