<?php

namespace App\Http\Controllers;

use App\Models\SysLog;
use App\Models\User;
use App\Support\Roles;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            // Accesos de demostración solo en entorno local (uno por perfil)
            'demo' => app()->isLocal()
                ? User::activos()->orderBy('id')->get()->unique('rol')->values()
                    ->map(fn (User $u) => ['usuario' => $u->usuario, 'nombre' => $u->name, 'rol' => Roles::nombre($u->rol), 'color' => Roles::TODOS[$u->rol]['color'] ?? '#555'])
                : [],
            'demoPassword' => app()->isLocal() ? DatabaseSeeder::PASSWORD_DEMO : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'usuario' => ['required', 'string', 'max:60'],
            'password' => ['required', 'string'],
        ], ['usuario.required' => 'Escribe tu nombre de usuario.'], ['usuario' => 'nombre de usuario', 'password' => 'contraseña']);
        $login = mb_strtolower(trim($data['usuario']));
        // Solo se entra con el nombre de usuario (no con el correo)
        if (str_contains($login, '@')) {
            throw ValidationException::withMessages(['usuario' => 'Entra con tu nombre de usuario (por ejemplo, nombre.apellido), no con tu correo.']);
        }

        $llave = 'login:'.$login.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($llave, 5)) {
            throw ValidationException::withMessages(['usuario' => 'Demasiados intentos. Espera '.RateLimiter::availableIn($llave).' segundos.']);
        }

        $user = User::where('usuario', $login)->first();
        if (! $user || ! Auth::attempt(['email' => $user->email, 'password' => $data['password'], 'activo' => true], $request->boolean('remember'))) {
            RateLimiter::hit($llave, 60);
            if ($user) {
                SysLog::registrar('usuarios', $user, 'Acceso fallido', null, $user->id);
            }
            throw ValidationException::withMessages(['usuario' => $user && ! $user->activo ? 'Tu cuenta está inactiva. Contacta al administrador.' : 'Usuario o contraseña incorrectos.']);
        }

        RateLimiter::clear($llave);
        $request->session()->regenerate();
        $user->forceFill(['ultimo_acceso' => now(), 'ultimo_acceso_ip' => $request->ip()])->saveQuietly();
        SysLog::registrar('usuarios', $user, 'Inicio de sesión');

        // Con contraseña temporal, primero debe elegir una propia
        return $user->debe_cambiar_password ? redirect('/cuenta/nueva-password') : redirect()->intended('/');
    }

    public function destroy(Request $request): RedirectResponse
    {
        SysLog::registrar('usuarios', $request->user(), 'Cierre de sesión');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
