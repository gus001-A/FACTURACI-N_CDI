<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Solo el súper usuario y el administrador entran a la gestión de usuarios. */
class GestionaUsuarios
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->gestionaUsuarios(), 403, 'Tu perfil no tiene acceso a la gestión de usuarios.');

        return $next($request);
    }
}
