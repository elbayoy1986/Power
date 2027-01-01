<?php
use App\Support\Auth;

/**
 * Menú lateral por rol. Cada entrada: [página, texto, ícono Bootstrap Icons, roles].
 * Los grupos se despliegan; el que contiene la página actual aparece abierto.
 */
function menu_principal(): array
{
    $todos = ['ADMIN', 'GERENTE', 'CAJERO'];
    $supervision = ['ADMIN', 'GERENTE'];
    return [
        ['erp', 'Tablero', 'bi-speedometer2', $supervision],
        ['pos', 'Vender', 'bi-cart3', $todos],
        ['salon', 'Mesas', 'bi-grid-3x3-gap-fill', [...$todos, 'MESERO']],
        ['cocina', 'Cocina', 'bi-fire', [...$supervision, 'COCINA']],
        ['caja', 'Turno de caja', 'bi-cash-stack', $todos],
        ['grupo' => 'Abastecimiento', 'icono' => 'bi-box-seam-fill', 'items' => [
            ['compras', 'Compras', 'bi-truck', $supervision],
            ['inventario', 'Inventario', 'bi-clipboard-data', $supervision],
        ]],
        ['grupo' => 'Configuración', 'icono' => 'bi-gear-fill', 'items' => [
            ['configuracion', 'Resumen', 'bi-ui-checks-grid', $supervision],
            ['productos', 'Productos', 'bi-tag-fill', $supervision],
            ['combos', 'Combos', 'bi-collection-fill', $supervision],
            ['promociones', 'Promociones', 'bi-percent', $supervision],
            ['descuentos', 'Descuentos de ley', 'bi-person-check-fill', ['ADMIN']],
            ['salon_config', 'Salón y cocina', 'bi-shop', $supervision],
            ...(\App\Mesas\MenuQrService::nivel() > 0 ? [['menu_qr', 'Menú QR', 'bi-qr-code', $supervision]] : []),
            ['personal', 'Personal', 'bi-people-fill', $supervision],
            ['cai', 'Facturación CAI', 'bi-receipt', ['ADMIN']],
        ]],
    ];
}

