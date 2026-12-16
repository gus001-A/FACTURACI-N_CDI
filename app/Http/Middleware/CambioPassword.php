<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Con contraseña temporal solo puede elegir una nueva o cerrar sesión. */
class CambioPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->debe_cambiar_password && ! $request->is('cuenta/nueva-password', 'logout')) {
            return redirect('/cuenta/nueva-password');
        }

        return $next($request);
    }
}
