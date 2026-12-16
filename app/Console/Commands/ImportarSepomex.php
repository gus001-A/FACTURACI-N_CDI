<?php

namespace App\Console\Commands;

use App\Models\CodigoPostal;
use App\Support\Sat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carga el catálogo de códigos postales de SEPOMEX (Correos de México).
 * Archivo: «CPdescarga.txt», formato TXT de https://www.correosdemexico.gob.mx/SSLServicios/ConsultaCP/CodigoPostal_Exportar.aspx
 */
class ImportarSepomex extends Command
{
    protected $signature = 'sepomex:importar {archivo : Ruta del archivo CPdescarga.txt}';

    protected $description = 'Importa el catálogo de códigos postales de SEPOMEX para autocompletar domicilios';

    /** Nombres de SEPOMEX que difieren de la lista de estados del sistema. */
    private const ESTADOS = [
        'Coahuila de Zaragoza' => 'Coahuila',
        'Michoacán de Ocampo' => 'Michoacán',
        'Veracruz de Ignacio de la Llave' => 'Veracruz',
        'México' => 'Estado de México',
        'Distrito Federal' => 'Ciudad de México',
    ];

    public function handle(): int
    {
        $ruta = $this->argument('archivo');
        if (! is_readable($ruta)) {
            $this->error("No se puede leer el archivo: $ruta");

            return self::FAILURE;
        }

        $h = fopen($ruta, 'r');
        $columnas = null;
        $lote = [];
        $total = 0;

        DB::transaction(function () use ($h, &$columnas, &$lote, &$total) {
            CodigoPostal::query()->delete();
            while (($linea = fgets($h)) !== false) {
                // El archivo oficial viene en ISO-8859-1
                $linea = rtrim(mb_check_encoding($linea, 'UTF-8') ? $linea : mb_convert_encoding($linea, 'UTF-8', 'ISO-8859-1'), "\r\n");
                $campos = explode('|', $linea);
                if ($columnas === null) {
                    // La primera línea es una nota; la cabecera empieza con d_codigo
                    if (($campos[0] ?? '') === 'd_codigo') {
                        $columnas = array_flip($campos);
                    }

                    continue;
                }
                $cp = $campos[$columnas['d_codigo']] ?? '';
                if (! preg_match('/^\d{5}$/', $cp)) {
                    continue;
                }
                $estado = trim($campos[$columnas['d_estado']] ?? '');
                $lote[] = [
                    'cp' => $cp,
                    'colonia' => trim($campos[$columnas['d_asenta']] ?? ''),
                    'tipo' => trim($campos[$columnas['d_tipo_asenta']] ?? '') ?: null,
                    'municipio' => trim($campos[$columnas['D_mnpio']] ?? ''),
                    'estado' => self::ESTADOS[$estado] ?? $estado,
                    'ciudad' => trim($campos[$columnas['d_ciudad']] ?? '') ?: null,
                ];
                if (count($lote) === 1000) {
                    CodigoPostal::insert($lote);
                    $total += count($lote);
                    $lote = [];
                }
            }
            if ($lote) {
                CodigoPostal::insert($lote);
                $total += count($lote);
            }
        });
        fclose($h);

        if ($columnas === null) {
            $this->error('El archivo no tiene la cabecera de SEPOMEX (d_codigo|d_asenta|…).');

            return self::FAILURE;
        }
        $desconocidos = CodigoPostal::whereNotIn('estado', Sat::ESTADOS)->distinct()->pluck('estado');
        if ($desconocidos->isNotEmpty()) {
            $this->warn('Estados que no están en la lista del sistema: '.$desconocidos->implode(', '));
        }
        $this->info("Se importaron $total colonias de ".CodigoPostal::distinct()->count('cp').' códigos postales.');

        return self::SUCCESS;
    }
}
