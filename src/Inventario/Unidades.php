<?php
declare(strict_types=1);

namespace App\Inventario;

use DomainException;

/**
 * Conversión de medidas. La existencia se guarda siempre en la unidad base (gramos, mililitros o
 * unidades) y se escribe y se muestra en la que usa el restaurante (libras, onzas, galones...).
 */
final class Unidades
{
    /** unidad => [unidad base, cuántas unidades base son, nombre, plural para mostrar] */
    public const TODAS = [
        'u' => ['UNIDAD', 1.0, 'unidad', 'u'],
        'lb' => ['G', 453.59237, 'libra', 'lb'],
        'oz' => ['G', 28.349523125, 'onza', 'oz'],
        'kg' => ['G', 1000.0, 'kilo', 'kg'],
        'g' => ['G', 1.0, 'gramo', 'g'],
        'litro' => ['ML', 1000.0, 'litro', 'litros'],
        'galón' => ['ML', 3785.411784, 'galón', 'galones'],
        'oz fl' => ['ML', 29.5735295625, 'onza líquida', 'oz fl'],
        'ml' => ['ML', 1.0, 'mililitro', 'ml'],
    ];

    public const MEDIDAS = ['G' => 'Peso', 'ML' => 'Líquido', 'UNIDAD' => 'Unidades'];

    /** Como la gente las escribe en Excel. */
    private const ALIAS = [
        '' => 'u', 'unidad' => 'u', 'unidades' => 'u', 'und' => 'u', 'uds' => 'u', 'pza' => 'u', 'pieza' => 'u', 'piezas' => 'u',
        'lbs' => 'lb', 'libra' => 'lb', 'libras' => 'lb', 'onza' => 'oz', 'onzas' => 'oz', 'kgs' => 'kg', 'kilo' => 'kg', 'kilos' => 'kg',
        'gr' => 'g', 'grs' => 'g', 'gramo' => 'g', 'gramos' => 'g', 'l' => 'litro', 'lt' => 'litro', 'lts' => 'litro', 'litros' => 'litro',
        'galon' => 'galón', 'galones' => 'galón', 'gal' => 'galón', 'floz' => 'oz fl', 'fl oz' => 'oz fl', 'ozfl' => 'oz fl',
        'onza líquida' => 'oz fl', 'onzas líquidas' => 'oz fl', 'mililitro' => 'ml', 'mililitros' => 'ml', 'cc' => 'ml',
    ];

    /** Nombre oficial de una unidad escrita a mano; se detiene si no la conoce. */
    public static function leer(string $texto): string
    {
        $u = mb_strtolower(trim($texto));
        $u = self::ALIAS[$u] ?? $u;
        if (!isset(self::TODAS[$u])) {
            throw new DomainException("No conozco la unidad \"$texto\". Use: " . implode(', ', array_keys(self::TODAS)) . '.');
        }
        return $u;
    }

    public static function base(string $unidad): string
    {
        return self::TODAS[$unidad][0];
    }

    public static function factor(string $unidad): float
    {
        return self::TODAS[$unidad][1] ?? 1.0;
    }

    /** @return list<string> unidades en que se puede escribir una medida (G, ML o UNIDAD) */
    public static function de(string $base): array
    {
        return array_keys(array_filter(self::TODAS, fn ($u) => $u[0] === $base));
    }

    /** 2 lb → 907.185 (redondeado como lo guarda la base de datos) */
    public static function aBase(float $cantidad, string $unidad): float
    {
        return round($cantidad * self::factor($unidad), 3);
    }

    public static function deBase(float|string $cantidad, string $unidad): float
    {
        return (float) $cantidad / self::factor($unidad);
    }

    /** Solo el número, en la unidad pedida y sin ceros de más: 12020.198 g en lb → "26.5" */
    public static function num(float|string $base, string $unidad): string
    {
        $n = self::deBase($base, $unidad);
        return self::corto($n);
    }

    /** "26.5 lb", "13 galones", "38 u" */
    public static function fmt(float|string $base, string $unidad): string
    {
        $n = self::num($base, $unidad);
        return $n . ' ' . ($n === '1' ? $unidad : (self::TODAS[$unidad][3] ?? $unidad));
    }

    /** En la unidad que mejor se lee en cocina: onzas (gramos si es menos de una y no es un cuarto exacto), onzas líquidas (o ml) y unidades. */
    public static function enCocina(float $base, string $medida): string
    {
        return self::fmt($base, match ($medida) {
            'G' => $base < self::TODAS['oz'][1] && abs($base / self::TODAS['oz'][1] * 4 - round($base / self::TODAS['oz'][1] * 4)) > .01 ? 'g' : 'oz',
            'ML' => $base < 60 ? 'ml' : 'oz fl',
            default => 'u',
        });
    }

    public static function corto(float $n): string
    {
        $t = number_format($n, abs($n) < 1 ? 3 : 2, '.', ',');
        $t = str_contains($t, '.') ? rtrim(rtrim($t, '0'), '.') : $t;
        return $t === '-0' ? '0' : $t;
    }

    /** Número escrito por una persona: acepta "1,250.5" y "2,5". */
    public static function leerNumero(string|float|int|null $texto): float
    {
        $t = trim((string) $texto);
        if (preg_match('/^-?\d+,\d{1,2}$/', $t)) {
            $t = str_replace(',', '.', $t); // coma decimal
        }
        $t = str_replace(',', '', $t);
        return is_numeric($t) ? (float) $t : 0.0;
    }
}
