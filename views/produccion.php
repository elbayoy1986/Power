<?php
use App\Inventario\InventarioService;
use App\Inventario\RecetasService;
use App\Inventario\Unidades;
use App\Support\Auth;

$recetas = new RecetasService($db, new InventarioService($db));
$tiendaId = Auth::tiendaId();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $p = $recetas->obtener((int) ($_POST['producto_id'] ?? 0)) ?? throw new DomainException('Elija una preparación.');
        $salio = Unidades::aBase(Unidades::leerNumero($_POST['salio'] ?? ''), $p['unidad_ver']);
        $r = $recetas->producir($tiendaId, (int) $p['id'], Unidades::leerNumero($_POST['tandas'] ?? ''), $salio, (string) ($_POST['nota'] ?? ''), $usuario['id']);
        redirigir('produccion', "Tanda de {$p['nombre']} registrada: entraron " . Unidades::fmt($salio, $p['unidad_ver']) . '.'
            . ($r['cortos'] ? ' Quedó en negativo: ' . implode(', ', $r['cortos']) . '. Registre la compra que falta o haga un conteo.' : ''));
    } catch (DomainException $e) {
        $_SESSION['form_tanda'] = $_POST;
        redirigir('produccion', $e->getMessage(), true);
    }
}
$f = $_SESSION['form_tanda'] ?? [];
unset($_SESSION['form_tanda']);

