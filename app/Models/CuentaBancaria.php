<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Cuenta bancaria de una empresa. Se elimina lógicamente: sus movimientos conciliados se conservan. */
class CuentaBancaria extends Model
{
    use SoftDeletes;

    protected $table = 'cuentas_bancarias';

    protected $fillable = ['empresa_id', 'banco', 'alias', 'cuenta', 'clabe', 'moneda', 'orden'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /** «BBVA Bancomer · Operación ···4521» */
    public function etiqueta(): string
    {
        $num = $this->cuenta ?: $this->clabe;

        return $this->banco.($this->alias ? " · {$this->alias}" : '').($num ? ' ···'.substr($num, -4) : '');
    }
}
