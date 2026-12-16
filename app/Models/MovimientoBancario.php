<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Movimiento del estado de cuenta. Los datos del banco (fecha, concepto, importes, saldo) los pone la importación;
 * la conciliación (folio, factura, marcador, observación, estado y autorización) la captura el usuario y una importación nunca la toca.
 */
class MovimientoBancario extends Model
{
    protected $table = 'movimientos_bancarios';

    public const ESTADOS = ['pendiente' => 'Pendiente', 'proceso' => 'En proceso', 'autorizado' => 'Autorizado'];

    /** Datos del banco que se comparan al reimportar. */
    public const DATOS_BANCO = ['movimiento' => 'número de movimiento', 'concepto' => 'concepto', 'referencia' => 'referencia', 'deposito' => 'abono', 'retiro' => 'cargo', 'saldo' => 'saldo'];

    protected $fillable = ['empresa_id', 'cuenta_bancaria_id', 'importacion_banco_id', 'fecha', 'movimiento', 'concepto', 'referencia',
        'deposito', 'retiro', 'saldo', 'llave', 'huella', 'folio', 'factura', 'marcador_id', 'observacion', 'estado', 'autorizado_por', 'autorizado_at', 'updated_by'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'deposito' => 'decimal:2', 'retiro' => 'decimal:2', 'saldo' => 'decimal:2', 'autorizado_at' => 'datetime'];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class, 'cuenta_bancaria_id')->withTrashed();
    }

    public function marcador(): BelongsTo
    {
        return $this->belongsTo(Marcador::class)->withTrashed();
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by')->withTrashed();
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por')->withTrashed();
    }

    public function diferencias(): HasMany
    {
        return $this->hasMany(DiferenciaMovimiento::class, 'movimiento_bancario_id');
    }

    public function vinculado(): bool
    {
        return $this->marcador_id !== null || filled($this->factura) || filled($this->folio);
    }

    /** Ya se empezó a trabajar: tiene vinculación u observación. */
    public function trabajado(): bool
    {
        return $this->vinculado() || filled($this->observacion);
    }
}
