<?php
declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = $GLOBALS['config']['db'];
            self::$pdo = new PDO($c['dsn'], $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            self::$pdo->exec("SET time_zone = '-06:00'");
        }
        return self::$pdo;
    }

    /** Ejecuta $fn dentro de una transacción: todo o nada. Si ya hay una abierta, se suma a ella. */
    public static function transaccion(PDO $db, callable $fn): mixed
    {
        if ($db->inTransaction()) {
            return $fn();
        }
        $db->beginTransaction();
        try {
            $r = $fn();
            $db->commit();
            return $r;
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
