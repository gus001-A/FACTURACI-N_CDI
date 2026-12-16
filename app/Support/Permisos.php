<?php

namespace App\Support;

/**
 * Permisos que se asignan a cada usuario por empresa.
 * El súper usuario los tiene todos en todas las empresas.
 */
class Permisos
{
    public const TODOS = [
        'facturar' => ['nombre' => 'Emitir facturas', 'descripcion' => 'Individual, masiva y público en general'],
        'notas' => ['nombre' => 'Notas de venta', 'descripcion' => 'Crear notas con folio por giro'],
        'prefacturas' => ['nombre' => 'Prefacturas', 'descripcion' => 'Borradores antes de timbrar'],
        'clientes' => ['nombre' => 'Clientes', 'descripcion' => 'Alta y edición de receptores'],
        'articulos' => ['nombre' => 'Catálogo de artículos', 'descripcion' => 'Productos y servicios con sus claves del SAT'],
        'consultar' => ['nombre' => 'Consultar CFDI', 'descripcion' => 'Registro de emitidos y recibidos'],
        'cancelar' => ['nombre' => 'Cancelar CFDI', 'descripcion' => 'Solicitar cancelaciones ante el SAT'],
        'conciliar' => ['nombre' => 'Conciliación bancaria', 'descripcion' => 'Importar estados de cuenta y conciliar movimientos'],
    ];

    /** Permisos que puede tener un perfil (el capturista solo genera documentos). */
    public static function permitidos(string $rol): array
    {
        return match ($rol) {
            Roles::CAPTURISTA => ['facturar', 'notas', 'prefacturas', 'clientes', 'articulos'],
            default => array_keys(self::TODOS),
        };
    }

    /** Permisos con los que se asigna una empresa por omisión. */
    public static function predeterminados(string $rol): array
    {
        return self::permitidos($rol);
    }

    public static function catalogo(): array
    {
        return collect(self::TODOS)->map(fn ($p, $k) => ['value' => $k, ...$p])->values()->all();
    }

    public static function nombres(array $claves): string
    {
        return collect($claves)->map(fn ($k) => self::TODOS[$k]['nombre'] ?? $k)->implode(', ');
    }
}
