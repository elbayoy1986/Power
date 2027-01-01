<?php
use App\Catalogo\CatalogoRepository;
use App\Mesas\CuentasService;
use App\Mesas\MenuQrService;
use App\Mesas\MesasService;
use App\Support\Auth;
use App\Ventas\CarritoService;

$carrito = new CarritoService($catalogo = new CatalogoRepository($db));
$qr = (new MenuQrService($db, $catalogo, $carrito, new CuentasService($db, $carrito)))->pendientesPorMesa(Auth::tiendaId());
$zonas = (new MesasService($db))->salon(Auth::tiendaId(), $qr);
$esSupervisor = in_array($usuario['rol'], ['ADMIN', 'GERENTE'], true);

require __DIR__ . '/_layout.php';
layout_inicio('Mesas', 'salon', $db);
?>
<div class="fila-entre">
  <h1>Salón</h1>
  <div class="fila">
    <label class="check-linea"><input type="checkbox" id="solo-mias"> Solo mis mesas</label>
  </div>
</div>
<p class="leyenda">
  <span><i class="punto libre"></i>Libre</span><span><i class="punto ocupada"></i>Ocupada</span>
  <span><i class="punto lista"></i>Comida lista para servir</span><span><i class="punto cobrar"></i>Pidió la cuenta</span>
  <span class="tenue" id="resumen-salon"></span>
</p>

<?php if (!$zonas): ?>
  <section class="tarjeta apertura">
    <h2>Esta tienda no tiene mesas</h2>
    <p class="tenue">Para atender en mesa, cree las zonas (Salón, Terraza…) y sus mesas.</p>
    <?php if ($esSupervisor): ?><p>Créelas en <a href="index.php?p=salon_config">Configuración → Salón y cocina</a>.</p>
    <?php else: ?><p>Pida a su gerente que configure el salón.</p><?php endif; ?>
  </section>
<?php endif; ?>

<div id="salon" data-usuario="<?= (int) $usuario['id'] ?>" data-rol="<?= e($usuario['rol']) ?>"
     data-inicial="<?= e(json_encode($zonas, JSON_UNESCAPED_UNICODE)) ?>"></div>
<?php layout_fin(['assets/comun.js', 'assets/salon.js']); ?>
