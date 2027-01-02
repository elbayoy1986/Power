<?php
/** Pestañas que comparten el reporte de ventas y el de costos, conservando las fechas. */
function pestanas_tablero(string $activa, string $desde, string $hasta): void
{
    echo '<nav class="pestanas" aria-label="Reportes">';
    foreach (['erp' => 'Ventas', 'costos' => 'Costo de la comida'] as $p => $t) {
        echo '<a href="index.php?' . e(http_build_query(['p' => $p, 'desde' => $desde, 'hasta' => $hasta])) . '"' . ($p === $activa ? ' class="activo" aria-current="page"' : '') . '>' . $t . '</a>';
    }
    echo '</nav>';
}
