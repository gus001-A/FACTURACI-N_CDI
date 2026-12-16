<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Borrador de un CFDI 4.0 de ingreso, para revisarlo antes de timbrar. */
class Prefactura extends Model
{
    public const ESTADOS = ['borrador' => 'Borrador', 'lista' => 'Lista para timbrar', 'descartada' => 'Descartada', 'timbrada' => 'Timbrada'];

    protected $fillable = [
        'empresa_id', 'serie_id', 'serie', 'numero', 'folio', 'fecha', 'cliente_id', 'receptor_rfc', 'receptor_nombre', 'receptor_cp', 'receptor_regimen', 'uso_cfdi', 'periodicidad', 'meses', 'anio',
        'metodo_pago', 'forma_pago', 'moneda', 'tipo_cambio', 'condiciones', 'subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta', 'ret_isr', 'ret_iva', 'total',
        'observaciones', 'estado', 'cfdi_emitido_id', 'revisada_por', 'revisada_at', 'motivo_descarte', 'descartada_por', 'descartada_at', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        $dinero = array_fill_keys(['subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta', 'ret_isr', 'ret_iva', 'total'], 'float');

        return [...$dinero, 'fecha' => 'date', 'numero' => 'integer', 'anio' => 'integer', 'tipo_cambio' => 'float', 'revisada_at' => 'datetime', 'descartada_at' => 'datetime'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function cfdi(): BelongsTo
    {
        return $this->belongsTo(CfdiEmitido::class, 'cfdi_emitido_id');
    }

    public function conceptos(): HasMany
    {
        return $this->hasMany(ConceptoPrefactura::class)->orderBy('orden');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function revisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisada_por');
    }

    public function descartador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'descartada_por');
    }

    public function editable(): bool
    {
        return $this->estado === 'borrador';
    }
}
