<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Navegación de la plataforma. Hay DOS menús y se elige por dónde trabaja la persona:
 *
 *  - Menú de TIENDA: usuarios con sucursal asignada (cajeros y gerentes de tienda).
 *    Pocas opciones, pensadas para el celular o la tablet de la sucursal.
 *  - Menú ADMINISTRATIVO: usuarios de oficina central (sin sucursal fija): administradores
 *    y gerentes centrales. Lo de cada día va suelto; lo demás, en Catálogo, Abastecimiento y
 *    Configuración.
 *
 * Este archivo es la única fuente de verdad de rutas y permisos: el router (public/index.php)
 * y el menú lateral (views/_layout.php) leen de aquí.
 */
final class Menu
{
    public const TODOS = ['ADMIN', 'GERENTE', 'CAJERO'];
    public const GESTION = ['ADMIN', 'GERENTE'];
    public const SOLO_ADMIN = ['ADMIN'];

    /**
     * Rutas: página => [vista, roles, solo oficina central].
     * "central" = true exige un usuario SIN sucursal fija (el catálogo es de toda la cadena).
     */
    public const RUTAS = [
        'pos'           => ['pos', self::TODOS, false],
        'mesas'         => ['mesas', self::TODOS, false],
        'precuenta'     => ['precuenta', self::TODOS, false],
        'factura'       => ['factura', self::TODOS, false],
        'facturas'      => ['facturas', self::TODOS, false],
        'caja'          => ['caja', self::TODOS, false],
        'cierre'        => ['cierre', self::TODOS, false],
        'cuenta'        => ['cuenta', self::TODOS, false],
        'inventario'    => ['inventario', self::GESTION, false],
        'compras'       => ['compras', self::GESTION, false],
        'produccion'    => ['produccion', self::GESTION, false],
        'conteo'        => ['conteo', self::GESTION, false],
        'erp'           => ['erp', self::GESTION, false],
        'costos'        => ['costos', self::GESTION, false],
        'productos'     => ['productos', self::GESTION, true],
        'recetas'       => ['recetas', self::GESTION, true],
        'ingredientes'  => ['ingredientes', self::GESTION, true],
        'combos'        => ['combos', self::GESTION, true],
        'promociones'   => ['promociones', self::GESTION, true],
        'configuracion' => ['configuracion', self::SOLO_ADMIN, true],
    ];

    /** Secciones de Configuración: clave => [título, descripción, ícono de Bootstrap Icons, color en el resumen]. */
    public const CONFIGURACION = [
        'empresa'     => ['Empresa', 'Razón social, RTN y datos que salen en la factura', 'building', 'rojo'],
        'sucursales'  => ['Sucursales', 'Tiendas, código de establecimiento SAR y estado', 'shop', 'naranja'],
        'cai'         => ['CAI', 'Rangos autorizados por sucursal y punto de emisión', 'receipt-cutoff', 'gris'],
        'usuarios'    => ['Usuarios y roles', 'Quién entra, con qué rol y en qué sucursal', 'people-fill', 'turquesa'],
        'descuentos'  => ['Descuentos de ley', 'Tercera edad, cuarta edad y discapacidad', 'person-check-fill', 'azul'],
        'categorias'  => ['Categorías', 'Grupos del menú y su orden en la caja', 'tags-fill', 'morado'],
        'proveedores' => ['Proveedores', 'A quién se le compra', 'person-badge-fill', 'verde'],
        'parametros'  => ['Parámetros', 'Alertas de CAI, fondo de caja y pie de factura', 'sliders', 'rosa'],
    ];

    /** true = la persona trabaja en una sucursal y ve el menú de tienda. */
    public static function esDeTienda(array $usuario): bool
    {
        return $usuario['tienda_id'] !== null;
    }

    public static function inicio(array $usuario): string
    {
        return self::esDeTienda($usuario) ? 'pos' : 'erp';
    }

    public static function puede(array $usuario, string $pagina): bool
    {
        $r = self::RUTAS[$pagina] ?? null;
        return $r !== null && in_array($usuario['rol'], $r[1], true) && (!$r[2] || !self::esDeTienda($usuario));
    }

    /**
     * Menú visible para el usuario. Cada elemento es un enlace ['texto', 'p', 'icono']
     * o un grupo ['texto', 'icono', 'hijos' => [...]]. Solo incluye lo que el usuario puede abrir.
     */
    public static function para(array $usuario): array
    {
        $menu = self::esDeTienda($usuario) ? self::tienda() : self::administrativo();
        $visible = [];
        foreach ($menu as $item) {
            if (isset($item['hijos'])) {
                $item['hijos'] = array_values(array_filter($item['hijos'], fn ($h) => self::puede($usuario, self::pagina($h['p']))));
                if ($item['hijos']) {
                    $visible[] = $item;
                }
            } elseif (self::puede($usuario, self::pagina($item['p']))) {
                $visible[] = $item;
            }
        }
        return $visible;
    }

