<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConceptoPrefactura extends Model
{
    protected $table = 'conceptos_prefactura';

    public $timestamps = false;

    protected $fillable = [
        'prefactura_id', 'orden', 'articulo_id', 'nota_venta_id', 'clave_prod_serv', 'no_identificacion', 'cantidad', 'clave_unidad', 'unidad', 'descripcion',
        'valor_unitario', 'importe', 'descuento', 'objeto_imp', 'iva', 'iva_importe', 'ret_isr_tasa', 'ret_isr', 'ret_iva_tasa', 'ret_iva',
    ];

    protected function casts(): array
    {
        return ['cantidad' => 'float', 'valor_unitario' => 'float', 'importe' => 'float', 'descuento' => 'float', 'iva_importe' => 'float',
            'ret_isr_tasa' => 'float', 'ret_isr' => 'float', 'ret_iva_tasa' => 'float', 'ret_iva' => 'float'];
    }

    public function prefactura(): BelongsTo
    {
        return $this->belongsTo(Prefactura::class);
    }

    public function notaVenta(): BelongsTo
    {
        return $this->belongsTo(NotaVenta::class);
    }
}
