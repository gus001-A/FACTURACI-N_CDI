<?php

namespace App\Support\Timbrado;

use App\Models\Empresa;

/** Sella y timbra un CFDI con un PAC. Devuelve el XML timbrado (con el complemento TimbreFiscalDigital). */
interface Timbrador
{
    public function timbrar(string $xml, Empresa $empresa): string;

    /** true si el timbre no tiene validez fiscal (ambiente de pruebas). */
    public function esPrueba(): bool;
}
