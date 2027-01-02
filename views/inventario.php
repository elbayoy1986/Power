<?php
use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Inventario\Unidades;
use App\Support\Auth;

$inv = new InventarioService($db);
$recetas = new RecetasService($db, $inv);
$tiendaId = Auth::tiendaId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $plato = str_starts_with((string) ($_POST['producto_id'] ?? ''), 'plato:') ? (int) substr($_POST['producto_id'], 6) : 0;
    $pid = $plato ? 0 : (int) ($_POST['producto_id'] ?? 0);
    // Las cantidades se escriben en la unidad del artículo (libras, onzas...) y se guardan en la unidad base
    $st = $db->prepare('SELECT unidad_ver FROM productos WHERE id = ?');
    $st->execute([$pid]);
    $u = (string) ($st->fetchColumn() ?: 'u');
    $base = fn (string $campo) => Unidades::aBase(Unidades::leerNumero($_POST[$campo] ?? ''), $u);
    try {
        $db->beginTransaction();
        switch ($_POST['accion'] ?? '') {
            case 'minimo':
                $inv->actualizarMinimo($tiendaId, $pid, $base('minimo'));
                $msg = 'Mínimo actualizado.';
                break;
            case 'ajuste':
                if ($plato) {
                    if (($_POST['tipo'] ?? '') !== 'MERMA') {
                        throw new DomainException('Un plato con receta no lleva existencia: regístrelo como merma, o ajuste sus ingredientes.');
                    }
                    $costo = $recetas->botarPlato($tiendaId, $plato, Unidades::leerNumero($_POST['cantidad'] ?? ''), $_POST['motivo'] ?? '', $usuario['id']);
                    $msg = 'Merma registrada: salieron los ingredientes del plato' . ($costo !== null ? ' (' . lps($costo) . ')' : '') . '.';
                    break;
                }
                $cant = $base('cantidad') * (($_POST['sentido'] ?? '+') === '-' ? -1 : 1);
                $inv->ajustar($tiendaId, $pid, $_POST['tipo'] ?? 'AJUSTE', $cant, $_POST['motivo'] ?? '', $usuario['id']);
                $msg = 'Ajuste registrado en el kárdex.';
                break;
            case 'traslado':
                $inv->trasladar($tiendaId, (int) $_POST['destino'], $pid, $base('cantidad'), $usuario['id']);
                $msg = 'Traslado registrado.';
                break;
            default:
                throw new DomainException('Acción desconocida.');
        }
        $db->commit();
        redirigir('inventario' . ($pid ? '&kardex=' . $pid : ''), $msg);
    } catch (DomainException $e) {
        $db->rollBack();
        redirigir('inventario' . ($pid ? '&kardex=' . $pid : ''), $e->getMessage(), true);
    }
}

$buscar = trim($_GET['q'] ?? '');
$filas = $inv->existencias($tiendaId, $buscar);
$valorTotal = array_sum(array_column($filas, 'valor'));
$bajos = count(array_filter($filas, fn ($f) => $f['bajo_minimo']));
$kardexId = (int) ($_GET['kardex'] ?? 0);
$kardex = $kardexId ? $inv->kardex($tiendaId, $kardexId) : [];
$kProd = $kardexId ? $db->query('SELECT nombre, sku, unidad_ver FROM productos WHERE id = ' . $kardexId)->fetch() : null;
$st = $db->prepare('SELECT id, nombre FROM tiendas WHERE activa = 1 AND id <> ?');
$st->execute([$tiendaId]);
$otras = $st->fetchAll();
$tiendaNombre = $db->query('SELECT nombre FROM tiendas WHERE id = ' . $tiendaId)->fetchColumn();
$articulos = $buscar === '' ? $filas : $inv->existencias($tiendaId); // los formularios no dependen de la búsqueda
$opciones = implode('', array_map(fn ($f) => '<option value="' . $f['id'] . '" data-u="' . e($f['unidad_ver']) . '"' . ((int) $f['id'] === $kardexId ? ' selected' : '') . '>'
    . e($f['nombre']) . ' (hay ' . e(Unidades::fmt($f['existencia'], $f['unidad_ver'])) . ')</option>', $articulos));
$platos = implode('', array_map(fn ($f) => '<option value="plato:' . (int) $f['id'] . '" data-u="platos">' . e($f['nombre']) . '</option>',
    array_filter($recetas->lista($tiendaId), fn ($f) => $f['tipo'] === 'VENTA' && $f['con_receta'])));
