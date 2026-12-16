<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Nota de venta: documento interno con serie y folio del giro; no se borra, se cancela. */
class NotaVenta extends Model
{
    protected $table = 'notas_venta';

    protected $fillable = [
        'empresa_id', 'giro_id', 'serie', 'numero', 'folio', 'fecha', 'cliente_id', 'cliente_nombre', 'cliente_rfc', 'forma_pago', 'total', 'fecha_factura', 'condiciones', 'vencimiento', 'pago_recibido', 'observaciones_cliente',
        'observaciones', 'formato', 'estado', 'cfdi_emitido_id', 'motivo_cancelacion', 'cancelada_por', 'cancelada_at', 'created_by', 'updated_by',
    ];

    public const PUBLICO = 'Público en general';

    protected function casts(): array
    {
        return ['fecha' => 'date', 'fecha_factura' => 'date', 'vencimiento' => 'date', 'pago_recibido' => 'float', 'total' => 'float', 'numero' => 'integer', 'formato' => 'array', 'cancelada_at' => 'datetime'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class)->withTrashed();
    }

    /** CFDI con que se facturó (si se facturó desde SIFAC). */
    public function cfdi(): BelongsTo
    {
        return $this->belongsTo(CfdiEmitido::class, 'cfdi_emitido_id');
    }

    public function giro(): BelongsTo
    {
        return $this->belongsTo(Giro::class)->withTrashed();
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function conceptos(): HasMany
    {
        return $this->hasMany(ConceptoNota::class)->orderBy('orden');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function canceladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelada_por');
    }

    public function vigente(): bool
    {
        return $this->estado === 'vigente';
    }
}
