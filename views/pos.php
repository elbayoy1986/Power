<?php
/*
 * Vender. Cuatro formas de llegar:
 *   p=pos              venta rápida (se cobra en el momento; puede dejarse en espera)
 *   p=pos&mesa=ID      cuenta nueva en una mesa (&otra=1 permite una segunda cuenta en la misma mesa)
 *   p=pos&espera=1     cuenta nueva sin mesa (para llevar)
 *   p=pos&cuenta=ID    cuenta ya abierta: agregar, quitar, dividir, mover o cobrar
 * Tomar pedidos de mesa no exige turno de caja; cobrar sí.
 */
use App\Caja\CajaService;
use App\Catalogo\CatalogoRepository;
use App\Support\Auth;
use App\Ventas\CarritoService;
use App\Ventas\CuentasService;

$caja = new CajaService($db);
$turno = $caja->turnoAbierto($usuario['id']);
$puedeCobrar = $turno && (int) $turno['tienda_id'] === Auth::tiendaId();
$cuentas = new CuentasService($db, new CarritoService(new CatalogoRepository($db)));

$cuenta = null;
if (!empty($_GET['cuenta'])) {
    $c = $cuentas->obtener((int) $_GET['cuenta'], Auth::tiendaId());
    if (!$c || $c['estado'] !== 'ABIERTA') {
        redirigir('mesas', 'Esa cuenta ya no está abierta.', true);
    }
    $cuenta = ['id' => (int) $c['id'], 'mesa_id' => $c['mesa_id'] !== null ? (int) $c['mesa_id'] : null, 'titulo' => $c['titulo'],
        'nombre' => $c['nombre'], 'pidio' => $c['pidio_en'] !== null, 'lineas' => array_values($c['lineas'])];
} elseif (!empty($_GET['mesa'])) {
    $st = $db->prepare('SELECT id, nombre FROM mesas WHERE id = ? AND tienda_id = ? AND activa = 1');
    $st->execute([(int) $_GET['mesa'], Auth::tiendaId()]);
    $m = $st->fetch() ?: redirigir('mesas', 'Esa mesa no existe en esta sucursal.', true);
    $cuenta = ['id' => null, 'mesa_id' => (int) $m['id'], 'titulo' => $m['nombre'], 'nombre' => null, 'otra' => !empty($_GET['otra']), 'lineas' => []];
} elseif (!empty($_GET['espera'])) {
    $cuenta = ['id' => null, 'mesa_id' => null, 'titulo' => 'Para llevar', 'nombre' => null, 'lineas' => []];
}

require __DIR__ . '/_layout.php';
require __DIR__ . '/_apertura.php';
layout_inicio($cuenta ? $cuenta['titulo'] : 'Vender', $cuenta ? 'mesas' : 'pos', $db);

if (!$puedeCobrar && !$cuenta):
?>
<section class="tarjeta apertura">
  <?php if ($turno): ?>
    <h2>Su turno está abierto en <?= e($turno['tienda']) ?></h2>
    <p>Cambie a esa sucursal con el selector del menú, o cierre ese turno antes de vender aquí.</p>
  <?php else: ?>
    <h2>Abra su turno para empezar a vender</h2>
    <p class="tenue">Cuente el efectivo con que inicia la caja (fondo de cambio). Para tomar pedidos de mesa no hace falta turno: <a href="index.php?p=mesas">ir a Mesas</a>.</p>
    <?php apertura_form($caja, Auth::tiendaId(), 'pos'); ?>
  <?php endif; ?>
</section>
<?php layout_fin(); return; endif;

