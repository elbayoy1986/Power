<?php
/*
 * Prepara Power POS en una computadora local. Lo ejecuta iniciar.bat / iniciar.sh en cada arranque:
 *   - la primera vez crea la base de datos con los datos de demostración;
 *   - si la base es de una versión anterior, le aplica las migraciones que le falten;
 *   - si ya está al día, no toca nada: sus ventas y productos se conservan.
 */
declare(strict_types=1);

function terminar(string $msg): never
{
    fwrite(STDERR, "\n  No se pudo iniciar Power POS.\n  $msg\n\n");
    exit(1);
}

if (PHP_VERSION_ID < 80100) {
    terminar('Se necesita PHP 8.1 o superior y esta computadora tiene ' . PHP_VERSION . '. Instale la version mas reciente de XAMPP.');
}
foreach (['pdo_mysql', 'mbstring'] as $ext) {
    if (!extension_loaded($ext)) {
        terminar("Falta la extension $ext de PHP. Activela en php.ini (quite el ; de la linea extension=$ext).");
    }
}

$raiz = dirname(__DIR__);
$cfg = require is_file("$raiz/config/config.php") ? "$raiz/config/config.php" : "$raiz/config/config.example.php";
if (!preg_match('/dbname=([A-Za-z0-9_]+)/', $cfg['db']['dsn'], $m)) {
    terminar('config/config.php no indica el nombre de la base de datos (dbname=...).');
}
$base = $m[1];
$dsn = preg_replace('/dbname=[A-Za-z0-9_]+;?/', '', $cfg['db']['dsn']);

// MySQL puede tardar unos segundos en estar listo si se acaba de encender
$db = null;
for ($i = 0; $i < 15 && !$db; $i++) {
    try {
        $db = new PDO($dsn, $cfg['db']['user'], $cfg['db']['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), '[1045]')) {
            terminar('MySQL rechazo el usuario o la contrasena. Copie config/config.example.php como config/config.php y escriba los suyos.');
        }
        if ($i === 0) {
            echo "  Esperando a MySQL...\n";
        }
        sleep(1);
    }
}
if (!$db) {
    terminar('MySQL no esta encendido. Abra el Panel de Control de XAMPP y presione "Start" en MySQL.');
}

/**
 * Ejecuta un archivo .sql sentencia por sentencia sobre la base elegida (ignora CREATE DATABASE y USE).
 * $reanudar: si una migración se cortó a medias (apagón), salta lo que ya quedó creado y sigue.
 */
function ejecutar(PDO $db, string $archivo, bool $reanudar = false): void
{
    $sql = preg_replace('/^\s*--.*$/m', '', (string) file_get_contents($archivo));
    foreach (preg_split('/;[ \t]*(?:--[^\n]*)?\r?(?:\n|$)/', $sql) as $s) {
        $s = trim($s);
        if ($s !== '' && !preg_match('/^(CREATE\s+DATABASE|USE)\b/i', $s)) {
            try {
                $db->exec($s);
            } catch (PDOException $e) {
                // 1050 la tabla ya existe, 1060 la columna ya existe, 1061 el índice ya existe
                if (!$reanudar || !in_array($e->errorInfo[1] ?? 0, [1050, 1060, 1061], true)) {
                    throw $e;
                }
            }
        }
    }
}

$db->exec("CREATE DATABASE IF NOT EXISTS `$base` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->exec("USE `$base`");
$tablas = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
try {
    if (!$tablas) {
        echo "  Creando la base de datos \"$base\" con datos de demostracion...\n";
        ejecutar($db, "$raiz/database/schema.sql");
        ejecutar($db, "$raiz/database/seed.sql");
    } else {
        // ultima tabla que crea cada migracion => archivo
        foreach (['turnos_caja' => '002_caja_compras_inventario', 'parametros' => '003_configuracion', 'mesas' => '004_mesas_cuentas',
                  'receta_ingredientes' => '005_recetas'] as $tabla => $archivo) {
            if (!in_array($tabla, $tablas, true)) {
                echo "  Actualizando la base de datos ($archivo)...\n";
                ejecutar($db, "$raiz/database/migraciones/$archivo.sql", true);
            }
        }
    }
} catch (PDOException $e) {
    if (!$tablas) {
        $db->exec("DROP DATABASE `$base`"); // estaba vacia: se deja como al principio para poder reintentar
    }
    terminar('Error al preparar la base de datos: ' . $e->getMessage());
}

echo "\n  Power POS listo.\n\n  En esta computadora:  http://127.0.0.1:8080\n";
if (in_array('red', $argv, true)) {
    $ip = gethostbyname((string) gethostname());
    if (str_starts_with($ip, '127.') && $s = @stream_socket_client('udp://8.8.8.8:53')) { // no envia nada: solo pregunta por que red saldria
        $ip = explode(':', (string) stream_socket_get_name($s, false))[0];
    }
    echo "  En celulares y tablets del mismo WiFi:  http://$ip:8080\n";
}
echo "\n  Deje esta ventana abierta mientras lo usa. Para apagarlo, cierrela.\n\n";
