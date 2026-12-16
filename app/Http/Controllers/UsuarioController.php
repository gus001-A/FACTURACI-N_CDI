<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Models\SysLog;
use App\Models\User;
use App\Support\Permisos;
use App\Support\Roles;
use App\Support\Sat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UsuarioController extends Controller
{
    public function index(Request $request): Response
    {
        $yo = $request->user();

        return Inertia::render('Usuarios/Index', [
            'usuarios' => User::with(['empresas:id,nombre_corto,color', 'creador:id,name', 'editor:id,name'])->orderBy('name')->get()
                ->map(fn (User $u) => $this->fila($u, $yo)),
            'roles' => Roles::catalogo(),
            'asignables' => Roles::asignables($yo->rol),
            // El administrador solo puede dar acceso a las empresas en las que él trabaja
            'empresas' => $yo->empresasDisponibles()->map(fn ($e) => $e->only('id', 'rfc', 'nombre_corto', 'razon_social', 'color'))->values(),
            'permisos' => Permisos::catalogo(),
            'estados' => Sat::ESTADOS,
            'permitidos' => collect(Roles::TODOS)->keys()->mapWithKeys(fn ($r) => [$r => Permisos::permitidos($r)]),
        ]);
    }

    /** Detalle: historial de la cuenta (trazabilidad) y movimientos que hizo la persona en el sistema. */
    public function show(User $usuario): array
    {
        $fila = fn ($l) => ['id' => $l->id, 'modulo' => $l->modulo, 'registro' => $l->registro, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip];

        return [
            'historial' => SysLog::with('usuario:id,name')
                ->where('tabla', 'users')->where('registro_id', $usuario->id)
                ->latest('id')->limit(40)->get()->map($fila),
            'movimientos' => SysLog::with('usuario:id,name')
                ->where('usuario_id', $usuario->id)
                ->latest('id')->limit(60)->get()->map($fila),
            'accesos' => SysLog::where('tabla', 'users')->where('registro_id', $usuario->id)
                ->whereIn('accion', ['Inicio de sesión', 'Acceso fallido'])
                ->latest('id')->limit(8)->get()
                ->map(fn ($l) => ['id' => $l->id, 'ok' => $l->accion === 'Inicio de sesión', 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip]),
        ];
    }

    /** Sugiere un nombre de usuario único a partir del nombre. */
    public function sugerir(Request $request): array
    {
        return ['usuario' => User::generarUsuario((string) $request->query('nombres', ''), (string) $request->query('paterno', ''), $request->integer('ignorar') ?: null)];
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validar($request);
        $yo = $request->user();

        $temporal = $data['password'] ?: User::passwordTemporal();

        $u = DB::transaction(function () use ($data, $yo, $temporal) {
            $u = User::create([...Arr::except($data, ['empresas', 'password', 'debe_cambiar_password']), 'password' => $temporal, 'created_by' => $yo->id, 'updated_by' => $yo->id]);
            $u->forceFill(['debe_cambiar_password' => $data['debe_cambiar_password']])->save();
            $u->empresas()->sync($data['empresas']);

            return $u;
        });
        SysLog::registrar('usuarios', $u, 'Alta de usuario', 'Perfil: '.Roles::nombre($u->rol).$this->resumenEmpresas($data['empresas']));

        return back()->with('success', "Usuario {$u->name} creado.")->with('credenciales', $this->credenciales($u, $temporal, 'creada'));
    }

    public function update(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        abort_unless($yo->puedeAdministrar($usuario), 403, 'No puedes modificar a este usuario.');
        $data = $this->validar($request, $usuario);

        if ($usuario->is($yo) && ($data['rol'] !== $yo->rol || ! $data['activo'])) {
            abort(422, 'No puedes cambiar tu propio perfil ni desactivar tu cuenta.');
        }
        $this->protegerUltimoSuper($usuario, $data['rol'], $data['activo']);

        $etiquetas = ['name' => 'nombre', 'usuario' => 'usuario', 'email' => 'correo', 'rol' => 'perfil', 'activo' => 'estado', 'telefono' => 'teléfono',
            'fecha_nacimiento' => 'fecha de nacimiento', 'calle' => 'calle', 'num_exterior' => 'número exterior', 'num_interior' => 'número interior',
            'codigo_postal' => 'código postal', 'colonia' => 'colonia', 'municipio' => 'municipio', 'estado' => 'estado (domicilio)', 'debe_cambiar_password' => 'cambio de contraseña obligatorio'];
        $antes = collect(array_keys($etiquetas))->mapWithKeys(fn ($k) => [$k => $k === 'fecha_nacimiento' ? $usuario->fecha_nacimiento?->format('Y-m-d') : $usuario->$k])->all();
        $empresasAntes = $this->permisosActuales($usuario);

        // Las empresas que el administrador no maneja se conservan tal como están
        $fuera = array_diff_key($empresasAntes, array_flip($yo->empresasDisponibles()->pluck('id')->all()));
        $empresas = $data['rol'] === Roles::SUPER ? [] : $data['empresas'] + array_map(fn ($p) => ['permisos' => $p], $fuera);

        DB::transaction(function () use ($usuario, $data, $yo, $empresas) {
            $usuario->fill([...Arr::except($data, ['empresas', 'password', 'debe_cambiar_password']), 'updated_by' => $yo->id]);
            $usuario->forceFill(['debe_cambiar_password' => $data['debe_cambiar_password']]);
            if ($data['password']) {
                $usuario->password = $data['password'];
            }
            $usuario->save();
            $usuario->empresas()->sync($empresas);
        });

        $usuario->refresh();
        $cambios = collect($antes)->filter(fn ($v, $k) => $v != ($k === 'fecha_nacimiento' ? $usuario->fecha_nacimiento?->format('Y-m-d') : $usuario->$k))->keys()
            ->map(fn ($k) => $etiquetas[$k])->all();
        if ($data['password']) {
            $cambios[] = 'contraseña';
        }
        $despues = $this->permisosActuales($usuario->fresh());
        $empresasCambio = $this->diferenciaEmpresas($empresasAntes, $despues);
        $detalle = trim(($cambios ? 'Cambió: '.implode(', ', $cambios).'. ' : '').$empresasCambio);
        SysLog::registrar('usuarios', $usuario, 'Modificación', $detalle ?: 'Sin cambios');

        $r = back()->with('success', "Usuario {$usuario->name} actualizado.");

        return $data['password'] ? $r->with('credenciales', $this->credenciales($usuario, $data['password'], 'actualizada')) : $r;
    }

    public function estado(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        abort_unless($yo->puedeAdministrar($usuario), 403, 'No puedes modificar a este usuario.');
        abort_if($usuario->is($yo), 422, 'No puedes desactivar tu propia cuenta.');
        $this->protegerUltimoSuper($usuario, $usuario->rol, ! $usuario->activo);

        $usuario->forceFill(['activo' => ! $usuario->activo, 'updated_by' => $yo->id])->save();
        SysLog::registrar('usuarios', $usuario, $usuario->activo ? 'Activación' : 'Desactivación');

        return back()->with('success', $usuario->activo ? "{$usuario->name} puede volver a entrar." : "{$usuario->name} ya no podrá iniciar sesión.");
    }

    /** Restablece la contraseña con una temporal que deberá cambiar al entrar. */
    public function password(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        abort_unless($yo->puedeAdministrar($usuario), 403, 'No puedes restablecer la contraseña de este usuario.');
        abort_if($usuario->is($yo), 422, 'Para tu propia cuenta usa «Cambiar contraseña» en tu menú.');

        $temporal = User::passwordTemporal();
        $usuario->forceFill(['password' => $temporal, 'debe_cambiar_password' => true, 'updated_by' => $yo->id])->save();
        SysLog::registrar('usuarios', $usuario, 'Restablecimiento de contraseña', 'Se generó una contraseña temporal');

        return back()->with('success', "Contraseña de {$usuario->name} restablecida.")->with('credenciales', $this->credenciales($usuario, $temporal, 'restablecida'));
    }

    /** Eliminación lógica: se conserva en la bitácora. */
    public function destroy(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        abort_unless($yo->puedeAdministrar($usuario), 403, 'No puedes eliminar a este usuario.');
        abort_if($usuario->is($yo), 422, 'No puedes eliminar tu propia cuenta.');
        $this->protegerUltimoSuper($usuario, null, false);

        $usuario->forceFill(['activo' => false, 'updated_by' => $yo->id])->save();
        $usuario->delete();
        SysLog::registrar('usuarios', $usuario, 'Eliminación');

        return back()->with('success', "Usuario {$usuario->name} eliminado.");
    }

    private function validar(Request $request, ?User $usuario = null): array
    {
        $yo = $request->user();
        // Compatibilidad: si solo llega «name», se toma como nombre(s)
        if (! $request->filled('nombres') && $request->filled('name')) {
            $request->merge(['nombres' => $request->input('name')]);
        }
        $request->merge([
            'usuario' => mb_strtolower(trim((string) $request->input('usuario'))) ?: User::generarUsuario((string) $request->input('nombres'), (string) $request->input('apellido_paterno'), $usuario?->id),
            // Acepta [id, …] o [{id, permisos}, …]
            'empresas' => collect($request->input('empresas', []))->map(fn ($e) => is_array($e) ? $e : ['id' => $e])->values()->all(),
        ]);
        $data = $request->validate([
            'nombres' => ['required', 'string', 'max:80'],
            'apellido_paterno' => ['required', 'string', 'max:60'],
            'apellido_materno' => ['nullable', 'string', 'max:60'],
            'fecha_nacimiento' => ['required', 'date', 'before:-15 years', 'after:1900-01-01'],
            'calle' => ['nullable', 'string', 'max:120'],
            'num_exterior' => ['nullable', 'string', 'max:15'],
            'num_interior' => ['nullable', 'string', 'max:15'],
            'codigo_postal' => ['nullable', 'digits:5'],
            'colonia' => ['nullable', 'string', 'max:100'],
            'municipio' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(Sat::ESTADOS)],
            'password' => ['nullable', 'string', Password::min(8)->letters()->numbers()],
            'debe_cambiar_password' => ['boolean'],
            'usuario' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9._]+$/', Rule::unique('users')->ignore($usuario?->id)],
            'email' => ['required', 'email', 'max:150', Rule::unique('users')->ignore($usuario?->id)],
            'telefono' => ['nullable', 'digits:10'],
            'rol' => ['required', Rule::in($usuario?->is($yo) ? [$yo->rol] : Roles::asignables($yo->rol))],
            'empresas' => ['array'],
            'empresas.*.id' => ['required', 'integer', 'distinct', Rule::in($yo->empresasDisponibles()->pluck('id')->all())],
            'empresas.*.permisos' => ['nullable', 'array'],
            'empresas.*.permisos.*' => ['string', Rule::in(array_keys(Permisos::TODOS))],
        ], [
            'rol.in' => 'No tienes permiso para asignar ese perfil.',
            'telefono.digits' => 'El teléfono debe tener 10 dígitos.',
            'codigo_postal.digits' => 'El código postal debe tener 5 dígitos.',
            'fecha_nacimiento.before' => 'La persona debe tener al menos 15 años.',
            'usuario.regex' => 'El usuario solo puede tener minúsculas, números, punto y guion bajo.',
            'usuario.unique' => 'Ese nombre de usuario ya está ocupado.',
            'empresas.*.id.in' => 'No puedes asignar esa empresa.',
        ], ['nombres' => 'nombre(s)', 'apellido_paterno' => 'apellido paterno', 'apellido_materno' => 'apellido materno', 'fecha_nacimiento' => 'fecha de nacimiento',
            'num_exterior' => 'número exterior', 'num_interior' => 'número interior', 'codigo_postal' => 'código postal', 'password' => 'contraseña temporal',
            'usuario' => 'nombre de usuario', 'email' => 'correo', 'rol' => 'perfil', 'empresas' => 'empresas']);
        $data['name'] = User::nombreCompleto($data['nombres'], $data['apellido_paterno'] ?? null, $data['apellido_materno'] ?? null);
        $data['password'] = $data['password'] ?? null;
        $data['debe_cambiar_password'] = $request->boolean('debe_cambiar_password', true);

        // Capturistas y administradores trabajan solo en las empresas asignadas
        if ($data['rol'] !== Roles::SUPER && empty($data['empresas'])) {
            throw ValidationException::withMessages(['empresas' => 'Asigna al menos una empresa en la que podrá trabajar.']);
        }

        // Permisos por empresa: solo los que admite el perfil; sin indicar, los predeterminados
        $permitidos = Permisos::permitidos($data['rol']);
        $empresas = [];
        foreach ($data['empresas'] ?? [] as $i => $e) {
            $p = array_key_exists('permisos', $e) && $e['permisos'] !== null ? array_values(array_intersect($e['permisos'], $permitidos)) : Permisos::predeterminados($data['rol']);
            if (! $p) {
                throw ValidationException::withMessages(["empresas.$i.permisos" => 'Marca al menos un permiso en cada empresa asignada.']);
            }
            $empresas[$e['id']] = ['permisos' => $p];
        }
        $data['empresas'] = $data['rol'] === Roles::SUPER ? [] : $empresas;
        // El estado no se captura en el formulario: las altas nacen activas y se activan o desactivan con su acción propia
        $data['activo'] = $usuario?->activo ?? true;

        return $data;
    }

    /** @return array<int, array<string>> empresa_id => permisos */
    private function permisosActuales(User $u): array
    {
        return $u->empresas()->get()->mapWithKeys(fn ($e) => [$e->id => $e->pivot->permisos ?? []])->all();
    }

    private function resumenEmpresas(array $empresas): string
    {
        if (! $empresas) {
            return '. Todas las empresas';
        }
        $nombres = Empresa::whereIn('id', array_keys($empresas))->pluck('nombre_corto', 'id');

        return '. '.collect($empresas)->map(fn ($e, $id) => ($nombres[$id] ?? $id).' ('.Permisos::nombres($e['permisos']).')')->implode('; ');
    }

    private function diferenciaEmpresas(array $antes, array $despues): string
    {
        $nombres = Empresa::withTrashed()->whereIn('id', array_keys($antes + $despues))->pluck('nombre_corto', 'id');
        $partes = [];
        foreach (array_diff_key($despues, $antes) as $id => $p) {
            $partes[] = 'Asignó '.$nombres[$id].' ('.Permisos::nombres($p).')';
        }
        foreach (array_diff_key($antes, $despues) as $id => $p) {
            $partes[] = 'Quitó '.$nombres[$id];
        }
        foreach (array_intersect_key($despues, $antes) as $id => $p) {
            $mas = array_diff($p, $antes[$id]);
            $menos = array_diff($antes[$id], $p);
            if ($mas || $menos) {
                $partes[] = 'Permisos en '.$nombres[$id].': '.trim(($mas ? '+ '.Permisos::nombres($mas).' ' : '').($menos ? '− '.Permisos::nombres($menos) : ''));
            }
        }

        return $partes ? implode('. ', $partes).'.' : '';
    }

    /** Se muestra una sola vez al administrador para que se las comparta a la persona. */
    private function credenciales(User $u, string $temporal, string $motivo): array
    {
        return ['nombre' => $u->name, 'usuario' => $u->usuario, 'email' => $u->email, 'password' => $temporal, 'motivo' => $motivo];
    }

    private function protegerUltimoSuper(User $usuario, ?string $rolNuevo, bool $activo): void
    {
        if ($usuario->esSuper() && ($rolNuevo !== Roles::SUPER || ! $activo)) {
            $otros = User::where('rol', Roles::SUPER)->activos()->whereKeyNot($usuario->id)->count();
            abort_if($otros === 0, 422, 'Debe quedar al menos un súper usuario activo.');
        }
    }

    private function fila(User $u, User $yo): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'usuario' => $u->usuario,
            'nombres' => $u->nombres,
            'apellido_paterno' => $u->apellido_paterno,
            'apellido_materno' => $u->apellido_materno,
            'fecha_nacimiento' => $u->fecha_nacimiento?->format('Y-m-d'),
            ...$u->only('calle', 'num_exterior', 'num_interior', 'codigo_postal', 'colonia', 'municipio', 'estado'),
            'email' => $u->email,
            'telefono' => $u->telefono,
            'rol' => $u->rol,
            'rol_nombre' => Roles::nombre($u->rol),
            'activo' => $u->activo,
            'estado_txt' => $u->activo ? 'Activo' : 'Inactivo',
            'empresas' => $u->empresas->map(fn ($e) => [...$e->only('id', 'nombre_corto', 'color'), 'permisos' => $u->permisosEn($e)]),
            'ultimo_acceso' => $u->ultimo_acceso?->format('Y-m-d H:i'),
            'ultimo_acceso_ip' => $u->ultimo_acceso_ip,
            'temporal' => $u->debe_cambiar_password,
            'creado' => $u->created_at?->format('Y-m-d H:i'),
            'creado_por' => $u->creador?->name,
            'modificado' => $u->updated_at?->format('Y-m-d H:i'),
            'modificado_por' => $u->editor?->name,
            'editable' => $yo->puedeAdministrar($u),
            'yo' => $u->is($yo),
        ];
    }
}