$tablero = $cuentas->tablero(Auth::tiendaId());
$resumenCuenta = fn (array $x) => ['id' => (int) $x['id'], 'titulo' => $x['titulo']];
$datos = [
    'cuenta' => $cuenta,
    'mesas' => array_map(fn ($m) => ['id' => (int) $m['id'], 'nombre' => $m['nombre'], 'cuentas' => array_map($resumenCuenta, $m['cuentas'])],
        array_values(array_filter($tablero['mesas'], fn ($m) => $m['activa']))),
    'sin_mesa' => array_map($resumenCuenta, $tablero['sin_mesa']),
];
?>
<script type="application/json" id="pos-datos"><?= json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<?php
// Lo que hace falta para facturar. En la venta rápida va en el panel; en una cuenta, dentro de la ventana "Cobrar".
ob_start(); ?>
    <details class="bloque" id="bloque-legal">
      <summary>Descuento de ley (tercera / cuarta edad, discapacidad)</summary>
      <label>Tipo
        <select id="legal"><option value="">— Ninguno —</option></select>
      </label>
      <div id="legal-datos" hidden>
        <label>Nombre del beneficiario <input id="ben-nombre" autocomplete="off"></label>
        <label>DNI / Carné <input id="ben-doc" inputmode="numeric" autocomplete="off"></label>
        <p class="tenue chico">Desmarque <b>“Beneficiario”</b> en las líneas que no son consumo de la persona beneficiada.</p>
      </div>
    </details>

    <details class="bloque">
      <summary>Datos de factura (RTN)</summary>
      <label>RTN <input id="cli-rtn" inputmode="numeric" maxlength="16" placeholder="14 dígitos"></label>
      <label>Nombre / Razón social <input id="cli-nombre" placeholder="CONSUMIDOR FINAL"></label>
    </details>

    <dl class="totales" id="<?= $cuenta ? 'cobro-totales' : 'totales' ?>"></dl>

    <div class="pago">
      <select id="forma-pago" aria-label="Forma de pago">
        <option>EFECTIVO</option><option>TARJETA</option><option>TRANSFERENCIA</option><option>MIXTO</option>
      </select>
      <div class="fila" id="bloque-efectivo">
        <label>Efectivo recibido (L) <input id="recibido" inputmode="decimal" placeholder="Opcional" autocomplete="off"></label>
        <p class="cambio" id="cambio" aria-live="polite"></p>
      </div>
      <label id="bloque-mixto" hidden>Parte en efectivo (L) <input id="monto-efectivo" inputmode="decimal" autocomplete="off"></label>
    </div>
<?php $facturarHtml = ob_get_clean(); ?>
<div class="pos" id="pos" data-csrf="<?= e(Auth::csrf()) ?>">
  <section class="catalogo">
    <input type="search" id="buscar" class="buscar-pos" placeholder="Buscar producto o código…" aria-label="Buscar producto" autocomplete="off">
    <div class="filtros" id="categorias" role="tablist"></div>
    <div class="promos-hoy" id="promos-hoy"></div>
    <div class="grilla" id="grilla"><p class="tenue">Cargando catálogo…</p></div>
  </section>

  <aside class="orden" id="orden">
    <?php if ($cuenta): ?>
    <header class="orden-cab">
      <div>
        <h1><a href="index.php?p=mesas" class="volver" title="Volver a Mesas" aria-label="Volver a Mesas"><i class="bi bi-arrow-left" aria-hidden="true"></i></a> <?= e($cuenta['titulo']) ?></h1>
        <p class="tenue chico"><?php if ($cuenta['id']): ?>Abierta <?= e(date('H:i', strtotime($c['abierta_en']))) ?> por <?= e($c['abrio']) ?> <span class="pill alerta" id="pidio" <?= $cuenta['pidio'] ? '' : 'hidden' ?>><i class="bi bi-bell-fill" aria-hidden="true"></i> Pidió la cuenta</span><?php else: ?>Cuenta nueva: se abre al guardar el pedido.<?php endif; ?></p>
      </div>
      <button class="btn texto solo-movil" onclick="POS.cerrarOrden()">Cerrar ✕</button>
    </header>
    <?php if (!$cuenta['id']): ?>
      <label>Cliente o referencia <?= $cuenta['mesa_id'] ? '(opcional)' : '' ?> <input id="cuenta-nombre" maxlength="60" autocomplete="off" placeholder="<?= $cuenta['mesa_id'] ? 'Ej.: Ana' : 'Ej.: Carlos, pedido por teléfono' ?>"></label>
    <?php endif; ?>

    <section id="bloque-nuevas" hidden>
      <h2 class="subtitulo">Por guardar</h2>
      <ul class="lineas" id="nuevas"></ul>
      <button class="btn primario grande" id="btn-espera" disabled><i class="bi bi-check-lg" aria-hidden="true"></i> Guardar en <?= e($cuenta['titulo']) ?></button>
    </section>

    <h2 class="subtitulo" id="titulo-guardadas"><?= $cuenta['mesa_id'] ? 'En la mesa' : 'En la cuenta' ?></h2>
    <ul class="lineas" id="lineas"></ul>
    <dl class="totales" id="totales"></dl>

    <div class="acciones-mesa">
      <?php if ($cuenta['id']): ?>
        <a class="btn" href="index.php?p=precuenta&id=<?= $cuenta['id'] ?>" target="_blank" rel="noopener"><i class="bi bi-printer-fill" aria-hidden="true"></i> Pre-cuenta</a>
        <button class="btn" id="btn-pedir" aria-pressed="<?= $cuenta['pidio'] ? 'true' : 'false' ?>"><i class="bi bi-bell-fill" aria-hidden="true"></i> Pidió la cuenta</button>
        <button class="btn" id="btn-dividir"><i class="bi bi-layout-split" aria-hidden="true"></i> Dividir</button>
        <button class="btn" id="btn-mover"><i class="bi bi-arrow-left-right" aria-hidden="true"></i> Mover</button>
      <?php endif; ?>
      <button class="btn primario grande" id="btn-cobrar" disabled><i class="bi bi-credit-card-2-front-fill" aria-hidden="true"></i> Cobrar</button>
    </div>
    <p class="aviso error" id="error" role="alert" hidden></p>
    <?php if ($cuenta['id']): ?><button class="btn texto quitar" id="btn-cancelar-cuenta"><i class="bi bi-x-octagon" aria-hidden="true"></i> Cancelar cuenta</button><?php endif; ?>
    <?php else: ?>
    <header class="orden-cab">
      <h2>Orden</h2>
      <button class="btn texto solo-movil" onclick="POS.cerrarOrden()">Cerrar ✕</button>
    </header>
    <ul class="lineas" id="lineas"></ul>
    <button class="btn grande" id="btn-espera" disabled><i class="bi bi-hourglass-split" aria-hidden="true"></i> Dejar en espera</button>
    <?= $facturarHtml ?>
    <button class="btn primario grande" id="btn-facturar" disabled><i class="bi bi-receipt-cutoff" aria-hidden="true"></i> Facturar</button>
    <p class="aviso error" id="error" role="alert" hidden></p>
    <?php endif; ?>
  </aside>

  <button class="barra-orden solo-movil" id="barra-orden" onclick="POS.abrirOrden()">
    <span id="barra-cant">0 artículos</span><b id="barra-total">L 0.00</b>
  </button>
