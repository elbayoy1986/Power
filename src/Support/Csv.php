<?php
declare(strict_types=1);

namespace App\Support;

use DomainException;

/** Lectura de los CSV que salen de Excel: con coma o punto y coma, UTF-8 o Windows-1252, con o sin BOM. */
final class Csv
{
    /**
     * @param list<string> $requeridas columnas que no pueden faltar
     * @param list<string> $esperadas encabezado completo, para el mensaje de error
     * @return array<int,array<string,string>> número de fila en Excel => [columna => valor]
     */
    public static function leer(string $contenido, array $requeridas, array $esperadas): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido); // BOM de Excel
        if (!mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252'); // "CSV" normal de Excel en Windows
        }
        $lineas = preg_split('/\r\n|\r|\n/', trim($contenido));
        if (count($lineas) < 2) {
            throw new DomainException('El archivo no tiene filas de datos. La primera fila debe ser el encabezado.');
        }
        $sep = substr_count($lineas[0], ';') > substr_count($lineas[0], ',') ? ';' : ','; // Excel en español usa ;
        $enc = array_map(fn ($c) => strtolower(trim($c)), str_getcsv($lineas[0], $sep, '"', ''));
        foreach ($requeridas as $req) {
            if (!in_array($req, $enc, true)) {
                throw new DomainException("Falta la columna \"$req\". Encabezado esperado: " . implode(',', $esperadas));
            }
        }
        $filas = [];
        foreach (array_slice($lineas, 1) as $i => $linea) {
            if (trim($linea, " \t,;") === '') {
                continue;
            }
            $vals = str_getcsv($linea, $sep, '"', '');
            $filas[$i + 2] = array_map('trim', array_combine($enc, array_pad(array_slice($vals, 0, count($enc)), count($enc), '')));
        }
        return $filas;
    }

    /** Se detiene con la lista de filas malas (máximo 15) si hay alguna. @param array<int,string> $errores */
    public static function rechazar(array $errores): void
    {
        if ($errores) {
            throw new DomainException('No se importó nada. Corrija y vuelva a cargar: ' . implode(' · ', array_slice($errores, 0, 15))
                . (count($errores) > 15 ? ' · y ' . (count($errores) - 15) . ' más.' : ''));
        }
    }
}
