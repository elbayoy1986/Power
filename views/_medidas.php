<?php
use App\Inventario\Unidades;

/** <option> de las unidades en que se escribe una medida (G, ML o UNIDAD). */
function opciones_unidad(string $base, string $elegida): string
{
    return implode('', array_map(fn ($u) => '<option' . ($u === $elegida ? ' selected' : '') . '>' . e($u) . '</option>', Unidades::de($base)));
}

/** Datos para los cálculos en la pantalla: unidad => [medida, factor, nombre, plural]. */
function unidades_json(): string
{
    return json_encode(Unidades::TODAS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
}

/** Etiqueta de costo %: verde hasta la meta, amarilla hasta 5 puntos más, roja de ahí en adelante. */
function pill_costo(float $costo, float $precioSinIsv, int $meta): string
{
    $pct = $precioSinIsv > 0 ? round($costo / $precioSinIsv * 100, 1) : 0; // se compara lo mismo que se muestra
    return '<span class="pill ' . ($pct > $meta + 5 ? 'mal' : ($pct > $meta ? 'alerta' : 'ok')) . '">' . number_format($pct, 1) . ' %</span>';
}

/** Renglones "cómo se compra": nombre, cuánto trae y unidad. Los agrega y quita assets/medidas.js. */
function editor_presentaciones(array $filas, string $base, string $ver): void
{
    ?>
    <div id="pres" data-ver="<?= e($ver) ?>">
      <?php foreach (array_values($filas) as $i => $p): ?>
        <div class="pres">
          <input name="presentaciones[<?= $i ?>][nombre]" value="<?= e($p['nombre'] ?? '') ?>" maxlength="40" placeholder="Caja 24 lb" aria-label="Nombre de la presentación">
          <input name="presentaciones[<?= $i ?>][trae]" value="<?= e($p['trae'] ?? '') ?>" inputmode="decimal" placeholder="24" aria-label="Cuánto trae">
          <select name="presentaciones[<?= $i ?>][unidad]" aria-label="Unidad"><?= opciones_unidad($base, (string) ($p['unidad'] ?? $ver)) ?></select>
          <button type="button" class="btn texto quitar" aria-label="Quitar presentación">✕</button>
        </div>
      <?php endforeach; ?>
    </div>
    <input type="hidden" name="presentaciones[fin][nombre]" value="">
    <button type="button" class="btn" id="mas-pres"><i class="bi bi-plus-lg" aria-hidden="true"></i> Agregar presentación</button>
    <script>window.UNIDADES = <?= unidades_json() ?>;</script>
    <?php
}

/** Presentaciones guardadas → como se escriben en el formulario. */
function presentaciones_para_form(array $guardadas, string $ver): array
{
    return array_map(fn ($p) => ['nombre' => $p['nombre'], 'trae' => Unidades::num($p['factor'], $ver), 'unidad' => $ver], $guardadas);
}
