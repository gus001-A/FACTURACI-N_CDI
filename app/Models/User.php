<?php

namespace App\Models;

use App\Support\Permisos;
use App\Support\Roles;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = ['name', 'nombres', 'apellido_paterno', 'apellido_materno', 'fecha_nacimiento', 'calle', 'num_exterior', 'num_interior', 'codigo_postal', 'colonia', 'municipio', 'estado', 'usuario', 'email', 'password', 'telefono', 'rol', 'activo', 'created_by', 'updated_by'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'ultimo_acceso' => 'datetime',
            'fecha_nacimiento' => 'date:Y-m-d',
            'activo' => 'boolean',
            'debe_cambiar_password' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function empresas(): BelongsToMany
    {
        return $this->belongsToMany(Empresa::class)->using(EmpresaUsuario::class)->withPivot('permisos')->orderBy('nombre_corto');
    }

    public function empresaActiva(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_activa_id');
    }

    /** Empresas activas en las que puede trabajar (el súper usuario, en todas). */
    public function empresasDisponibles(): Collection
    {
        return $this->esSuper()
            ? Empresa::activas()->orderBy('nombre_corto')->get()
            : $this->empresas()->where('empresas.activo', true)->get();
    }

    /** Empresa de trabajo actual; si ya no tiene acceso a la guardada, toma la primera disponible. */
    public function empresaDeTrabajo(?Collection $disponibles = null): ?Empresa
    {
        $disponibles ??= $this->empresasDisponibles();
        $actual = $disponibles->firstWhere('id', $this->empresa_activa_id) ?? $disponibles->first();
        if ($actual?->id !== $this->empresa_activa_id) {
            $this->forceFill(['empresa_activa_id' => $actual?->id])->saveQuietly();
        }

        return $actual;
    }

    /** Permisos del usuario dentro de una empresa. */
    public function permisosEn(Empresa|int $empresa): array
    {
        if ($this->esSuper()) {
            return array_keys(Permisos::TODOS);
        }
        $id = $empresa instanceof Empresa ? $empresa->id : $empresa;
        $e = $this->relationLoaded('empresas') ? $this->empresas->firstWhere('id', $id) : $this->empresas()->where('empresas.id', $id)->first();

        return $e ? array_values(array_intersect($e->pivot->permisos ?? [], Permisos::permitidos($this->rol))) : [];
    }

    public function puedeEn(Empresa|int $empresa, string $permiso): bool
    {
        return in_array($permiso, $this->permisosEn($empresa), true);
    }

    /** Para catálogos generales (p. ej. clientes): basta tener el permiso en alguna de sus empresas activas. */
    public function puedeEnAlguna(string $permiso): bool
    {
        return $this->esSuper() || $this->empresasDisponibles()->contains(fn (Empresa $e) => $this->puedeEn($e, $permiso));
    }

    /** Nombre completo a partir de nombre(s) y apellidos. */
    public static function nombreCompleto(?string $nombres, ?string $paterno, ?string $materno): string
    {
        return trim(preg_replace('/\s+/', ' ', "$nombres $paterno $materno"));
    }

    /** Nombre de usuario único: primer nombre.apellido paterno (jorge.salgado, jorge.salgado2…). */
    public static function generarUsuario(string $nombres, ?string $paterno = null, ?int $ignorar = null): string
    {
        $limpio = fn (?string $t) => collect(preg_split('/\s+/', Str::of((string) $t)->ascii()->lower()->replaceMatches('/[^a-z\s]/', '')->trim()->toString()))->filter()->values();
        $n = $limpio($nombres);
        $a = $limpio($paterno);
        // Sin apellido aparte, toma la segunda palabra del nombre como apellido
        if ($a->isEmpty() && $n->count() > 1) {
            $a = $n->slice(1)->values();
        }
        $base = collect([$n->first(), $a->first()])->filter()->implode('.') ?: 'usuario';
        $base = mb_substr($base, 0, 30);
        $usuario = $base;
        for ($n = 2; static::withTrashed()->where('usuario', $usuario)->when($ignorar, fn ($q) => $q->whereKeyNot($ignorar))->exists(); $n++) {
            $usuario = $base.$n;
        }

        return $usuario;
    }

    /** Contraseña temporal segura: 12 caracteres con mayúsculas, minúsculas, números y un símbolo. */
    public static function passwordTemporal(): string
    {
        $grupos = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '#$%*+?'];
        $todo = implode('', $grupos);
        $chars = array_map(fn ($g) => $g[random_int(0, strlen($g) - 1)], $grupos);
        while (count($chars) < 12) {
            $chars[] = $todo[random_int(0, strlen($todo) - 1)];
        }
        // Mezcla con random_int (shuffle no es criptográficamente seguro)
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }

    public function scopeActivos(Builder $q): Builder
    {
        return $q->where('activo', true);
    }

    public function esSuper(): bool
    {
        return $this->rol === Roles::SUPER;
    }

    public function esAdmin(): bool
    {
        return $this->rol === Roles::ADMIN;
    }

    /** ¿Puede entrar a la gestión de usuarios? */
    public function gestionaUsuarios(): bool
    {
        return in_array($this->rol, [Roles::SUPER, Roles::ADMIN], true);
    }

    /** ¿Puede crear, editar o eliminar a este usuario? */
    public function puedeAdministrar(User $otro): bool
    {
        if ($this->esSuper()) {
            return true;
        }

        return $this->esAdmin() && $otro->rol === Roles::CAPTURISTA;
    }
}
