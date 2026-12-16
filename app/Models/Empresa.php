<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Empresa extends Model
{
    use SoftDeletes;

    protected $fillable = ['rfc', 'razon_social', 'nombre_corto', 'regimen_fiscal', 'codigo_postal', 'correo', 'telefono', 'color', 'logo', 'calle', 'num_exterior', 'num_interior', 'colonia', 'municipio', 'estado', 'pais', 'activo', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function series(): HasMany
    {
        return $this->hasMany(Serie::class)->orderBy('tipo')->orderByDesc('predeterminada')->orderBy('serie');
    }

    public function giros(): HasMany
    {
        return $this->hasMany(Giro::class)->orderBy('orden')->orderBy('id');
    }

    public function cuentas(): HasMany
    {
        return $this->hasMany(CuentaBancaria::class)->orderBy('orden')->orderBy('id');
    }

    /** Domicilio en una línea, para documentos impresos. */
    public function domicilioTexto(): ?string
    {
        $calle = trim(implode(' ', array_filter([$this->calle, $this->num_exterior ? (ctype_digit($this->num_exterior) ? "#{$this->num_exterior}" : $this->num_exterior) : null, $this->num_interior ? "int. {$this->num_interior}" : null])));
        $partes = array_filter([$calle, $this->colonia, $this->codigo_postal ? "C.P. {$this->codigo_postal}" : null, $this->municipio, $this->estado]);

        return $partes ? implode(', ', $partes) : null;
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }

    public function scopeActivas(Builder $q): Builder
    {
        return $q->where('activo', true);
    }
}
