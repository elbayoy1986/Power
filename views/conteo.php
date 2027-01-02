<?php
use App\Inventario\InventarioService;
use App\Inventario\Unidades;
use App\Support\Auth;
use App\Support\Database;

/*
 * Dos pasos. 1) Se escribe lo que hay SIN ver lo que dice el sistema: quien cuenta no debe "cuadrar" a la fuerza.
 * 2) Se revisan las diferencias en lempiras y se cierra. Al cerrar se aplica la diferencia que se revisó, así que
 * lo vendido entre la revisión y el cierre no se pierde.
 */
$inv = new InventarioService($db);
$tiendaId = Auth::tiendaId();
$articulos = array_column($inv->existencias($tiendaId), null, 'id');
$conteo = $_SESSION['conteo'] ?? null;
if ($conteo && $conteo['tienda'] !== $tiendaId) {
    $conteo = null; // empezó a contar en otra sucursal
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['accion'] ?? '') === 'revisar') {
        $filas = [];
        $malos = [];
        foreach ((array) ($_POST['contado'] ?? []) as $pid => $texto) {
            $texto = trim((string) $texto);
            if ($texto === '' || !isset($articulos[$pid])) {
                continue;
            }
            $n = Unidades::leerNumero($texto);
            if ($n < 0 || ($n == 0 && !preg_match('/^0*[.,]?0*$/', $texto))) {
                $malos[] = $articulos[$pid]['nombre'];
                continue;
            }
            $filas[(int) $pid] = ['texto' => $texto, 'contado' => Unidades::aBase($n, $articulos[$pid]['unidad_ver']), 'sistema' => (float) $articulos[$pid]['existencia']];
        }
        $_SESSION['conteo'] = ['tienda' => $tiendaId, 'filas' => $filas];
        if ($malos || !$filas) {
            redirigir('conteo', $malos ? 'Escriba un número en: ' . implode(', ', $malos) . '.' : 'Cuente al menos un artículo.', true);
        }
        redirigir('conteo&revisar=1');
    }
    if (!$conteo || empty($conteo['filas'])) {
        redirigir('conteo', 'Este conteo ya se cerró. Empiece uno nuevo.', true);
    }
    $difs = array_map(fn ($f) => $f['contado'] - $f['sistema'], $conteo['filas']);
    foreach ($difs as $pid => $d) {
        if (!isset($articulos[$pid]) || abs(Unidades::deBase($d, $articulos[$pid]['unidad_ver'])) < 0.005) {
            unset($difs[$pid]); // diferencia de redondeo: cuadra
        }
    }
    Database::transaccion($db, fn () => $inv->cerrarConteo($tiendaId, $difs, 'CONTEO ' . date('Y-m-d H:i'), 'Conteo físico', $usuario['id']));
    unset($_SESSION['conteo']);
    redirigir('conteo&listo=1', 'Conteo cerrado: ' . count($conteo['filas']) . ' artículos contados y ' . count($difs) . ' ajustados. Lo que no contó quedó igual.');
}

$revisar = isset($_GET['revisar']) && !empty($conteo['filas']);
$tiendaNombre = (string) $db->query('SELECT nombre FROM tiendas WHERE id = ' . $tiendaId)->fetchColumn();
require __DIR__ . '/_layout.php';
layout_inicio('Conteo físico', 'conteo', $db);
?>
<h1>Conteo físico · <?= e($tiendaNombre) ?></h1>
<?php if ($revisar):
    $filas = [];
    foreach ($conteo['filas'] as $pid => $f) {
        if ($a = $articulos[$pid] ?? null) {
            $d = $f['contado'] - $f['sistema'];
            $filas[] = ['a' => $a, 'f' => $f, 'd' => abs(Unidades::deBase($d, $a['unidad_ver'])) < 0.005 ? 0.0 : $d, 'l' => $d * (float) $a['costo_promedio']];
        }
    }
    usort($filas, fn ($x, $y) => ($x['d'] ? $x['l'] : INF) <=> ($y['d'] ? $y['l'] : INF)); // lo que más falta, arriba; lo que cuadra, al final
    $con = array_filter($filas, fn ($x) => $x['d'] != 0);
    $suma = fn (bool $falta) => array_sum(array_map(fn ($x) => ($x['l'] < 0) === $falta ? $x['l'] : 0, $con)); ?>
  <div class="kpis tres">
    <div class="kpi"><span>Contados</span><b><?= count($filas) ?> de <?= count($articulos) ?></b></div>
    <div class="kpi"><span>Faltante</span><b class="<?= $suma(true) < 0 ? 'mal-txt' : '' ?>"><?= lps(-$suma(true)) ?></b></div>
    <div class="kpi"><span>Sobrante</span><b><?= lps($suma(false)) ?></b></div>
  </div>
  <section>
    <div class="tabla-scroll"><table class="tabla apilada">
      <thead><tr><th>Artículo</th><th class="num">Contado</th><th class="num">Según el sistema</th><th class="num">Diferencia</th><th class="num">En lempiras</th></tr></thead>
      <tbody>
      <?php foreach ($filas as ['a' => $a, 'f' => $f, 'd' => $d, 'l' => $l]): $u = $a['unidad_ver']; $cl = $d < 0 ? 'mal-txt' : ($d > 0 ? 'ok-txt' : ''); ?>
        <tr><td class="titulo"><b><?= e($a['nombre']) ?></b></td>
          <td class="num" data-l="Contado"><?= e(Unidades::fmt($f['contado'], $u)) ?></td><td class="num" data-l="Según el sistema"><?= e(Unidades::fmt($f['sistema'], $u)) ?></td>
          <td class="num <?= $cl ?>" data-l="Diferencia"><?= $d == 0 ? 'Cuadra' : ($d > 0 ? '+' : '') . e(Unidades::fmt($d, $u)) ?></td>
          <td class="num <?= $cl ?>" data-l="En lempiras"><?= $d == 0 ? '' : ((float) $a['costo_promedio'] > 0 ? lps($l) : 'sin costo') ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <form method="post" class="acciones" style="margin-top:1rem">
    <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="cerrar">
    <button class="btn primario"><i class="bi bi-clipboard-check-fill" aria-hidden="true"></i> Cerrar conteo<?= $con ? ' y ajustar ' . count($con) : '' ?></button>
    <a class="btn" href="index.php?p=conteo"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Volver a contar</a>
  </form>
  <p class="tenue chico">Si una diferencia es muy grande, cuéntela otra vez antes de cerrar: suele ser una compra sin registrar o una unidad equivocada.</p>