function layout_inicio(string $titulo, string $activo, PDO $db, string $claseBody = ''): void
{
    $u = Auth::usuario();
    $tiendas = $db->query('SELECT id, nombre FROM tiendas WHERE activa = 1 ORDER BY id')->fetchAll();
    $puede = fn (array $roles) => in_array($u['rol'], $roles, true);
    $roles = ['ADMIN' => 'Administrador', 'GERENTE' => 'Gerente', 'CAJERO' => 'Cajero', 'MESERO' => 'Mesero', 'COCINA' => 'Cocina'];
    // Dónde está la persona: su tienda, o "Administración" si ve todas
    $area = $u['tienda_id'] === null ? 'Administración' : (current(array_filter($tiendas, fn ($t) => (int) $t['id'] === $u['tienda_id']))['nombre'] ?? '');
    $enlace = fn (array $i, string $clase) => sprintf(
        '<a href="index.php?p=%s" class="%s%s"%s><i class="bi %s" aria-hidden="true"></i><span>%s</span></a>',
        $i[0], $clase, $i[0] === $activo ? ' activo' : '', $i[0] === $activo ? ' aria-current="page"' : '', $i[2], e($i[1])
    );
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    // Estaciones sin impresora propia: sus comandas salen por la impresora de la caja
    $imprimeEnCaja = [];
    if ($puede(['ADMIN', 'GERENTE', 'CAJERO'])) {
        try {
            $imprimeEnCaja = $db->query("SELECT nombre FROM estaciones WHERE activa = 1 AND impresion = 'CAJA' ORDER BY orden, id")->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            // Base sin actualizar todavía (falta la columna estaciones.impresion): sin impresión en caja
        }
    }
    $GLOBALS['imprime_en_caja'] = (bool) $imprimeEnCaja;
    // Avisos (pedidos del QR, mesas que llaman, platos listos): para quien atiende mesas o caja
    $avisos = $puede(['ADMIN', 'GERENTE', 'CAJERO', 'MESERO']) && Auth::tiendaId() !== null;
    $GLOBALS['avisos_personal'] = $avisos;
    ?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#d93a1e">
  <meta name="csrf" content="<?= e(Auth::csrf()) ?>">
  <link rel="manifest" href="manifest.json">
  <link rel="icon" href="assets/icono-192.png">
  <link rel="apple-touch-icon" href="assets/icono-192.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <title><?= e($titulo) ?> · Power POS</title>
  <link rel="stylesheet" href="<?= recurso('assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
  <link rel="stylesheet" href="<?= recurso('assets/app.css') ?>">
</head>
<body class="<?= e($claseBody) ?>">
<header class="barra">
  <button class="menu-btn" aria-label="Abrir menú" aria-controls="menu-lateral" onclick="document.body.classList.add('menu-abierto')"><i class="bi bi-list"></i></button>
  <a class="marca" href="index.php">Power<span>POS</span></a>
  <span class="barra-titulo"><?= e($titulo) ?></span>
  <?php if ($avisos): ?><button class="campana" data-campana aria-label="Avisos" onclick="sessionStorage.setItem('avisos-min','0'); window.PowerAvisos?.revisar()"><i class="bi bi-bell"></i></button><?php endif; ?>
</header>

<aside class="lateral" id="menu-lateral" aria-label="Menú principal">
  <div class="lateral-cab">
    <a class="marca" href="index.php">Power<span>POS</span></a>
    <span class="area"><i class="bi <?= $u['tienda_id'] === null ? 'bi-buildings' : 'bi-shop-window' ?>"></i> <?= e($area) ?></span>
    <button class="cerrar-menu" aria-label="Cerrar menú" onclick="document.body.classList.remove('menu-abierto')"><i class="bi bi-x-lg"></i></button>
  </div>

  <nav class="lateral-nav">
    <?php foreach (menu_principal() as $entrada):
        if (isset($entrada['grupo'])):
            $items = array_filter($entrada['items'], fn ($i) => $puede($i[3]));
            if (!$items) {
                continue;
            }
            $abierto = in_array($activo, array_column($items, 0), true); ?>
      <details class="grupo"<?= $abierto ? ' open' : '' ?>>
        <summary class="<?= $abierto ? 'con-activo' : '' ?>"><i class="bi <?= $entrada['icono'] ?>" aria-hidden="true"></i><span><?= e($entrada['grupo']) ?></span><i class="bi bi-chevron-down flecha" aria-hidden="true"></i></summary>
        <div class="subitems">
          <?php foreach ($items as $i) {
              echo $enlace($i, 'subitem');
          } ?>
        </div>
      </details>
    <?php elseif ($puede($entrada[3])):
            echo $enlace($entrada, 'item');
        endif;
    endforeach; ?>
  </nav>

  <div class="lateral-pie">
    <?php if ($u['tienda_id'] === null): ?>
      <form method="post" action="index.php?p=tienda" class="selector-tienda">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
        <input type="hidden" name="volver" value="<?= e($activo) ?>">
        <label><span><i class="bi bi-shop-window"></i> Tienda</span>
          <select name="tienda_id" onchange="this.form.submit()">
            <?php foreach ($tiendas as $t): ?>
              <option value="<?= $t['id'] ?>" <?= (int) $t['id'] === Auth::tiendaId() ? 'selected' : '' ?>><?= e($t['nombre']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </form>
    <?php endif; ?>
    <?php if ($avisos): ?>
      <button type="button" class="notificaciones" id="notificaciones" title="Avisos de mesas y cocina en este equipo, aunque la pantalla esté apagada">
        <i class="bi bi-bell-fill"></i>
        <span><b>Notificaciones</b><small data-estado>…</small></span>
      </button>
    <?php endif; ?>
    <?php if ($imprimeEnCaja): ?>
      <label class="impresora-caja" data-csrf="<?= e(Auth::csrf()) ?>" title="Este equipo tiene la impresora de facturación e imprime las comandas de <?= e(implode(', ', $imprimeEnCaja)) ?>">
        <input type="checkbox" id="imprime-comandas">
        <span><b><i class="bi bi-printer"></i> Imprimir comandas aquí</b><small><?= e(implode(', ', $imprimeEnCaja)) ?> · <span id="imprime-estado">apagado</span></small></span>
      </label>
    <?php endif; ?>
    <div class="usuario">
      <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($u['nombre'], 0, 1))) ?></span>
      <span class="quien"><b><?= e($u['nombre']) ?></b><small><?= e($roles[$u['rol']] ?? $u['rol']) ?></small></span>
      <a href="index.php?p=logout" class="salir" title="Cerrar sesión"><i class="bi bi-box-arrow-right"></i><span class="sr">Salir</span></a>
    </div>
  </div>
</aside>
<div class="velo" onclick="document.body.classList.remove('menu-abierto')"></div>

<main class="contenido">
  <?php if ($flash): ?><div class="aviso"><?= e($flash) ?></div><?php endif; ?>
  <?php if ($avisos): ?>
    <div class="aviso-activar" id="aviso-activar" hidden>
      <i class="bi bi-bell-slash-fill"></i>
      <span><b>Active las notificaciones en este equipo.</b> Así se entera de los pedidos de las mesas, de quien llama al mesero y de los platos listos, aunque tenga la pantalla apagada.</span>
      <button class="btn primario" data-activar-notificaciones><i class="bi bi-bell"></i> Activar</button>
      <button class="btn texto" data-cerrar-activar aria-label="Ahora no"><i class="bi bi-x-lg"></i></button>
    </div>
  <?php endif; ?>
<?php
}

function layout_fin(array $scripts = []): void
{
    ?>
</main>
<script>document.addEventListener('keydown', (e) => { if (e.key === 'Escape') document.body.classList.remove('menu-abierto'); });</script>
<?php foreach ($scripts as $s): ?><script src="<?= recurso($s) ?>"></script><?php endforeach; ?>
<?php if (!empty($GLOBALS['avisos_personal'])): ?><div class="avisos-pila" id="avisos-pila" aria-live="assertive" hidden></div><script src="<?= recurso('assets/avisos.js') ?>"></script><?php endif; ?>
<?php if (!empty($GLOBALS['imprime_en_caja'])): ?><iframe id="impresora-caja" title="Impresión de comandas" class="oculto-impresion" tabindex="-1" aria-hidden="true"></iframe><script src="<?= recurso('assets/impresion-caja.js') ?>"></script><?php endif; ?>
</body>
</html>
<?php
}