$tipos = ['VENTA' => 'Venta', 'COMPRA' => 'Compra', 'ENTRADA' => 'Entrada', 'AJUSTE' => 'Ajuste', 'MERMA' => 'Merma',
    'TRASLADO_SALIDA' => 'Traslado sale', 'TRASLADO_ENTRADA' => 'Traslado entra', 'PRODUCCION_SALIDA' => 'Se usó en una tanda', 'PRODUCCION_ENTRADA' => 'Tanda preparada'];

require __DIR__ . '/_layout.php';
layout_inicio('Inventario', 'inventario', $db);
?>
<h1>Inventario · <?= e($tiendaNombre) ?></h1>
<div class="kpis">
  <div class="kpi"><span>Artículos con existencia</span><b><?= count($filas) ?></b></div>
  <div class="kpi"><span>Bajo mínimo</span><b class="<?= $bajos ? 'mal-txt' : '' ?>"><?= $bajos ?></b></div>
  <div class="kpi"><span>Valor al costo (sin ISV)</span><b><?= lps((int) $valorTotal) ?></b></div>
</div>

<div class="columnas ancha">
  <section>
    <form method="get" class="fila buscar">
      <input type="hidden" name="p" value="inventario">
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar artículo o SKU" aria-label="Buscar" id="buscar-inv">
      <button class="btn"><i class="bi bi-search" aria-hidden="true"></i> Buscar</button>
    </form>
    <div class="tabla-scroll"><table class="tabla apilada">
      <thead><tr><th>Artículo</th><th class="num">Existencia</th><th class="num">Mínimo</th><th class="num">Costo prom.</th><th class="num">Valor</th></tr></thead>
      <tbody>
      <?php foreach ($filas as $f): ?>
        <tr>
          <td class="titulo"><a href="index.php?p=inventario&kardex=<?= (int) $f['id'] ?>#kardex"><b><?= e($f['nombre']) ?></b></a><br>
            <span class="tenue mono chico"><?= e($f['sku']) ?></span>
            <?php if ($f['bajo_minimo']): ?><span class="pill mal"><?= $f['tipo'] === 'PREPARACION' ? 'Preparar' : 'Reponer' ?></span><?php endif; ?></td>
          <td class="num <?= (float) $f['existencia'] < 0 ? 'mal-txt' : '' ?>" data-l="Existencia"><?= e(Unidades::fmt($f['existencia'], $f['unidad_ver'])) ?></td>
          <td class="num" data-l="Mínimo">
            <form method="post" class="en-linea mini">
              <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="minimo">
              <input type="hidden" name="producto_id" value="<?= (int) $f['id'] ?>">
              <input name="minimo" value="<?= e(Unidades::num($f['minimo'], $f['unidad_ver'])) ?>" inputmode="decimal" aria-label="Mínimo de <?= e($f['nombre']) ?> en <?= e($f['unidad_ver']) ?>" class="corto" onchange="this.form.submit()">
            </form>
          </td>
          <td class="num" data-l="Costo prom."><?= (float) $f['costo_promedio'] > 0 ? lps($f['costo_promedio'] * Unidades::factor($f['unidad_ver'])) . ($f['unidad_ver'] === 'u' ? '' : ' / ' . e($f['unidad_ver'])) : '<span class="tenue">Sin costo</span>' ?></td>
          <td class="num" data-l="Valor"><?= lps((int) $f['valor']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$filas): ?><tr><td colspan="5" class="titulo tenue">Nada que mostrar. Agregue sus ingredientes en Ingredientes, o sus productos en Productos, y cárguelos con una compra.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <p class="tenue chico">La existencia baja sola al cobrar: el producto, o los ingredientes de su receta. Sube al recibir compras y al registrar tandas. Cambie el mínimo y presione Enter.</p>
  </section>

  <div>
    <section class="tarjeta">
      <h2>Ajuste o merma</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="ajuste">
        <label>Artículo <select name="producto_id" required id="aj-prod"><optgroup label="Con existencia"><?= $opciones ?></optgroup><?php if ($platos): ?><optgroup label="Platos: se botan sus ingredientes" id="aj-platos"><?= $platos ?></optgroup><?php endif; ?></select></label>
        <div class="fila">
          <label>Tipo <select name="tipo" id="aj-tipo">
            <option value="MERMA">Merma (vencido, dañado, devuelto)</option><option value="AJUSTE">Ajuste de existencia</option></select></label>
          <label>Sentido <select name="sentido" id="aj-sentido"><option value="+">Sumar (+)</option><option value="-">Restar (−)</option></select></label>
          <label>Cantidad (<span id="aj-u">u</span>) <input name="cantidad" inputmode="decimal" required id="aj-cant"></label>
        </div>
        <label>Motivo <input name="motivo" required maxlength="100" placeholder="Se venció, plato devuelto…" id="aj-motivo"></label>
        <button class="btn primario"><i class="bi bi-sliders" aria-hidden="true"></i> Registrar</button>
        <p class="tenue chico">Para contar todo de una vez use <a href="index.php?p=conteo">Conteo físico</a>.</p>
      </form>
    </section>

    <?php if ($otras): ?>
    <section class="tarjeta">
      <h2>Traslado a otra tienda</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="traslado">
        <label>Artículo <select name="producto_id" required id="tr-prod"><?= $opciones ?></select></label>
        <div class="fila">
          <label>Destino <select name="destino" id="tr-dest"><?php foreach ($otras as $o): ?><option value="<?= $o['id'] ?>"><?= e($o['nombre']) ?></option><?php endforeach; ?></select></label>
          <label>Cantidad (<span id="tr-u">u</span>) <input name="cantidad" inputmode="decimal" required id="tr-cant"></label>
        </div>
        <button class="btn"><i class="bi bi-truck" aria-hidden="true"></i> Trasladar</button>
        <p class="tenue chico">Sale de <?= e($tiendaNombre) ?> y entra en el destino al costo promedio de origen.</p>
      </form>
    </section>
    <?php endif; ?>
  </div>
