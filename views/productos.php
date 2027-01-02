<?php
use App\Catalogo\ProductosService;
use App\Inventario\IngredientesService;
use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Support\Auth;
use App\Support\Database;

$inv = new InventarioService($db);
$recetas = new RecetasService($db, $inv);
$servicio = new ProductosService($db, $inv, $recetas);
$compraComo = new IngredientesService($db, $inv, $recetas); // presentaciones: "Caja de 24"

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (isset($_POST['alternar'])) {
            $servicio->alternar((int) $_POST['alternar']);
            redirigir('productos', 'Estado del producto actualizado.');
        }
        if (($_POST['accion'] ?? '') === 'importar') {
            $csv = !empty($_FILES['archivo']['tmp_name']) && is_uploaded_file($_FILES['archivo']['tmp_name'])
                ? (string) file_get_contents($_FILES['archivo']['tmp_name'])
                : (string) ($_POST['csv'] ?? '');
            $r = $servicio->importarCsv($csv, $usuario['id']);
            redirigir('productos', "Importación lista: {$r['creados']} creados, {$r['actualizados']} actualizados.");
        }
        $datos = $_POST;
        if (($datos['categoria_id'] ?? '') === 'nueva') {
            unset($datos['categoria_id']);
            $datos['categoria'] = $datos['categoria_nueva'] ?? '';
        }
        $baja = $datos['al_vender'] ?? 'P';
        $id = Database::transaccion($db, function () use ($servicio, $compraComo, $datos, $baja, $usuario): int {
            $id = $servicio->guardar($datos, $usuario['id']);
            if ($baja === 'P') {
                $compraComo->guardarPresentaciones($id, 'UNIDAD', (array) ($datos['presentaciones'] ?? []));
            }
            return $id;
        });
        $nombre = trim($_POST['nombre']);
        if ($baja === 'R' && !$recetas->obtener($id)['ingredientes']) {
            redirigir('recetas&id=' . $id, "\"$nombre\" guardado. Ahora escriba qué lleva.");
        }
        redirigir('productos', "Producto \"$nombre\" guardado." . (empty($_POST['id']) && $baja === 'P' ? ' Ya puede cargar existencias con una compra.' : ''));
    } catch (DomainException $e) {
        $_SESSION['form_producto'] = $_POST;
        redirigir('productos' . (!empty($_POST['id']) ? '&editar=' . (int) $_POST['id'] : ''), $e->getMessage(), true);
    }
}

$buscar = trim($_GET['q'] ?? '');
$st = $db->prepare(
    "SELECT p.*, c.nombre AS categoria, r.producto_id AS receta FROM productos p JOIN categorias c ON c.id = p.categoria_id LEFT JOIN recetas r ON r.producto_id = p.id
     WHERE p.tipo = 'VENTA' AND (? = '' OR p.nombre LIKE ? OR p.sku LIKE ?) ORDER BY p.activo DESC, c.orden, p.nombre"
);
$st->execute([$buscar, "%$buscar%", "%$buscar%"]);
$productos = $st->fetchAll();
$categorias = $db->query('SELECT * FROM categorias ORDER BY orden')->fetchAll();

$editar = null;
if (!empty($_GET['editar'])) {
    $st = $db->prepare('SELECT * FROM productos WHERE id = ? AND tipo = \'VENTA\'');
    $st->execute([(int) $_GET['editar']]);
    $editar = $st->fetch() ?: null;
}
$f = $_SESSION['form_producto'] ?? ($editar ? [
    'id' => $editar['id'], 'sku' => $editar['sku'], 'nombre' => $editar['nombre'], 'categoria_id' => $editar['categoria_id'],
    'precio' => number_format($editar['precio_centavos'] / 100, 2, '.', ''), 'impuesto' => $editar['tipo_impuesto'],
    'vendible_solo' => $editar['vendible_solo'], 'al_vender' => ProductosService::alVender($editar),
] : ['vendible_solo' => 1]);
unset($_SESSION['form_producto']);
$baja = $f['al_vender'] ?? 'P';
$hay = 0.0;
if ($editar) {
    $st = $db->prepare('SELECT COALESCE(SUM(existencia), 0) FROM inventario WHERE producto_id = ?');
    $st->execute([$editar['id']]);
    $hay = (float) $st->fetchColumn();
}
require __DIR__ . '/_medidas.php';
$pres = isset($f['presentaciones']) ? array_filter((array) $f['presentaciones'], fn ($p) => isset($p['trae']))
    : ($editar ? presentaciones_para_form($compraComo->presentaciones()[(int) $editar['id']] ?? [], 'u') : []);
