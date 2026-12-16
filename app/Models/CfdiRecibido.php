<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** CFDI timbrado que la empresa recibió de un proveedor (se conserva su XML). */
class CfdiRecibido extends Model
{
    use SoftDeletes;

    protected $table = 'cfdi_recibidos';

    protected $fillable = [
        'empresa_id', 'carga_recibido_id', 'uuid', 'version', 'tipo', 'serie', 'folio', 'fecha', 'fecha_timbrado', 'emisor_rfc', 'emisor_nombre', 'emisor_regimen', 'receptor_rfc', 'receptor_nombre',
        'uso_cfdi', 'metodo_pago', 'forma_pago', 'moneda', 'tipo_cambio', 'subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta', 'ieps', 'ret_isr', 'ret_iva', 'total',
        'conceptos', 'relacionados', 'pagos', 'archivo', 'marcador_id', 'observaciones', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        $dinero = array_fill_keys(['subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta', 'ieps', 'ret_isr', 'ret_iva', 'total', 'tipo_cambio'], 'float');

        return [...$dinero, 'fecha' => 'datetime', 'fecha_timbrado' => 'datetime', 'conceptos' => 'array', 'relacionados' => 'array', 'pagos' => 'array'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function marcador(): BelongsTo
    {
        return $this->belongsTo(Marcador::class)->withTrashed();
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** «A-123» o, sin serie ni folio, los primeros 8 caracteres del UUID. */
    public function serieFolio(): string
    {
        return trim(($this->serie ? $this->serie.'-' : '').($this->folio ?? ''), '-') ?: mb_substr($this->uuid, 0, 8);
    }

    /** Signo para sumar: los egresos (notas de crédito) restan; pagos y traslados no suman. */
    public function signo(): int
    {
        return match ($this->tipo) {
            'I' => 1, 'E' => -1, default => 0,
        };
    }
}
