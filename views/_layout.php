<?php
use App\Support\Auth;
use App\Support\Menu;

/**
 * Marco de todas las pantallas: menú lateral oscuro a la izquierda. En tablet y teléfono queda
 * escondido y lo abre el botón ☰ de la barra roja.
 *
 * $activo es la página actual; para Configuración se pasa "configuracion&s=cai"
 * y así se resalta tanto el grupo como la sección.
 */
function layout_inicio(string $titulo, string $activo, PDO $db): void
{
    $u = Auth::usuario();
    $deTienda = Menu::esDeTienda($u);
    $tiendas = $db->query('SELECT id, nombre FROM tiendas WHERE activa = 1 ORDER BY codigo_establecimiento')->fetchAll();
    $tiendaActual = '';
    foreach ($tiendas as $t) {
        if ((int) $t['id'] === Auth::tiendaId()) {
            $tiendaActual = $t['nombre'];
        }
    }
    $menu = Menu::para($u);
    $flash = $_SESSION['flash'] ?? null;
    $flashError = !empty($_SESSION['flash_error']);
    unset($_SESSION['flash'], $_SESSION['flash_error']);
    $roles = ['ADMIN' => 'Administrador', 'GERENTE' => 'Gerente', 'CAJERO' => 'Cajero'];
    $enlace = fn (array $i, string $clase) => sprintf(
        '<a href="index.php?p=%s" class="%s%s"%s%s><i class="bi bi-%s" aria-hidden="true"></i><span>%s</span></a>',
        e($i['p']), $clase, $i['p'] === $activo ? ' activo' : '', $i['p'] === $activo ? ' aria-current="page"' : '',
        empty($i['nota']) ? '' : ' title="' . e($i['nota']) . '"', $i['icono'], e($i['texto'])
    );
    $area = $deTienda ? $tiendaActual : 'Administración';
    ?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#d93a1e">
  <title><?= e($titulo) ?> · Power POS</title>
  <link rel="stylesheet" href="<?= recurso('assets/vendor/bootstrap-icons/bootstrap-icons.min.css') ?>">
  <link rel="stylesheet" href="<?= recurso('assets/app.css') ?>">
</head>
<body class="con-lateral">
<header class="barra no-imprimir">
  <button type="button" class="menu-btn" id="abrir-menu" aria-label="Abrir menú" aria-controls="menu-lateral" aria-expanded="false"><i class="bi bi-list"></i></button>
  <a class="marca" href="index.php?p=<?= e(Menu::inicio($u)) ?>">Power<span>POS</span></a>
  <span class="barra-titulo"><?= e($titulo) ?></span>
</header>

<aside class="lateral no-imprimir" id="menu-lateral" aria-label="<?= $deTienda ? 'Menú de tienda' : 'Menú administrativo' ?>">
  <div class="lateral-cab">
    <a class="marca" href="index.php?p=<?= e(Menu::inicio($u)) ?>">Power<span>POS</span></a>
    <span class="area"><i class="bi bi-<?= $deTienda ? 'shop-window' : 'buildings' ?>" aria-hidden="true"></i> <?= e($area) ?></span>
    <button type="button" class="cerrar-menu" id="cerrar-menu" aria-label="Cerrar menú"><i class="bi bi-x-lg"></i></button>
  </div>

  <nav class="lateral-nav" id="nav" aria-label="Opciones">
    <?php foreach ($menu as $item):
        if (!isset($item['hijos'])) {
            echo $enlace($item, 'item');
            continue;
        }
        $abierto = (bool) array_filter($item['hijos'], fn ($h) => Menu::pagina($h['p']) === Menu::pagina($activo)); ?>
      <details class="grupo" name="menu"<?= $abierto ? ' open' : '' ?>>
        <summary<?= $abierto ? ' class="con-activo"' : '' ?>><i class="bi bi-<?= $item['icono'] ?>" aria-hidden="true"></i><span><?= e($item['texto']) ?></span><i class="bi bi-chevron-down flecha" aria-hidden="true"></i></summary>
        <div class="subitems">
          <?php foreach ($item['hijos'] as $h) {
              echo $enlace($h, 'subitem');
          } ?>
        </div>
      </details>
    <?php endforeach; ?>
  </nav>

  <div class="lateral-pie">
    <?php if (!$deTienda): ?>
      <form method="post" action="index.php?p=tienda" class="selector-tienda">
        <input type="hidden" name="csrf" value="<?= e(Auth::csrf()) ?>">
        <input type="hidden" name="volver" value="<?= e(Menu::pagina($activo)) ?>">
        <label><span><i class="bi bi-shop-window" aria-hidden="true"></i> Sucursal</span>
          <select name="tienda_id" onchange="this.form.submit()" id="selector-sucursal">
            <?php foreach ($tiendas as $t): ?>
              <option value="<?= $t['id'] ?>" <?= (int) $t['id'] === Auth::tiendaId() ? 'selected' : '' ?>><?= e($t['nombre']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </form>
    <?php endif; ?>
    <div class="usuario">
      <a class="quien<?= $activo === 'cuenta' ? ' activo' : '' ?>" href="index.php?p=cuenta" title="<?= e($roles[$u['rol']]) ?> · cambiar contraseña">
        <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($u['nombre'], 0, 1))) ?></span>
        <span class="datos"><b><?= e($u['nombre']) ?></b><small><?= e($roles[$u['rol']]) ?></small></span>
      </a>
      <a href="index.php?p=logout" class="salir" title="Cerrar sesión" aria-label="Salir"><i class="bi bi-box-arrow-right" aria-hidden="true"></i></a>
    </div>
  </div>
</aside>
<div class="velo no-imprimir" id="velo"></div>

<main class="contenido">
  <?php if ($flash): ?><div class="aviso <?= $flashError ? 'error' : 'exito' ?>" role="<?= $flashError ? 'alert' : 'status' ?>"><?= e($flash) ?></div><?php endif; ?>
<?php
}

function layout_fin(array $scripts = []): void
{
    ?>
</main>
<script>
  // Menú lateral: en tablet y teléfono se abre con ☰ y se cierra con ✕, tocando afuera o con Esc
  (() => {
    const btn = document.getElementById('abrir-menu'), cerrar = document.getElementById('cerrar-menu');
    const poner = (abierto) => {
      document.body.classList.toggle('menu-abierto', abierto);
      btn.setAttribute('aria-expanded', abierto);
      if (abierto) cerrar.focus(); else if (document.activeElement === cerrar) btn.focus();
    };
    btn.addEventListener('click', () => poner(true));
    cerrar.addEventListener('click', () => poner(false));
    document.getElementById('velo').addEventListener('click', () => poner(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && document.body.classList.contains('menu-abierto')) poner(false); });
    // En pantallas bajitas la opción actual puede quedar fuera de la vista
    document.querySelector('.lateral-nav .activo')?.scrollIntoView({ block: 'nearest' });
  })();
</script>
<?php foreach ($scripts as $s): ?><script src="<?= recurso($s) ?>"></script><?php endforeach; ?>
</body>
</html>
<?php
}