<?php else: ?>
  <p>Escriba lo que ve en bodega y cocina. El sistema no muestra cuánto debería haber hasta que termine. Lo que deje vacío no cambia.</p>
  <form method="post" id="form-conteo" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>"><input type="hidden" name="accion" value="revisar">
    <?php foreach (['INGREDIENTE' => 'Ingredientes', 'PREPARACION' => 'Preparaciones', 'VENTA' => 'Productos'] as $tipo => $titulo):
        $grupo = array_filter($articulos, fn ($a) => $a['tipo'] === $tipo);
        if (!$grupo) continue;
        usort($grupo, fn ($x, $y) => strcoll($x['nombre'], $y['nombre'])); ?>
      <section class="tarjeta"><h2><?= $titulo ?></h2>
        <ul class="baja contar"><?php foreach ($grupo as $a): ?>
          <li><label for="c<?= (int) $a['id'] ?>"><?= e($a['nombre']) ?></label>
            <span><input class="corto" inputmode="decimal" id="c<?= (int) $a['id'] ?>" name="contado[<?= (int) $a['id'] ?>]" value="<?= e($conteo['filas'][(int) $a['id']]['texto'] ?? '') ?>"> <small><?= e(Unidades::TODAS[$a['unidad_ver']][3]) ?></small></span></li>
        <?php endforeach; ?></ul>
      </section>
    <?php endforeach; ?>
    <?php if (!$articulos): ?><p class="aviso">No hay artículos que lleven existencia. Agréguelos en Ingredientes o en Productos.</p>
    <?php else: ?><div class="acciones"><button class="btn primario"><i class="bi bi-eye-fill" aria-hidden="true"></i> Ver diferencias</button><span class="tenue" id="contados"></span></div><?php endif; ?>
    <p class="tenue chico">Cuente con la caja cerrada o en un momento sin ventas. Lo que va escribiendo se guarda en este aparato por si se apaga.</p>
  </form>
  <script>
    (() => {
      const f = document.getElementById('form-conteo'), clave = 'conteo-<?= $tiendaId ?>', campos = [...f.querySelectorAll('[name^=contado]')];
      const memoria = { leer() { try { return JSON.parse(localStorage.getItem(clave)) || {}; } catch { return {}; } }, guardar(v) { try { localStorage.setItem(clave, JSON.stringify(v)); } catch { /* navegador en privado */ } } };
      <?php if (isset($_GET['listo'])): ?>memoria.guardar({});<?php endif; ?>
      const previo = memoria.leer();
      campos.forEach((c) => { if (!c.value && previo[c.id]) c.value = previo[c.id]; });
      const contar = () => { const x = document.getElementById('contados'); if (x) x.textContent = `${campos.filter((c) => c.value.trim() !== '').length} de ${campos.length} contados`; };
      f.addEventListener('input', () => { memoria.guardar(Object.fromEntries(campos.filter((c) => c.value.trim() !== '').map((c) => [c.id, c.value]))); contar(); });
      f.addEventListener('keydown', (e) => { // Enter pasa al siguiente, como en una hoja de Excel
        if (e.key !== 'Enter' || !campos.includes(e.target)) return;
        e.preventDefault();
        (campos[campos.indexOf(e.target) + 1] || f.querySelector('button.primario')).focus();
      });
      // Solo viaja lo contado: con inventarios grandes se pasaría el límite de campos de PHP
      f.addEventListener('submit', () => campos.forEach((c) => { c.disabled = c.value.trim() === ''; }));
      addEventListener('pageshow', () => campos.forEach((c) => { c.disabled = false; }));
      contar();
    })();
  </script>
<?php endif; ?>
<?php layout_fin(); ?>
