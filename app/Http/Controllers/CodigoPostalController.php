<?php

namespace App\Http\Controllers;

use App\Models\CodigoPostal;

/** Datos de un código postal para autocompletar el domicilio. */
class CodigoPostalController extends Controller
{
    public function __invoke(string $cp): array
    {
        abort_unless(preg_match('/^\d{5}$/', $cp), 404);
        $filas = CodigoPostal::where('cp', $cp)->orderBy('colonia')->get();

        return [
            'catalogo' => $filas->isNotEmpty() || CodigoPostal::query()->exists(),
            'encontrado' => $filas->isNotEmpty(),
            'municipio' => $filas->first()?->municipio,
            'estado' => $filas->first()?->estado,
            'ciudad' => $filas->first()?->ciudad,
            'colonias' => $filas->map(fn ($f) => ['nombre' => $f->colonia, 'tipo' => $f->tipo])->unique('nombre')->values(),
        ];
    }
}
