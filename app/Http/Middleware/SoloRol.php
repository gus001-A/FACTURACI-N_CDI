<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Restringe una ruta a ciertos perfiles: ->middleware('rol:super,admin') */
class SoloRol
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        abort_unless(in_array($request->user()?->rol, $roles, true), 403, 'Tu perfil no tiene acceso a este módulo.');

        return $next($request);
    }
}
