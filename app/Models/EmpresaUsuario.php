<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/** Empresa asignada a un usuario, con sus permisos dentro de ella. */
class EmpresaUsuario extends Pivot
{
    protected $table = 'empresa_user';

    protected function casts(): array
    {
        return ['permisos' => 'array'];
    }
}
