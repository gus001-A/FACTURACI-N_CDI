<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Throwable;

/**
 * Carga el catálogo completo de claves de producto o servicio (c_ClaveProdServ) y de unidad (c_ClaveUnidad)
 * desde el archivo «catCFDI.xls» del Anexo 20 que publica el SAT. Sustituye las claves precargadas de uso común.
 */
class ImportarCatalogosSat extends Command
{
    protected $signature = 'sat:catalogos {archivo : Ruta del archivo catCFDI.xls o .xlsx del SAT}';

    protected $description = 'Importa c_ClaveProdServ y c_ClaveUnidad del SAT para el catálogo de artículos';

    public function handle(): int
    {
        $ruta = $this->argument('archivo');
        if (! is_readable($ruta)) {
            $this->error("No se puede leer el archivo: $ruta");

            return self::FAILURE;
        }
        ini_set('memory_limit', '2G');

        try {
            $lector = IOFactory::createReaderForFile($ruta);
            $lector->setReadDataOnly(true);
            $lector->setLoadSheetsOnly(['c_ClaveProdServ', 'c_ClaveUnidad']);
            $this->info('Leyendo el archivo (puede tardar un par de minutos)…');
            $libro = $lector->load($ruta);
        } catch (Throwable $e) {
            $this->error('No se pudo abrir el archivo: '.$e->getMessage());

            return self::FAILURE;
        }

        $productos = $this->filas($libro->getSheetByName('c_ClaveProdServ')?->toArray(null, false, false, false), 'c_ClaveProdServ');
        $unidades = $this->filas($libro->getSheetByName('c_ClaveUnidad')?->toArray(null, false, false, false), 'c_ClaveUnidad');
        if (! $productos || ! $unidades) {
            $this->error('El archivo no trae las hojas c_ClaveProdServ y c_ClaveUnidad del SAT.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($productos, $unidades) {
            [$enc, $filas] = $productos;
            $iDesc = $this->columna($enc, 'descrip');
            $iSim = $this->columna($enc, 'similares');
            DB::table('sat_productos')->delete();
            collect($filas)->map(fn ($f) => [
                'clave' => str_pad(trim((string) $f[0]), 8, '0', STR_PAD_LEFT),
                'descripcion' => mb_substr(trim((string) ($f[$iDesc] ?? '')), 0, 255),
                'similares' => ($s = trim((string) ($f[$iSim] ?? ''))) !== '' ? mb_substr($s, 0, 500) : null,
            ])->filter(fn ($r) => preg_match('/^\d{8}$/', $r['clave']) && $r['descripcion'] !== '')->unique('clave')
                ->chunk(1000)->each(fn ($l) => DB::table('sat_productos')->insert($l->values()->all()));

            [$enc, $filas] = $unidades;
            $iNom = $this->columna($enc, 'nombre');
            $iSimb = $this->columna($enc, 'símbolo') ?? $this->columna($enc, 'simbolo');
            DB::table('sat_unidades')->delete();
            collect($filas)->map(fn ($f) => [
                'clave' => mb_strtoupper(trim((string) $f[0])),
                'nombre' => mb_substr(trim((string) ($f[$iNom] ?? '')), 0, 150),
                'simbolo' => $iSimb !== null && ($s = trim((string) ($f[$iSimb] ?? ''))) !== '' ? mb_substr($s, 0, 30) : null,
            ])->filter(fn ($r) => preg_match('/^[A-Z0-9]{1,3}$/', $r['clave']) && $r['nombre'] !== '')->unique('clave')
                ->chunk(1000)->each(fn ($l) => DB::table('sat_unidades')->insert($l->values()->all()));
        });

        $this->info(sprintf('Listo: %s claves de producto o servicio y %s claves de unidad.',
            number_format(DB::table('sat_productos')->count()), number_format(DB::table('sat_unidades')->count())));

        return self::SUCCESS;
    }

    /** Separa el encabezado (el renglón que empieza con el nombre del catálogo) de los datos. */
    private function filas(?array $hoja, string $catalogo): ?array
    {
        if (! $hoja) {
            return null;
        }
        foreach ($hoja as $i => $f) {
            if (trim((string) ($f[0] ?? '')) === $catalogo) {
                return [array_map(fn ($v) => mb_strtolower(trim((string) $v)), $f), array_slice($hoja, $i + 1)];
            }
        }

        return null;
    }

    private function columna(array $encabezado, string $texto): ?int
    {
        foreach ($encabezado as $i => $v) {
            if (str_contains($v, $texto)) {
                return $i;
            }
        }

        return null;
    }
}