</div>

<?php if ($cuenta): ?>
<!-- Cobrar la cuenta -->
<dialog id="dlg-cobro" class="dialogo ancho" aria-labelledby="cobro-titulo">
  <div class="marco">
    <header>
      <h2 id="cobro-titulo" tabindex="-1" autofocus>Cobrar <?= e($cuenta['titulo']) ?></h2>
      <p class="tenue chico">Sale una sola factura por toda la cuenta.<?php if ($cuenta['id']): ?> ¿Cada quien paga lo suyo? <button class="enlace" id="cobro-dividir">Divida la cuenta</button><?php endif; ?></p>
    </header>
    <div class="cuerpo-dialogo">
      <?php if (!$puedeCobrar): ?>
        <div class="aviso fila-entre"><span><?= $turno ? 'Su turno está abierto en ' . e($turno['tienda']) . '. Ciérrelo antes de cobrar aquí.' : 'Para cobrar, abra su turno de caja.' ?></span>
          <a class="btn" href="index.php?p=caja"><i class="bi bi-unlock-fill" aria-hidden="true"></i> Ir a Turno de caja</a></div>
      <?php endif; ?>
      <ul class="lineas" id="cobro-lineas"></ul>
      <?= $facturarHtml ?>
      <p class="aviso error" id="cobro-error" role="alert" hidden></p>
    </div>
    <footer>
      <button class="btn texto" data-cerrar>Cancelar</button>
      <button class="btn primario" id="btn-facturar" disabled <?= $puedeCobrar ? '' : 'data-sin-turno' ?>><i class="bi bi-receipt-cutoff" aria-hidden="true"></i> <span>Facturar</span></button>
    </footer>
  </div>
</dialog>
<?php endif; ?>

<!-- Armador de combos -->
<dialog id="dlg-combo" class="dialogo">
  <form method="dialog" id="form-combo">
    <header><h2 id="combo-titulo"></h2><p class="tenue" id="combo-desc"></p></header>
    <div id="combo-grupos"></div>
    <footer>
      <div class="cantidad">
        <button type="button" class="btn" data-delta="-1">−</button>
        <output id="combo-cant">1</output>
        <button type="button" class="btn" data-delta="1">+</button>
      </div>
      <button value="cancelar" class="btn texto" formnovalidate>Cancelar</button>
      <button value="ok" class="btn primario" id="combo-ok"><i class="bi bi-plus-lg" aria-hidden="true"></i> Agregar</button>
    </footer>
  </form>
