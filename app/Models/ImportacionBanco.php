<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Archivo de movimientos cargado: se conserva el original del banco. */
class ImportacionBanco extends Model
{
    protected $table = 'importaciones_banco';

    protected $fillable = ['empresa_id', 'cuenta_bancaria_id', 'archivo', 'ruta', 'desde', 'hasta', 'leidos', 'nuevos', 'repetidos', 'diferencias', 'created_by'];

    protected function casts(): array
    {
        return ['desde' => 'date', 'hasta' => 'date'];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }
}
