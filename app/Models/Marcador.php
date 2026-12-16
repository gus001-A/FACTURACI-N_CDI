<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Marcador para clasificar movimientos bancarios (Clip, Público en general, Factura…). */
class Marcador extends Model
{
    use SoftDeletes;

    protected $table = 'marcadores';

    protected $fillable = ['nombre', 'color', 'orden', 'created_by', 'updated_by'];
}
