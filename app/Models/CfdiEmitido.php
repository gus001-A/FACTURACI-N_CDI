<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** CFDI timbrado que emitió la empresa (se conserva su XML) con su estado de cancelación y envío al cliente. */
class CfdiEmitido extends Model
{
    use SoftDeletes;

    protected $table = 'cfdi_emitidos';

    public const ESTADOS = ['vigente' => 'Vigente', 'en_proceso' => 'Cancelación en proceso', 'cancelado' => 'Cancelado'];

    /** Motivos de cancelación del SAT. */
    public const MOTIVOS = [
        '01' => 'Comprobante emitido con errores con relación',
        '02' => 'Comprobante emitido con errores sin relación',
        '03' => 'No se llevó a cabo la operación',
        '04' => 'Operación nominativa relacionada en una factura global',
    ];

    protected $fillable = [
        'empresa_id', 'carga_emitido_id', 'cliente_id', 'uuid', 'version', 'tipo', 'serie', 'folio', 'fecha', 'fecha_timbrado', 'emisor_rfc', 'emisor_nombre', 'emisor_regimen',
        'receptor_rfc', 'receptor_nombre', 'uso_cfdi', 'metodo_pago', 'forma_pago', 'moneda', 'tipo_cambio', 'subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta',
        'ieps', 'ret_isr', 'ret_iva', 'total', 'conceptos', 'relacionados', 'pagos', 'archivo', 'prueba', 'origen', 'prefactura_id', 'estado', 'motivo_cancelacion', 'folio_sustitucion', 'cancelacion_por',
        'cancelacion_solicitada_at', 'cancelado_at', 'cancelacion_nota', 'enviado_at', 'enviado_a', 'observaciones', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        $dinero = array_fill_keys(['subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta', 'ieps', 'ret_isr', 'ret_iva', 'total', 'tipo_cambio'], 'float');

        return [...$dinero, 'fecha' => 'datetime', 'fecha_timbrado' => 'datetime', 'conceptos' => 'array', 'relacionados' => 'array', 'pagos' => 'array',
            'prueba' => 'boolean', 'cancelacion_solicitada_at' => 'datetime', 'cancelado_at' => 'datetime', 'enviado_at' => 'datetime'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public const ORIGENES = ['pago' => 'Complemento de pago', 'individual' => 'Factura individual', 'publico' => 'Público en general', 'masiva' => 'Facturación masiva', 'prefactura' => 'Desde prefactura'];

    public function prefactura(): BelongsTo
    {
        return $this->belongsTo(Prefactura::class);
    }

    public function cancelador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelacion_por');
    }

    public function serieFolio(): string
    {
        return trim(($this->serie ? $this->serie.'-' : '').($this->folio ?? ''), '-') ?: mb_substr($this->uuid, 0, 8);
    }

    /** Signo para sumar: los egresos restan; pagos, traslados y cancelados no suman. */
    public function signo(): int
    {
        if ($this->estado === 'cancelado') {
            return 0;
        }

        return match ($this->tipo) {
            'I' => 1, 'E' => -1, default => 0,
        };
    }
}