$imp = ['G15' => 'ISV 15%', 'G18' => 'ISV 18%', 'EXE' => 'Exento'];

require __DIR__ . '/_layout.php';
layout_inicio('Productos', 'productos', $db);
?>
<h1>Productos</h1>
<div class="columnas ancha">
  <section>
    <form method="get" class="fila buscar">
      <input type="hidden" name="p" value="productos">
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar por nombre o SKU" aria-label="Buscar" id="buscar-producto">
      <button class="btn"><i class="bi bi-search" aria-hidden="true"></i> Buscar</button>
    </form>
    <div class="tabla-scroll"><table class="tabla apilada">
      <thead><tr><th>Producto</th><th class="num">Precio</th><th>Impuesto</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($productos as $p): ?>
        <tr class="<?= $p['activo'] ? '' : 'inactivo' ?>">
          <td class="titulo"><b><?= e($p['nombre']) ?></b> <span class="tenue mono chico"><?= e($p['sku']) ?></span><small class="tenue"><?= e($p['categoria']) ?>
            <?= $p['vendible_solo'] ? '' : ' · solo en combos' ?></small>
            <?php if (ProductosService::alVender($p) === 'R'): ?><a class="chico" href="index.php?p=recetas&id=<?= (int) $p['id'] ?>"><?= $p['receta'] ? 'Ver receta' : '<span class="pill alerta">Sin receta</span>' ?></a><?php endif; ?></td>
          <td class="num" data-l="Precio"><?= lps($p['precio_centavos']) ?></td>
          <td data-l="Impuesto"><?= e($imp[$p['tipo_impuesto']]) ?></td>
          <td class="num botones" data-l="">
            <a href="index.php?p=productos&editar=<?= (int) $p['id'] ?>">Editar</a>
            <form method="post" class="en-linea"><input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
              <button class="btn texto" name="alternar" value="<?= (int) $p['id'] ?>"><?= $p['activo'] ? 'Desactivar' : 'Activar' ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$productos): ?><tr><td colspan="4" class="titulo tenue">No hay productos que coincidan.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>

  <div>
    <section class="tarjeta" id="form-producto">
      <h2><?= !empty($f['id']) ? 'Editar producto' : 'Nuevo producto' ?></h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
        <?php if (!empty($f['id'])): ?><input type="hidden" name="id" value="<?= (int) $f['id'] ?>"><?php endif; ?>
        <div class="fila">
          <label>SKU <input name="sku" required maxlength="30" value="<?= e($f['sku'] ?? '') ?>" placeholder="HAM-BBQ" class="mono" id="prod-sku"></label>
          <label>Precio de venta (L, con ISV) <input name="precio" required inputmode="decimal" value="<?= e($f['precio'] ?? '') ?>" placeholder="145.00" id="prod-precio"></label>
        </div>
        <label>Nombre <input name="nombre" required maxlength="120" value="<?= e($f['nombre'] ?? '') ?>" placeholder="Hamburguesa BBQ" id="prod-nombre"></label>
        <div class="fila">
          <label>Categoría
            <select name="categoria_id" id="prod-cat" onchange="document.getElementById('cat-nueva').hidden = this.value !== 'nueva'">
              <?php foreach ($categorias as $c): ?><option value="<?= $c['id'] ?>" <?= (int) ($f['categoria_id'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nombre']) ?></option><?php endforeach; ?>
              <option value="nueva">+ Nueva categoría…</option>
            </select>
          </label>
          <label>Impuesto
            <select name="impuesto" id="prod-imp"><?php foreach ($imp as $k => $t): ?><option value="<?= $k ?>" <?= ($f['impuesto'] ?? 'G15') === $k ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
          </label>
        </div>
        <label id="cat-nueva" hidden>Nombre de la nueva categoría <input name="categoria_nueva" id="prod-cat-nueva"></label>
        <fieldset class="chips">
          <label><input type="hidden" name="vendible_solo" value="0"><input type="checkbox" name="vendible_solo" value="1" <?= !empty($f['vendible_solo']) ? 'checked' : '' ?>> Se vende solo (si no, solo dentro de combos)</label>
        </fieldset>
        <fieldset class="al-vender" id="al-vender"><legend>Al vender</legend>
          <?php foreach (ProductosService::AL_VENDER as $k => [$t, $ej]): ?>
            <label><input type="radio" name="al_vender" value="<?= $k ?>" <?= $baja === $k ? 'checked' : '' ?>> <b><?= $t ?></b><small><?= $ej ?></small></label>
          <?php endforeach; ?>
        </fieldset>
        <?php if ($editar && $editar['controla_stock'] && $hay != 0): ?>
          <p class="aviso" id="deja-stock" hidden>Hay <?= e(InventarioService::cant($hay)) ?> en existencia entre todas las tiendas. Al guardar pasan a 0 con un ajuste, y este producto sale de Inventario y de Compras.</p>
        <?php endif; ?>
        <details class="bloque" id="compra-como" <?= $pres ? 'open' : '' ?>><summary>Cómo se compra (opcional)</summary>
          <p class="ayuda">Si viene por caja, anótela aquí: en Compras escribe "2 cajas" y entran 48 unidades.</p>
          <?php editor_presentaciones($pres, 'UNIDAD', 'u'); ?>
        </details>
        <div class="fila">
          <?php if (!empty($f['id'])): ?><a class="btn texto" href="index.php?p=productos">Cancelar</a><?php endif; ?>
          <button class="btn primario" id="prod-ok"><i class="bi bi-check-lg" aria-hidden="true"></i> <span>Guardar producto</span></button>
        </div>
      </form>
    </section>

    <section class="tarjeta">
      <h2>Carga masiva (CSV / Excel)</h2>
      <p class="tenue chico">Guarde su Excel como CSV. Si el SKU ya existe se actualiza; si no, se crea. Si una fila tiene error no se importa nada y se le indica qué corregir. En controla_stock escriba 1 si baja el producto y 0 si baja su receta; volver a cargar el menú no borra recetas.</p>
      <pre class="mono ejemplo-csv">sku,nombre,categoria,precio,impuesto,vendible_solo,controla_stock,minimo
HAM-BBQ,Hamburguesa BBQ,Hamburguesas,145.00,G15,1,0,
CER-IMP,Cerveza Importada,Cervezas,75.00,G18,1,1,24
SAL-EXT,Salsa extra,Acompañantes,10.00,G15,0,0,</pre>
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
        <input type="hidden" name="accion" value="importar">
        <label>Archivo CSV <input type="file" name="archivo" accept=".csv,text/csv" id="csv-archivo"></label>
        <label>…o pegue el contenido aquí <textarea name="csv" rows="5" class="mono" id="csv-texto" placeholder="sku,nombre,categoria,precio,impuesto"></textarea></label>
        <button class="btn primario"><i class="bi bi-upload" aria-hidden="true"></i> Importar</button>
      </form>
    </section>
  </div>
</div>
<script>
  // "Al vender": avisa qué pasa con la existencia y a dónde lleva el botón
  (() => {
    const con = <?= json_encode($editar ? (bool) $recetas->obtener((int) $editar['id'])['ingredientes'] : false) ?>;
    const ver = () => {
      const v = document.querySelector('[name=al_vender]:checked').value, aviso = document.getElementById('deja-stock');
      if (aviso) aviso.hidden = v === 'P';
      document.getElementById('compra-como').hidden = v !== 'P';
      document.querySelector('#prod-ok span').textContent = v === 'R' && !con ? 'Guardar y armar receta' : 'Guardar producto';
    };
    document.getElementById('al-vender').addEventListener('change', ver);
    ver();
  })();
</script>
<?php layout_fin(['assets/medidas.js']); ?>