</div>

<?php if ($kProd): ?>
<section class="tarjeta" id="kardex">
  <h2>Kárdex · <?= e($kProd['nombre']) ?> <small class="tenue mono"><?= e($kProd['sku']) ?></small></h2>
  <div class="tabla-scroll"><table class="tabla">
    <thead><tr><th>Fecha</th><th>Movimiento</th><th>Referencia</th><th>Usuario</th><th class="num">Cantidad</th><th class="num">Costo</th><th class="num">Saldo</th></tr></thead>
    <tbody>
    <?php foreach ($kardex as $m): ?>
      <tr>
        <td><?= e(date('d/m/Y H:i', strtotime($m['fecha']))) ?></td>
        <td><?= e($tipos[$m['tipo']] ?? $m['tipo']) ?><?= $m['motivo'] ? '<br><small class="tenue">' . e($m['motivo']) . '</small>' : '' ?></td>
        <td class="chico"><?= e($m['referencia']) ?></td>
        <td class="chico"><?= e($m['usuario'] ?? '—') ?></td>
        <td class="num <?= (float) $m['cantidad'] < 0 ? 'mal-txt' : 'ok-txt' ?>"><?= (float) $m['cantidad'] > 0 ? '+' : '' ?><?= e(Unidades::fmt($m['cantidad'], $kProd['unidad_ver'])) ?></td>
        <td class="num"><?= $m['costo_unitario'] !== null ? lps($m['costo_unitario'] * Unidades::factor($kProd['unidad_ver'])) : '' ?></td>
        <td class="num"><b><?= e(Unidades::fmt($m['saldo'], $kProd['unidad_ver'])) ?></b></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$kardex): ?><tr><td colspan="7" class="tenue">Sin movimientos.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>
<?php endif; ?>
<script>
  (() => {
    const $ = (id) => document.getElementById(id);
    const unidad = (s, e) => { if (s && $(e)) $(e).textContent = s.selectedOptions[0]?.dataset.u || 'u'; };
    const ver = () => {
      const merma = $('aj-tipo').value === 'MERMA';
      $('aj-sentido').disabled = merma;
      if ($('aj-platos')) {
        $('aj-platos').disabled = !merma;
        if (!merma && $('aj-prod').value.startsWith('plato:')) $('aj-prod').selectedIndex = 0;
      }
      unidad($('aj-prod'), 'aj-u'); unidad($('tr-prod'), 'tr-u');
    };
    document.addEventListener('change', (e) => { if (['aj-tipo', 'aj-prod', 'tr-prod'].includes(e.target.id)) ver(); });
    ver();
  })();
</script>
<?php layout_fin(); ?>
