<?php
use App\Catalogo\CatalogoRepository;
use App\Mesas\CuentasService;
use App\Mesas\MenuQrService;
use App\Support\Auth;
use App\Ventas\CarritoService;

$tiendaId = Auth::tiendaId();
$nivel = MenuQrService::nivel();
$carrito = new CarritoService($catalogo = new CatalogoRepository($db));
$qr = new MenuQrService($db, $catalogo, $carrito, new CuentasService($db, $carrito));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $nivel > 0) {
    try {
        if (isset($_POST['regenerar'])) {
            $qr->regenerarToken($tiendaId, (int) $_POST['regenerar']);
            redirigir('menu_qr', 'Código cambiado. Imprima el QR nuevo de esa mesa: el anterior ya no abre el menú.');
        }
        if (isset($_POST['pausar']) && $nivel >= 2) {
            $qr->pausarPedidos($tiendaId, $_POST['pausar'] === '1');
            redirigir('menu_qr', $_POST['pausar'] === '1' ? 'Pedidos desde el QR en pausa: los clientes solo ven el menú y pueden llamar al mesero.' : 'Pedidos desde el QR activados.');
        }
    } catch (DomainException $e) {
        redirigir('menu_qr', $e->getMessage());
    }
}

// Dirección pública del menú: la de config.php o la misma con que se abrió esta página
$base = rtrim((string) ($GLOBALS['config']['url_publica'] ?? ''), '/');
if ($base === '') {
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $ruta = rtrim(str_replace('\\', '/', dirname(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/')), '/');
    $base = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $ruta;
}
$tienda = $db->prepare('SELECT nombre, qr_pedidos FROM tiendas WHERE id = ?');
$tienda->execute([$tiendaId]);
$tienda = $tienda->fetch();
$mesas = $nivel > 0 ? $qr->mesasConQr($tiendaId) : [];
// Quién tiene las notificaciones activas (sin ellas, el personal no se entera de los pedidos del QR)
$st = $db->prepare(
    "SELECT u.nombre, u.rol, COUNT(s.id) AS equipos, MAX(s.ultimo_envio) AS ultimo
     FROM usuarios u LEFT JOIN push_suscripciones s ON s.usuario_id = u.id
     WHERE u.activo = 1 AND u.rol IN ('MESERO', 'CAJERO', 'GERENTE') AND (u.tienda_id = ? OR u.tienda_id IS NULL)
     GROUP BY u.id, u.nombre, u.rol ORDER BY COUNT(s.id) > 0, u.rol <> 'MESERO', u.nombre"
);
$st->execute([$tiendaId]);
$personal = $st->fetchAll();
$roles = ['MESERO' => 'Mesero', 'CAJERO' => 'Cajero', 'GERENTE' => 'Gerente'];

require __DIR__ . '/_layout.php';
layout_inicio('Menú QR', 'menu_qr', $db, 'pagina-qr');
?>
<style>@media print { @page { size: letter portrait; margin: 12mm; } }</style>
<div class="fila-entre no-imprimir">
  <h1><i class="bi bi-qr-code"></i> Menú QR en la mesa</h1>
  <?php if ($mesas): ?><button class="btn primario" onclick="window.print()"><i class="bi bi-printer-fill"></i> Imprimir códigos</button><?php endif; ?>
</div>

<?php if ($nivel === 0): ?>
  <section class="tarjeta no-imprimir">
    <h2>Módulo no activado</h2>
    <p>El menú QR es un módulo adicional. Pida a su proveedor de Power POS que lo active para este restaurante.</p>
  </section>
<?php layout_fin(); return; endif; ?>

<section class="tarjeta no-imprimir qr-resumen">
  <div>
    <h2><?= $nivel === 2 ? 'Menú y pedidos desde la mesa' : 'Solo menú' ?></h2>
    <p class="tenue"><?= $nivel === 2
        ? 'El cliente escanea, ve el menú con precios y promociones de hoy, arma su pedido, llama al mesero o pide la cuenta. El pedido no entra a cocina hasta que el mesero lo confirma.'
        : 'El cliente escanea y ve el menú con precios, fotos y promociones de hoy. El pedido lo toma el mesero.' ?></p>
  </div>
  <?php if ($nivel === 2): ?>
    <form method="post" class="qr-pausa">
      <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
      <?php if ($tienda['qr_pedidos']): ?>
        <span class="pill ok"><i class="bi bi-check-circle-fill"></i> Recibiendo pedidos</span>
        <button class="btn" name="pausar" value="1"><i class="bi bi-pause-circle"></i> Pausar pedidos</button>
      <?php else: ?>
        <span class="pill alerta"><i class="bi bi-pause-circle-fill"></i> Pedidos en pausa</span>
        <button class="btn primario" name="pausar" value="0"><i class="bi bi-play-circle"></i> Reanudar pedidos</button>
      <?php endif; ?>
    </form>
  <?php endif; ?>
</section>

<?php if ($nivel === 2): ?>
<section class="tarjeta no-imprimir">
  <h2><i class="bi bi-bell-fill"></i> Notificaciones del personal</h2>
  <p class="tenue">Cada mesero debe activar las notificaciones en su teléfono (menú lateral → <b>Notificaciones</b>). Así le llegan los pedidos del QR, las mesas que lo llaman y los platos listos, aunque tenga la pantalla apagada.</p>
  <div class="tabla-envoltura">
    <table class="tabla">
      <thead><tr><th>Persona</th><th>Rol</th><th>Notificaciones</th><th>Último aviso</th></tr></thead>
      <tbody>
        <?php foreach ($personal as $p): ?>
          <tr>
            <td><?= e($p['nombre']) ?></td>
            <td><?= e($roles[$p['rol']] ?? $p['rol']) ?></td>
            <td><?= (int) $p['equipos'] ? '<span class="pill ok">Activas en ' . (int) $p['equipos'] . ((int) $p['equipos'] === 1 ? ' equipo' : ' equipos') . '</span>' : '<span class="pill alerta">Sin activar</span>' ?></td>
            <td class="tenue"><?= $p['ultimo'] ? e(date('d/m H:i', strtotime($p['ultimo']))) : '—' ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<p class="tenue no-imprimir">Dirección del menú: <span class="mono"><?= e($base) ?>/menu.php</span>. Imprima los códigos y péguelos en cada mesa (o en un portacarta). Si un código se copia o se pierde, use <b>Cambiar código</b>: el QR anterior deja de funcionar.</p>

<div class="qr-hojas" id="qr-hojas">
  <?php foreach ($mesas as $m): $url = $base . '/menu.php?m=' . $m['qr_token']; ?>
    <article class="qr-tarjeta<?= $m['activa'] ? '' : ' inactiva' ?>">
      <p class="qr-tienda"><?= e($tienda['nombre']) ?></p>
      <div class="qr-codigo" data-qr="<?= e($url) ?>" role="img" aria-label="Código QR de la mesa <?= e($m['nombre']) ?>"></div>
      <p class="qr-mesa">Mesa <?= e($m['nombre']) ?></p>
      <p class="qr-texto"><?= $nivel === 2 ? 'Escanee para ver el menú, pedir y llamar al mesero' : 'Escanee para ver el menú' ?></p>
      <div class="qr-acciones no-imprimir">
        <span class="tenue chico"><?= e($m['zona']) ?><?= $m['activa'] ? '' : ' · inactiva' ?></span>
        <a class="btn texto" href="<?= e($url) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Ver como cliente</a>
        <form method="post" onsubmit="return confirm('¿Cambiar el código de la mesa <?= e($m['nombre']) ?>? El QR impreso actual dejará de funcionar.')">
          <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
          <button class="btn texto" name="regenerar" value="<?= (int) $m['id'] ?>"><i class="bi bi-arrow-repeat"></i> Cambiar código</button>
        </form>
      </div>
    </article>
  <?php endforeach; ?>
  <?php if (!$mesas): ?><p class="tenue">Todavía no hay mesas. Créelas en Configuración → Salón y cocina.</p><?php endif; ?>
</div>
<script src="<?= recurso('assets/vendor/qrcode/qrcode.js') ?>"></script>
<script>
  document.querySelectorAll('[data-qr]').forEach((el) => {
    const q = qrcode(0, 'M');
    q.addData(el.dataset.qr);
    q.make();
    el.innerHTML = q.createSvgTag({ cellSize: 6, margin: 2, scalable: true });
  });
</script>
<?php layout_fin(); ?>
