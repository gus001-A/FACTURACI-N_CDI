<?php

namespace App\Http\Controllers;

use App\Models\SysLog;
use App\Models\User;
use App\Support\Sat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Acciones del propio usuario desde el menú de su cuenta. */
class CuentaController extends Controller
{
    private function reglaPassword(): array
    {
        return ['required', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()];
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'actual' => ['required', 'current_password'],
            'password' => [...$this->reglaPassword(), 'different:actual'],
        ], ['actual.current_password' => 'La contraseña actual no es correcta.', 'password.different' => 'La nueva contraseña debe ser distinta de la actual.'],
            ['actual' => 'contraseña actual', 'password' => 'nueva contraseña']);

        $u = $request->user();
        $u->forceFill(['password' => $data['password'], 'debe_cambiar_password' => false, 'updated_by' => $u->id])->save();
        SysLog::registrar('usuarios', $u, 'Cambio de contraseña propia');

        return back()->with('success', 'Tu contraseña se actualizó.');
    }

    /** Pantalla obligatoria cuando entra con una contraseña temporal. */
    public function nuevaPassword(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->debe_cambiar_password) {
            return redirect('/');
        }

        return Inertia::render('Auth/NuevaPassword', ['nombre' => $request->user()->nombres ?: $request->user()->name]);
    }

    public function guardarNuevaPassword(Request $request): RedirectResponse
    {
        $u = $request->user();
        abort_unless($u->debe_cambiar_password, 403);
        $data = $request->validate(['password' => $this->reglaPassword()], [], ['password' => 'nueva contraseña']);
        if (password_verify($data['password'], $u->password)) {
            return back()->withErrors(['password' => 'Elige una contraseña distinta de la temporal.']);
        }

        $u->forceFill(['password' => $data['password'], 'debe_cambiar_password' => false, 'updated_by' => $u->id])->save();
        SysLog::registrar('usuarios', $u, 'Cambio de contraseña temporal');

        return redirect('/')->with('success', '¡Listo! Ya puedes trabajar con tu nueva contraseña.');
    }

    /** Editar sus propios datos personales y domicilio. */
    public function datos(Request $request): RedirectResponse
    {
        $u = $request->user();
        $data = $request->validate([
            'nombres' => ['required', 'string', 'max:80'],
            'apellido_paterno' => ['required', 'string', 'max:60'],
            'apellido_materno' => ['nullable', 'string', 'max:60'],
            'fecha_nacimiento' => ['required', 'date', 'before:-15 years', 'after:1900-01-01'],
            'telefono' => ['nullable', 'digits:10'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users')->ignore($u->id)],
            'calle' => ['nullable', 'string', 'max:120'],
            'num_exterior' => ['nullable', 'string', 'max:15'],
            'num_interior' => ['nullable', 'string', 'max:15'],
            'codigo_postal' => ['nullable', 'digits:5'],
            'colonia' => ['nullable', 'string', 'max:100'],
            'municipio' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(Sat::ESTADOS)],
        ], ['fecha_nacimiento.before' => 'Debes tener al menos 15 años.', 'telefono.digits' => 'El teléfono debe tener 10 dígitos.', 'codigo_postal.digits' => 'El código postal debe tener 5 dígitos.'],
            ['nombres' => 'nombre(s)', 'apellido_paterno' => 'apellido paterno', 'fecha_nacimiento' => 'fecha de nacimiento', 'email' => 'correo', 'codigo_postal' => 'código postal']);

        $antes = $u->only(array_keys($data));
        $u->fill([...$data, 'name' => User::nombreCompleto($data['nombres'], $data['apellido_paterno'], $data['apellido_materno'] ?? null), 'updated_by' => $u->id])->save();
        $cambios = collect($data)->keys()->filter(fn ($k) => ($antes[$k] instanceof \DateTimeInterface ? $antes[$k]->format('Y-m-d') : $antes[$k]) != ($u->$k instanceof \DateTimeInterface ? $u->$k->format('Y-m-d') : $u->$k))->map(fn ($k) => str_replace('_', ' ', $k))->implode(', ');
        SysLog::registrar('usuarios', $u, 'Edición de datos propios', $cambios ? "Cambió: $cambios" : 'Sin cambios');

        return back()->with('success', 'Tus datos se actualizaron.');
    }

    /** Cambia la empresa de trabajo sin cerrar sesión. */
    public function empresa(Request $request): RedirectResponse
    {
        $u = $request->user();
        $data = $request->validate(['empresa_id' => ['required', 'integer']]);
        $empresa = $u->empresasDisponibles()->firstWhere('id', $data['empresa_id']);
        abort_unless($empresa, 403, 'No tienes acceso a esa empresa.');

        $u->forceFill(['empresa_activa_id' => $empresa->id])->saveQuietly();
        SysLog::registrar('usuarios', $u, 'Cambio de empresa', "Ahora trabaja en {$empresa->nombre_corto}");

        return back()->with('success', "Ahora trabajas en {$empresa->nombre_corto}.");
    }
}
