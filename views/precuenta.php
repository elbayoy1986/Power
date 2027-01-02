<?php
// Pre-cuenta de una mesa (80 mm): lo que lleva consumido, para que el cliente revise antes de pagar. No es factura.
use App\Catalogo\CatalogoRepository;
use App\Support\Auth;
use App\Ventas\CarritoService;
use App\Ventas\CuentasService;

$cuentas = new CuentasService($db, new CarritoService(new CatalogoRepository($db)));
$c = $cuentas->obtener((int) ($_GET['id'] ?? 0), Auth::tiendaId());
if (!$c || $c['estado'] !== 'ABIERTA' || !$c['lineas']) {
    redirigir('mesas', 'Esa cuenta ya no está abierta.', true);
}
$q = $cuentas->cotizar(Auth::tiendaId(), $c['lineas']);
$r = $q['resumen'];
$em = $db->query('SELECT nombre_comercial FROM empresa WHERE id = 1')->fetchColumn();
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Pre-cuenta <?= e($c['titulo']) ?></title>
  <link rel="stylesheet" href="<?= recurso('assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
  <link rel="stylesheet" href="<?= recurso('assets/app.css') ?>">
</head>
<body class="pantalla-factura">
<article class="factura">
  <header><h1><?= e($em) ?></h1><p><b>PRE-CUENTA</b><br><?= e($c['titulo']) ?></p></header>
  <p class="chico">Abierta: <?= e(date('d/m/Y H:i', strtotime($c['abierta_en']))) ?><br>Impresa: <?= date('d/m/Y H:i') ?> · Atendió: <?= e($c['abrio']) ?></p>
  <table class="detalle">
    <thead><tr><th>Cant.</th><th>Descripción</th><th class="num">Total</th></tr></thead>
    <tbody><?php foreach ($q['lineas'] as $l): ?>
      <tr><td><?= (int) $l['cantidad'] ?></td>
        <td><?= e($l['descripcion']) ?><?php foreach ($l['opciones'] as $o): ?><br><small>· <?= e($o['descripcion']) ?></small><?php endforeach; ?></td>
        <td class="num"><?= lps($l['bruto']) ?></td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <table class="resumen">
    <?php if ($r['descuento_promos']): ?>
      <tr><td>Subtotal</td><td class="num"><?= lps($r['subtotal']) ?></td></tr>
      <?php foreach ($q['promociones_aplicadas'] as $p): ?><tr><td><?= e($p['nombre']) ?></td><td class="num">−<?= lps($p['descuento']) ?></td></tr><?php endforeach; ?>
    <?php endif; ?>
    <tr class="total"><td>TOTAL</td><td class="num"><?= lps($r['total']) ?></td></tr>
  </table>
  <footer class="chico centro">
    <p>ISV incluido. Los descuentos de tercera o cuarta edad se aplican al pagar, presentando identificación.</p>
    <p><b>NO ES FACTURA</b><br>Documento sin valor fiscal</p>
  </footer>
</article>
<div class="no-imprimir centro"><button class="btn primario" onclick="print()"><i class="bi bi-printer-fill" aria-hidden="true"></i> Imprimir</button></div>
</body>
</html>
