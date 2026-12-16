<?php

namespace App\Support;

/**
 * Perfiles del sistema (presentación «FACTURACION SISTEMA», lámina de usuarios):
 * - super: ve y administra todos los módulos.
 * - admin: asigna empresas, ve el registro de facturas y genera facturas.
 * - capturista: solo genera facturas en las empresas que tiene asignadas.
 */
class Roles
{
    public const SUPER = 'super';

    public const ADMIN = 'admin';

    public const CAPTURISTA = 'capturista';

    public const TODOS = [
        self::SUPER => ['nombre' => 'Súper usuario', 'color' => '#7c3aed', 'descripcion' => 'Acceso total: ve y administra todos los módulos, usuarios y configuración.'],
        self::ADMIN => ['nombre' => 'Administrador', 'color' => '#2563eb', 'descripcion' => 'Asigna empresas, consulta el registro de facturas y genera facturas.'],
        self::CAPTURISTA => ['nombre' => 'Capturista', 'color' => '#0d9488', 'descripcion' => 'Solo genera facturas en las empresas que tiene asignadas.'],
    ];

    public static function nombre(?string $rol): string
    {
        return self::TODOS[$rol]['nombre'] ?? (string) $rol;
    }

    /** Perfiles que puede asignar quien administra: el súper usuario todos, el administrador solo capturistas. */
    public static function asignables(string $rol): array
    {
        return match ($rol) {
            self::SUPER => array_keys(self::TODOS),
            self::ADMIN => [self::CAPTURISTA],
            default => [],
        };
    }

    public static function catalogo(): array
    {
        return collect(self::TODOS)->map(fn ($r, $id) => ['value' => $id, 'label' => $r['nombre'], ...$r])->values()->all();
    }
}
