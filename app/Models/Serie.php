<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Serie (prefijo) con su folio consecutivo para un tipo de documento de una empresa. */
class Serie extends Model
{
    protected $table = 'series';

    protected $fillable = ['empresa_id', 'tipo', 'serie', 'descripcion', 'folio_siguiente', 'digitos', 'predeterminada', 'activo'];

    protected function casts(): array
    {
        return ['folio_siguiente' => 'integer', 'digitos' => 'integer', 'predeterminada' => 'boolean', 'activo' => 'boolean'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** Vista previa del siguiente folio, p. ej. «NV-000125». */
    public function siguiente(): string
    {
        return $this->serie.'-'.str_pad((string) $this->folio_siguiente, $this->digitos, '0', STR_PAD_LEFT);
    }
}
