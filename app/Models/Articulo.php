<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Producto o servicio que vende una empresa, con sus claves del SAT para el CFDI 4.0. */
class Articulo extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'empresa_id', 'giro_id', 'codigo', 'descripcion', 'detalle', 'tipo', 'clave_prod_serv', 'clave_unidad', 'unidad', 'precio', 'objeto_imp', 'iva', 'lote', 'caducidad', 'activo',
        'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['precio' => 'float', 'activo' => 'boolean', 'caducidad' => 'date'];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function giro(): BelongsTo
    {
        return $this->belongsTo(Giro::class)->withTrashed();
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Tasa de IVA trasladado (0 si es exento o no es objeto de impuesto). */
    public function tasaIva(): float
    {
        return $this->objeto_imp === '02' && is_numeric($this->iva) ? (float) $this->iva : 0.0;
    }

    /** Precio unitario con IVA. */
    public function precioConIva(): float
    {
        return round($this->precio * (1 + $this->tasaIva()), 2);
    }
}
