<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Alerta: al reimportar, un movimiento ya registrado vino con datos distintos. Se revisa a mano; no se sobrescribe solo. */
class DiferenciaMovimiento extends Model
{
    protected $table = 'diferencias_movimiento';

    protected $fillable = ['movimiento_bancario_id', 'importacion_banco_id', 'huella', 'datos', 'campos', 'estado', 'resuelto_por', 'resuelto_at'];

    protected function casts(): array
    {
        return ['datos' => 'array', 'campos' => 'array', 'resuelto_at' => 'datetime'];
    }

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(MovimientoBancario::class, 'movimiento_bancario_id');
    }

    public function importacion(): BelongsTo
    {
        return $this->belongsTo(ImportacionBanco::class, 'importacion_banco_id');
    }
}