    /** "configuracion&s=cai" → "configuracion" */
    public static function pagina(string $p): string
    {
        return explode('&', $p, 2)[0];
    }

    private static function tienda(): array
    {
        return [
            ['texto' => 'Vender', 'p' => 'pos', 'icono' => 'cart3'],
            ['texto' => 'Mesas', 'p' => 'mesas', 'icono' => 'grid-3x3-gap-fill'],
            ['texto' => 'Turno de caja', 'p' => 'caja', 'icono' => 'cash-stack'],
            ['texto' => 'Facturas', 'p' => 'facturas', 'icono' => 'receipt'],
            ['texto' => 'Mi tienda', 'icono' => 'shop', 'hijos' => [
                ['texto' => 'Producción', 'p' => 'produccion', 'icono' => 'fire', 'nota' => 'Tandas de salsas y masas'],
                ['texto' => 'Conteo físico', 'p' => 'conteo', 'icono' => 'list-check', 'nota' => 'Contar y ajustar la existencia'],
                ['texto' => 'Compras', 'p' => 'compras', 'icono' => 'truck', 'nota' => 'Recibir mercadería'],
                ['texto' => 'Inventario', 'p' => 'inventario', 'icono' => 'clipboard-data', 'nota' => 'Existencias, mermas y traslados'],
                ['texto' => 'Reporte de la tienda', 'p' => 'erp', 'icono' => 'bar-chart-fill', 'nota' => 'Ventas, costo de la comida y diferencias de caja'],
            ]],
        ];
    }

    private static function administrativo(): array
    {
        $config = [['texto' => 'Resumen', 'p' => 'configuracion', 'icono' => 'ui-checks-grid', 'nota' => 'Estado de toda la configuración']];
        foreach (self::CONFIGURACION as $clave => [$titulo, $nota, $icono]) {
            $config[] = ['texto' => $titulo, 'p' => 'configuracion&s=' . $clave, 'icono' => $icono, 'nota' => $nota];
        }
        return [
            ['texto' => 'Tablero', 'p' => 'erp', 'icono' => 'speedometer2'],
            ['texto' => 'Vender', 'p' => 'pos', 'icono' => 'cart3'],
            ['texto' => 'Mesas', 'p' => 'mesas', 'icono' => 'grid-3x3-gap-fill'],
            ['texto' => 'Turno de caja', 'p' => 'caja', 'icono' => 'cash-stack'],
            ['texto' => 'Facturas', 'p' => 'facturas', 'icono' => 'receipt'],
            ['texto' => 'Catálogo', 'icono' => 'tag-fill', 'hijos' => [
                ['texto' => 'Productos', 'p' => 'productos', 'icono' => 'tag', 'nota' => 'Alta, precios y carga masiva'],
                ['texto' => 'Recetas', 'p' => 'recetas', 'icono' => 'journal-text', 'nota' => 'Qué lleva cada plato y cuánto cuesta'],
                ['texto' => 'Combos', 'p' => 'combos', 'icono' => 'collection-fill', 'nota' => 'Grupos de selección y recargos'],
                ['texto' => 'Promociones', 'p' => 'promociones', 'icono' => 'percent', 'nota' => 'Mix & match por día, hora y sucursal'],
            ]],
            ['texto' => 'Abastecimiento', 'icono' => 'box-seam-fill', 'hijos' => [
                ['texto' => 'Compras', 'p' => 'compras', 'icono' => 'truck', 'nota' => 'Facturas de proveedor'],
                ['texto' => 'Ingredientes', 'p' => 'ingredientes', 'icono' => 'basket2-fill', 'nota' => 'Qué se compra y cómo viene'],
                ['texto' => 'Producción', 'p' => 'produccion', 'icono' => 'fire', 'nota' => 'Tandas de salsas y masas'],
                ['texto' => 'Inventario', 'p' => 'inventario', 'icono' => 'clipboard-data', 'nota' => 'Existencias, ajustes, traslados y kárdex'],
                ['texto' => 'Conteo físico', 'p' => 'conteo', 'icono' => 'list-check', 'nota' => 'Contar y ajustar la existencia'],
            ]],
            ['texto' => 'Configuración', 'icono' => 'gear-fill', 'hijos' => $config],
        ];
    }
}