</dialog>

<!-- Factura emitida: siempre muestra el cambio y el enlace, aunque el navegador bloquee la ventana de la factura -->
<dialog id="dlg-listo" class="dialogo">
  <div class="dialogo-cuerpo centro">
    <h2>Factura emitida</h2>
    <p class="mono" id="listo-numero"></p>
    <p>Total cobrado: <b id="listo-total"></b></p>
    <p class="cambio-grande" id="listo-cambio" hidden></p>
    <a class="btn grande primario" id="listo-ver" target="_blank" rel="noopener"><i class="bi bi-printer-fill" aria-hidden="true"></i> Ver e imprimir factura</a>
    <button class="btn grande" id="listo-seguir"><?= $cuenta ? '<i class="bi bi-grid-3x3-gap-fill" aria-hidden="true"></i> Volver a mesas' : '<i class="bi bi-cart3" aria-hidden="true"></i> Nueva venta' ?></button>
  </div>
</dialog>

<!-- Dejar en espera (venta rápida) y mover de mesa -->
<dialog id="dlg-destino" class="dialogo">
  <form class="dialogo-cuerpo" id="form-destino">
    <h2 id="destino-titulo"></h2>
    <label>Mesa <select id="destino-mesa"></select></label>
    <label>Cliente o referencia <input id="destino-nombre" maxlength="60" autocomplete="off"></label>
    <p class="aviso error" data-error hidden></p>
    <div class="acciones"><button type="button" class="btn texto" data-cerrar>Volver</button><button class="btn primario" id="destino-ok"><i class="bi bi-check-lg" aria-hidden="true"></i> <span>Guardar</span></button></div>
  </form>
</dialog>

<!-- Quitar un artículo guardado o cancelar la cuenta: siempre con motivo -->
<dialog id="dlg-motivo" class="dialogo">
  <form class="dialogo-cuerpo" id="form-motivo">
    <h2 id="motivo-titulo"></h2>
    <label id="motivo-cant-bloque">Cuántas unidades <input type="number" id="motivo-cant" min="1" value="1"></label>
    <label>Motivo <input id="motivo-texto" required minlength="4" maxlength="150" autocomplete="off" placeholder="Cliente cambió de opinión, error al anotar…"></label>
    <fieldset class="chips" id="motivo-preparado"><legend>¿Ya se preparó o se sirvió?</legend>
      <label><input type="radio" name="preparado" value="0" required> No, no se gastó nada</label>
      <label><input type="radio" name="preparado" value="1"> Sí, sale como merma</label>
    </fieldset>
    <div id="motivo-baja" aria-live="polite"></div>
    <p class="ayuda">Queda registrado con su nombre y lo ve el gerente.</p>
    <p class="aviso error" data-error hidden></p>
    <div class="acciones"><button type="button" class="btn texto" data-cerrar>Volver</button><button class="btn primario" id="motivo-ok"><i class="bi bi-check-lg" aria-hidden="true"></i> Confirmar</button></div>
  </form>
</dialog>

<!-- Dividir la cuenta -->
<dialog id="dlg-dividir" class="dialogo">
  <form class="dialogo-cuerpo" id="form-dividir">
    <h2>Dividir la cuenta</h2>
    <p class="tenue chico">Elija qué va en la otra cuenta. Cada cuenta se cobra con su propia factura y las promociones se calculan por separado.</p>
    <div id="dividir-lineas"></div>
    <div class="fila">
      <label>Pasar a <select id="dividir-destino"></select></label>
      <label id="dividir-nombre-bloque">Nombre <input id="dividir-nombre" maxlength="60" autocomplete="off" placeholder="Ej.: Ana"></label>
    </div>
    <p class="aviso error" data-error hidden></p>
    <div class="acciones"><button type="button" class="btn texto" data-cerrar>Volver</button><button class="btn primario" id="dividir-ok" disabled><i class="bi bi-layout-split" aria-hidden="true"></i> Separar</button></div>
    <hr>
    <label>¿En partes iguales? Personas <input type="number" id="partes" min="2" max="50" class="corto" inputmode="numeric"></label>
    <p id="partes-res" aria-live="polite"></p>
  </form>
</dialog>
<?php layout_fin(['assets/pos.js']); ?>
