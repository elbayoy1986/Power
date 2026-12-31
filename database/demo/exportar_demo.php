<?php
declare(strict_types=1);

/*
 * Escribe en un SQL lo que cambió entre dos bases: la original (el respaldo de producción) y la de
 * demostración generada. Filas nuevas → INSERT, filas cambiadas → UPDATE de las columnas que cambiaron.
 *
 * El SQL resultante:
 *   - empieza con una comprobación: si la base de destino ya no tiene las mismas filas que el respaldo
 *     (alguien vendió, compró o agregó personal después), se detiene sin cambiar nada;
 *   - carga todo dentro de una transacción: o entra completo o no entra nada;
 *   - no toca columnas calculadas (turnos_caja.abierto, cuentas.mesa_activa).
 *
 * Uso: php exportar_demo.php BASE_ORIGINAL BASE_DEMO > datos_demo.sql
 *      (conexión con MYSQL_HOST, MYSQL_USER y MYSQL_PWD; por omisión 127.0.0.1 y root)
 */
[$_, $original, $demo] = $argv + [null, null, null];
if (!$original || !$demo) {
    fwrite(STDERR, "Uso: php exportar_demo.php BASE_ORIGINAL BASE_DEMO > datos_demo.sql\n");
    exit(2);
}
$db = new PDO('mysql:host=' . (getenv('MYSQL_HOST') ?: '127.0.0.1') . ';charset=utf8mb4', getenv('MYSQL_USER') ?: 'root', getenv('MYSQL_PWD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$q = fn (string $sql, array $p = []) => (function () use ($db, $sql, $p) { $st = $db->prepare($sql); $st->execute($p); return $st; })();
$id = fn (string $nombre) => '`' . str_replace('`', '``', $nombre) . '`';
$valor = fn ($v) => $v === null ? 'NULL' : $db->quote((string) $v);

// Tablas en orden de dependencia (primero las referenciadas), para que el SQL se lea de arriba abajo
$tablas = $q("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", [$demo])->fetchAll(PDO::FETCH_COLUMN);
$depende = array_fill_keys($tablas, []);
foreach ($q('SELECT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?', [$demo]) as $r) {
    if ($r['TABLE_NAME'] !== $r['REFERENCED_TABLE_NAME']) {
        $depende[$r['TABLE_NAME']][] = $r['REFERENCED_TABLE_NAME'];
    }
}
$orden = [];
$visitar = function (string $t) use (&$visitar, &$orden, $depende): void {
    if (isset($orden[$t])) {
        return;
    }
    $orden[$t] = false;
    foreach ($depende[$t] as $d) {
        $visitar($d);
    }
    $orden[$t] = true;
};
array_map($visitar, $tablas);

$inserts = [];
$updates = [];
$comprobaciones = [];
$resumen = [];
foreach (array_keys($orden) as $t) {
    $cols = $q('SELECT COLUMN_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$demo, $t])->fetchAll();
    $columnas = array_column(array_filter($cols, fn ($c) => !str_contains(strtoupper($c['EXTRA']), 'GENERATED')), 'COLUMN_NAME');
    $pk = $q("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY ORDINAL_POSITION", [$demo, $t])->fetchAll(PDO::FETCH_COLUMN);
    if (!$pk) {
        throw new RuntimeException("La tabla $t no tiene llave primaria.");
    }
    $lista = implode(', ', array_map($id, $columnas));
    $clave = fn (array $fila) => implode("\x1f", array_map(fn ($c) => (string) $fila[$c], $pk));
    $antes = [];
    foreach ($db->query("SELECT $lista FROM {$id($original)}.{$id($t)}") as $fila) {
        $antes[$clave($fila)] = $fila;
    }
    $nuevas = [];
    $cambios = [];
    $vistas = 0;
    foreach ($db->query("SELECT $lista FROM {$id($demo)}.{$id($t)} ORDER BY " . implode(', ', array_map($id, $pk))) as $fila) {
        $k = $clave($fila);
        if (!isset($antes[$k])) {
            $nuevas[] = '(' . implode(', ', array_map($valor, $fila)) . ')';
            continue;
        }
        $vistas++;
        $set = [];
        foreach ($columnas as $c) {
            if ((string) $fila[$c] !== (string) $antes[$k][$c] || ($fila[$c] === null) !== ($antes[$k][$c] === null)) {
                $set[] = $id($c) . ' = ' . $valor($fila[$c]);
            }
        }
        if ($set) {
            $where = implode(' AND ', array_map(fn ($c) => $id($c) . ' = ' . $valor($fila[$c]), $pk));
            $cambios[] = 'UPDATE ' . $id($t) . ' SET ' . implode(', ', $set) . ' WHERE ' . $where . ';';
        }
    }
    if ($vistas !== count($antes)) {
        throw new RuntimeException("En $t se borraron filas del respaldo: la demostración solo debe agregar o cambiar.");
    }
    if (!$nuevas && !$cambios) {
        continue;
    }
    // La base de destino debe tener exactamente las filas del respaldo en las tablas que se tocan
    $comprobaciones[] = "(SELECT COUNT(*) FROM {$id($t)}) = " . count($antes);
    $resumen[] = sprintf('--   %-24s %6d nuevas %6d actualizadas', $t, count($nuevas), count($cambios));
    foreach (array_chunk($nuevas, 250) as $lote) {
        $inserts[] = "INSERT INTO {$id($t)} ($lista) VALUES\n" . implode(",\n", $lote) . ';';
    }
    $updates = array_merge($updates, $cambios);
}

echo "-- =====================================================================\n";
echo "-- Power POS · DATOS DE DEMOSTRACIÓN para presentar el sistema\n";
echo "-- Generados con los servicios del sistema sobre el respaldo de su base: facturas, ISV, promociones,\n";
echo "-- correlativos CAI, kárdex, comandas, arqueos y propinas cuadran entre sí.\n";
echo "--\n";
echo "-- Importe en phpMyAdmin → su base → Importar (acepta este archivo .sql o el .sql.gz).\n";
echo "-- Saque antes un respaldo: phpMyAdmin → Exportar.\n";
echo "-- Si la base cambió desde el respaldo con que se generó, se detiene con el error\n";
echo "-- \"la_base_cambio_desde_el_respaldo\" y no cambia nada: pida que se regeneren con un respaldo nuevo.\n";
echo "--\n-- Contenido:\n" . implode("\n", $resumen) . "\n";
echo "-- =====================================================================\n";
echo "SET NAMES utf8mb4;\n\n";
echo "-- Comprobación: la base debe estar como en el respaldo\n";
echo "CREATE TEMPORARY TABLE comprobacion_demo (ok TINYINT, CONSTRAINT la_base_cambio_desde_el_respaldo CHECK (ok = 1));\n";
echo "INSERT INTO comprobacion_demo VALUES (IF(\n  " . implode("\n  AND ", $comprobaciones) . ", 1, 0));\n";
echo "DROP TEMPORARY TABLE comprobacion_demo;\n\n";
echo "SET FOREIGN_KEY_CHECKS = 0;\nSTART TRANSACTION;\n\n";
echo implode("\n\n", $inserts) . "\n\n";
echo implode("\n", $updates) . "\n\n";
echo "COMMIT;\nSET FOREIGN_KEY_CHECKS = 1;\n\n";
echo "SELECT COUNT(*) AS facturas_de_demostracion, MIN(DATE(fecha)) AS desde, MAX(DATE(fecha)) AS hasta FROM ventas;\n";
