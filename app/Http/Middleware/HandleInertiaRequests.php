<?php

namespace App\Http\Middleware;

use App\Support\Permisos;
use App\Support\Roles;
use App\Support\Sat;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $u = $request->user();
        $disponibles = $u?->empresasDisponibles();
        $activa = $u?->empresaDeTrabajo($disponibles);

        return [
            ...parent::share($request),
            'appName' => config('app.name'),
            'auth' => [
                'user' => $u ? [
                    'id' => $u->id,
                    'nombre' => $u->name,
                    'email' => $u->email,
                    'rol' => $u->rol,
                    'rol_nombre' => Roles::nombre($u->rol),
                    'rol_color' => Roles::TODOS[$u->rol]['color'] ?? '#555',
                    'usuarios' => $u->gestionaUsuarios(),
                    'usuario' => $u->usuario,
                    'datos' => [
                        ...$u->only('nombres', 'apellido_paterno', 'apellido_materno', 'telefono', 'email', 'calle', 'num_exterior', 'num_interior', 'codigo_postal', 'colonia', 'municipio', 'estado'),
                        'fecha_nacimiento' => $u->fecha_nacimiento?->format('Y-m-d'),
                    ],
                    'ultimo_acceso' => $u->ultimo_acceso?->format('Y-m-d H:i'),
                ] : null,
                // Empresa de trabajo (se cambia desde la barra superior) y permisos en ella
                'empresa' => $activa ? [...$activa->only('id', 'rfc', 'nombre_corto', 'razon_social', 'color'), 'permisos' => $u->permisosEn($activa)] : null,
                'empresas' => $disponibles?->map(fn ($e) => $e->only('id', 'rfc', 'razon_social', 'nombre_corto', 'color'))->values() ?? [],
            ],
            'estados' => Sat::ESTADOS,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'nota' => fn () => $request->session()->get('nota'), // nota recién emitida: se abre su PDF
                'prefactura' => fn () => $request->session()->get('prefactura'), // prefactura recién guardada: se abre su PDF
                'factura' => fn () => $request->session()->get('factura'), // factura recién timbrada
                'carga_emitidos' => fn () => $request->session()->get('carga_emitidos'),
                'carga_recibidos' => fn () => $request->session()->get('carga_recibidos'), // carga de CFDI recibidos: se resaltan sus CFDI
                'credenciales' => fn () => $request->session()->get('credenciales'),
            ],
        ];
    }
}
