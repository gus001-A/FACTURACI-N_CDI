<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConceptoNota extends Model
{
    protected $table = 'conceptos_nota';

    public $timestamps = false;

    protected $fillable = ['nota_venta_id', 'articulo_id', 'orden', 'cantidad', 'descripcion', 'precio', 'importe'];

    protected function casts(): array
    {
        return ['cantidad' => 'float', 'precio' => 'float', 'importe' => 'float'];
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(Articulo::class)->withTrashed();
    }
}