$preps = array_values(array_filter($recetas->lista($tiendaId), fn ($p) => $p['tipo'] === 'PREPARACION'));
$listas = array_values(array_filter($preps, fn ($p) => $p['con_receta']));
$costos = $recetas->costos($tiendaId);
$porUnidad = [];
foreach ($listas as $p) {
    $st = $db->prepare('SELECT x.ingrediente_id AS id, a.nombre, a.unidad_ver, x.cantidad / (1 - x.merma_pct / 100) AS gasta, COALESCE(i.existencia, 0) AS hay
        FROM receta_ingredientes x JOIN productos a ON a.id = x.ingrediente_id LEFT JOIN inventario i ON i.producto_id = a.id AND i.tienda_id = ? WHERE x.receta_id = ? ORDER BY x.id');
    $st->execute([$tiendaId, $p['id']]);
    $porUnidad[(int) $p['id']] = [
        'ver' => $p['unidad_ver'], 'rinde' => (float) $p['rendimiento'], 'hay' => (float) $p['existencia'],
        'gasta' => array_map(fn ($i) => ['nombre' => $i['nombre'], 'ver' => $i['unidad_ver'], 'n' => (float) $i['gasta'], 'hay' => (float) $i['hay'], 'costo' => $costos[(int) $i['id']] ?? null], $st->fetchAll()),
    ];
}
$st = $db->prepare('SELECT r.*, p.nombre, p.unidad_ver, u.nombre AS usuario FROM producciones r JOIN productos p ON p.id = r.producto_id JOIN usuarios u ON u.id = r.usuario_id
    WHERE r.tienda_id = ? ORDER BY r.id DESC LIMIT 20');
$st->execute([$tiendaId]);
$tandas = $st->fetchAll();

require __DIR__ . '/_medidas.php';
require __DIR__ . '/_layout.php';
layout_inicio('Producción', 'produccion', $db);
?>
<h1>Producción</h1>
<div class="columnas">
  <section class="tarjeta">
    <h2>Registrar una tanda</h2>
    <?php if (!$listas): ?>
      <p>Aquí se anota cada tanda de salsa, masa o carne sazonada que hace la cocina: bajan sus ingredientes y sube la preparación.</p>
      <?php foreach ($preps as $p): ?><p><a class="btn primario" href="index.php?p=recetas&id=<?= (int) $p['id'] ?>"><i class="bi bi-journal-plus" aria-hidden="true"></i> Escribir la receta de <?= e($p['nombre']) ?></a></p><?php endforeach; ?>
      <?php if (!$preps): ?><p><a class="btn primario" href="index.php?p=ingredientes&tipo=preparacion#form-ing"><i class="bi bi-plus-lg" aria-hidden="true"></i> Crear la primera preparación</a></p><?php endif; ?>
    <?php else: ?>
    <form method="post" id="form-tanda">
      <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
      <label>Preparación <select name="producto_id" id="tanda-prep"><?php foreach ($listas as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (int) ($f['producto_id'] ?? 0) === (int) $p['id'] ? 'selected' : '' ?>><?= e($p['nombre']) ?></option><?php endforeach; ?></select></label>
      <div class="fila">
        <label>Tandas <input name="tandas" id="tanda-n" inputmode="decimal" required value="<?= e($f['tandas'] ?? '1') ?>"></label>
        <label>Salieron (<span id="tanda-u"></span>) <input name="salio" id="tanda-salio" inputmode="decimal" required value="<?= e($f['salio'] ?? '') ?>"></label>
      </div>
      <p class="ayuda">Media tanda se escribe 0.5. Anote lo que salió de verdad: si se pegó o se evaporó, la onza cuesta más y así se ve.</p>
      <div id="tanda-gasto" aria-live="polite"></div>
      <label>Nota <input name="nota" maxlength="150" value="<?= e($f['nota'] ?? '') ?>" placeholder="Opcional" id="tanda-nota"></label>
      <button class="btn primario"><i class="bi bi-fire" aria-hidden="true"></i> Registrar tanda</button>
    </form>
    <script>
      (() => {
        const U = <?= unidades_json() ?>, P = <?= json_encode($porUnidad, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
        const $ = (id) => document.getElementById(id);
        const esc = (t) => String(t).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
        const num = (v) => parseFloat(String(v).replace(/,(?=\d{1,2}$)/, '.').replace(/,/g, '')) || 0;
        const corto = (n) => n.toLocaleString('en-US', { maximumFractionDigits: Math.abs(n) < 1 ? 3 : 2 });
        const con = (b, u) => { const n = b / U[u][1]; return `${corto(n)} ${corto(n) === '1' ? u : U[u][3]}`; };
        const lps = (c) => 'L ' + (c / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const ver = () => {
          const p = P[$('tanda-prep').value], n = num($('tanda-n').value), s = num($('tanda-salio').value);
          let costo = 0, falta = false;
          $('tanda-u').textContent = U[p.ver][3];
          const filas = p.gasta.map((g) => {
            const va = g.n * n;
            if (g.costo === null) falta = true; else costo += va * g.costo;
            return `<li><span>${esc(g.nombre)}${va > g.hay + 1e-6 ? ` <span class="pill mal">hay ${con(g.hay, g.ver)}</span>` : ''}</span><span>${con(va, g.ver)}</span></li>`;
          }).join('');
          $('tanda-gasto').innerHTML = n > 0 ? `<h2>Se va a gastar</h2><ul class="baja">${filas}</ul>
            <p class="chico">Costo ${lps(costo)}${falta ? ' (falta el costo de un ingrediente)' : ''}${s > 0 ? `, ${lps(costo / s)} por ${U[p.ver][2]}` : ''}. Hay ${con(p.hay, p.ver)} hechas.</p>` : '';
        };
        const sugerir = () => { const p = P[$('tanda-prep').value]; $('tanda-salio').value = corto(num($('tanda-n').value) * p.rinde / U[p.ver][1]).replace(/,/g, ''); ver(); };
        $('tanda-prep').addEventListener('change', sugerir);
        $('tanda-n').addEventListener('input', sugerir);
        $('tanda-salio').addEventListener('input', ver);
        if ($('tanda-salio').value) ver(); else sugerir();
      })();
    </script>
    <?php endif; ?>
  </section>
  <section class="tarjeta">
    <h2>Últimas tandas</h2>
    <div class="tabla-scroll"><table class="tabla apilada">
      <thead><tr><th>Preparación</th><th>Cuándo</th><th class="num">Salió</th><th class="num">Costo</th><th>Registró</th></tr></thead>
      <tbody>
      <?php foreach ($tandas as $t): ?>
        <tr><td class="titulo"><b><?= e($t['nombre']) ?></b><?= $t['nota'] ? '<small class="tenue">' . e($t['nota']) . '</small>' : '' ?></td>
          <td data-l="Cuándo"><?= e(date('d/m H:i', strtotime($t['fecha']))) ?></td><td class="num" data-l="Salió"><?= e(Unidades::fmt($t['cantidad'], $t['unidad_ver'])) ?></td>
          <td class="num" data-l="Costo"><?= lps($t['costo_total']) ?></td><td data-l="Registró"><?= e($t['usuario']) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$tandas): ?><tr><td colspan="5" class="titulo tenue">Todavía no hay tandas registradas.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </section>
</div>
<?php layout_fin(); ?>
