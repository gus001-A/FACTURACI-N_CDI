<?php

namespace App\Models;

use App\Support\Sat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Cliente (receptor del CFDI). Catálogo general: cualquier empresa le puede facturar. */
class Cliente extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'rfc', 'razon_social', 'nombre_comercial', 'regimen_fiscal', 'uso_cfdi', 'residencia_fiscal', 'num_reg_id_trib',
        'telefono', 'telefono_ext', 'celular', 'correo', 'correo_alterno',
        'pais', 'codigo_postal', 'estado', 'municipio', 'localidad', 'colonia', 'calle', 'num_exterior', 'num_interior', 'referencia',
        'activo', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }

    public function esExtranjero(): bool
    {
        return $this->rfc === Sat::RFC_EXTRANJERO;
    }

    public function domicilioTexto(): ?string
    {
        $calle = trim(implode(' ', array_filter([$this->calle, $this->num_exterior, $this->num_interior ? "int. {$this->num_interior}" : null])));
        $partes = array_filter([$calle, $this->colonia, $this->codigo_postal ? "C.P. {$this->codigo_postal}" : null, $this->municipio, $this->estado,
            $this->pais !== 'MEX' ? (Sat::PAISES[$this->pais] ?? $this->pais) : null]);

        return $partes ? implode(', ', $partes) : null;
    }
}
