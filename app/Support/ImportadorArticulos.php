<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelFecha;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use RuntimeException;
use Throwable;

/**
 * Carga masiva del catálogo de artículos desde Excel: genera la plantilla y lee el archivo lleno.
 * Solo «Artículo», «Tipo» y «Precio (IVA incl.)» son obligatorios; lo demás se completa con valores sugeridos.
 */
class ImportadorArticulos
{
    /** Columnas de la plantilla: clave => [encabezado, ancho, sinónimos aceptados]. */
    public const COLUMNAS = [
        'descripcion' => ['Artículo', 34, ['articulo', 'producto', 'nombre', 'concepto']],
        'tipo' => ['Tipo', 12, ['tipo']],
        'unidad' => ['Unidad', 12, ['unidad', 'presentacion']],
        'precio' => ['Precio (IVA incl.)', 17, ['precio', 'precio iva incl', 'precio con iva', 'importe']],
        'iva' => ['IVA', 9, ['iva', 'tasa']],
        'lote' => ['Lote', 12, ['lote']],
        'caducidad' => ['Caducidad', 13, ['caducidad', 'vencimiento', 'fecha de caducidad']],
        'detalle' => ['Descripción', 28, ['descripcion', 'categoria', 'detalle']],
        'codigo' => ['Código', 13, ['codigo', 'sku', 'clave interna', 'no identificacion']],
        'clave_prod_serv' => ['Clave SAT producto', 18, ['clave sat producto', 'clave prod serv', 'clave producto', 'claveprodserv', 'clave sat']],
        'clave_unidad' => ['Clave unidad SAT', 16, ['clave unidad sat', 'clave unidad', 'claveunidad']],
    ];

    /** Unidad escrita en el archivo => clave de unidad del SAT. */
    private const UNIDADES = [
        'pieza' => 'H87', 'piezas' => 'H87', 'pza' => 'H87', 'pz' => 'H87', 'pzas' => 'H87', 'caja' => 'XBX', 'cajas' => 'XBX', 'paquete' => 'XPK', 'paq' => 'XPK',
        'kit' => 'KT', 'juego' => 'SET', 'conjunto' => 'SET', 'litro' => 'LTR', 'litros' => 'LTR', 'lt' => 'LTR', 'l' => 'LTR', 'mililitro' => 'MLT', 'ml' => 'MLT',
        'kilo' => 'KGM', 'kilos' => 'KGM', 'kg' => 'KGM', 'kilogramo' => 'KGM', 'gramo' => 'GRM', 'gramos' => 'GRM', 'g' => 'GRM', 'gr' => 'GRM',
        'metro' => 'MTR', 'metros' => 'MTR', 'm' => 'MTR', 'hora' => 'HUR', 'horas' => 'HUR', 'hr' => 'HUR', 'dia' => 'DAY', 'dias' => 'DAY', 'mes' => 'MON',
        'año' => 'ANN', 'ano' => 'ANN', 'lote' => 'LO', 'tonelada' => 'TNE', 'unidad' => 'XUN',
        'servicio' => 'E48', 'estudio' => 'E48', 'consulta' => 'E48', 'sesion' => 'E48', 'actividad' => 'ACT', 'cuota' => 'E48', 'colegiatura' => 'E48',
    ];

    /** Plantilla .xlsx con encabezados, dos ejemplos, listas para Tipo e IVA, e instrucciones. */
    public static function plantilla(): Spreadsheet
    {
        $libro = new Spreadsheet;
        $h = $libro->getActiveSheet();
        $h->setTitle('Artículos');
        $col = 'A';
        foreach (self::COLUMNAS as $c) {
            $h->setCellValue("{$col}1", $c[0]);
            $h->getColumnDimension($col)->setWidth($c[1]);
            $col++;
        }
        $ultima = chr(ord('A') + count(self::COLUMNAS) - 1);
        $h->getStyle("A1:{$ultima}1")->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '6D5DFC']]]);
        $h->getStyle('A1:D1')->getFill()->getStartColor()->setRGB('4C3BD9'); // obligatorias en tono más fuerte
        $h->fromArray([
            ['Paracetamol 500 mg caja', 'Bienes', 'caja', 65, '0%', 'L2301', '30/06/2027', 'Analgésico', '', '', ''],
            ['Biometría hemática', 'Servicio', 'estudio', 180, '0%', '', '', '', '', '85121800', 'E48'],
        ], null, 'A2', true);
        $h->getStyle('D2:D500')->getNumberFormat()->setFormatCode('#,##0.00');
        $h->getStyle('G2:G500')->getNumberFormat()->setFormatCode('@');
        $h->getStyle('I2:K500')->getNumberFormat()->setFormatCode('@');
        foreach (['B' => '"Bienes,Servicio"', 'E' => '"16%,8%,0%,Exento"'] as $c => $lista) {
            $v = $h->getCell("{$c}2")->getDataValidation();
            $v->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setFormula1($lista);
            $h->setDataValidation("{$c}2:{$c}500", clone $v);
        }
        $h->freezePane('A2');

        $i = $libro->createSheet();
        $i->setTitle('Instrucciones');
        $i->getColumnDimension('A')->setWidth(110);
        $lineas = [
            'Carga masiva de artículos · SIFAC',
            '',
            'Obligatorias: Artículo, Tipo (Bienes o Servicio) y Precio (IVA incl.), que es el precio final que paga el cliente.',
            'IVA: 16%, 8%, 0% o Exento. Si lo dejas vacío se toma 16%.',
            'Unidad: texto libre (caja, pieza, estudio, consulta…). El sistema sugiere la clave de unidad del SAT; puedes indicarla en «Clave unidad SAT».',
            'Lote y Caducidad son opcionales (caducidad con formato dd/mm/aaaa). No se requiere cantidad de inventario.',
            'Código: si lo dejas vacío se asigna el consecutivo (ART-0001…). Si el código o el nombre ya existen en el catálogo, el artículo se actualiza.',
            'Clave SAT producto: 8 dígitos del catálogo c_ClaveProdServ. Si la dejas vacía se usa 01010101 (No existe en el catálogo); conviene asignarla después.',
            'No cambies el orden ni el nombre de los encabezados. Los renglones vacíos se ignoran.',
        ];
        foreach ($lineas as $n => $t) {
            $i->setCellValue('A'.($n + 1), $t);
        }
        $i->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $libro->setActiveSheetIndex(0);

        return $libro;
    }

    /**
     * Lee el archivo y devuelve los renglones normalizados, con errores y avisos por renglón.
     *
     * @return list<array<string, mixed>>
     */
    public static function leer(string $ruta): array
    {
        try {
            $lector = IOFactory::createReaderForFile($ruta);
            $lector->setReadDataOnly(true);
            $hoja = $lector->load($ruta)->getSheet(0)->toArray(null, true, false, false);
        } catch (Throwable) {
            throw new RuntimeException('No se pudo leer el archivo. Usa la plantilla en formato .xlsx, .xls o .csv.');
        }

        // Encabezados: el primer renglón (de los 10 primeros) donde se reconoce «Artículo»
        $mapa = null;
        foreach (array_slice($hoja, 0, 10, true) as $n => $fila) {
            $m = self::mapear($fila);
            if (isset($m['descripcion'], $m['precio'])) {
                $mapa = $m;
                $inicio = $n + 1;
                break;
            }
        }
        if (! $mapa) {
            throw new RuntimeException('No se encontraron los encabezados de la plantilla (Artículo, Tipo, Precio…). Descarga la plantilla y llénala sin cambiar los encabezados.');
        }

        $unidadesSat = DB::table('sat_unidades')->pluck('clave')->flip();
        $salida = [];
        foreach (array_slice($hoja, $inicio, null, true) as $n => $fila) {
            $v = fn (string $k) => isset($mapa[$k]) ? $fila[$mapa[$k]] ?? null : null;
            $texto = fn (string $k) => trim(preg_replace('/\s+/', ' ', (string) $v($k)));
            if ($texto('descripcion') === '' && $texto('precio') === '' && $texto('tipo') === '') {
                continue;
            }
            $errores = [];
            $avisos = [];

            $tipoTxt = self::normal($texto('tipo'));
            $tipo = match (true) {
                str_starts_with($tipoTxt, 'serv') => 'servicio',
                $tipoTxt === '' || str_starts_with($tipoTxt, 'bien') || str_starts_with($tipoTxt, 'prod') => 'producto',
                default => null,
            };
            if (! $tipo) {
                $errores[] = 'Tipo no válido (usa Bienes o Servicio)';
            } elseif ($tipoTxt === '') {
                $avisos[] = 'Sin tipo: se toma como bien';
            }

            $precio = self::numero($v('precio'));
            if ($precio === null || $precio < 0) {
                $errores[] = 'Precio no válido';
            }

            [$iva, $ivaError] = self::iva($v('iva'));
            if ($ivaError) {
                $errores[] = $ivaError;
            }

            $descripcion = mb_substr($texto('descripcion'), 0, 500);
            if (mb_strlen($descripcion) < 2) {
                $errores[] = 'Falta el nombre del artículo';
            }

            $unidad = mb_substr($texto('unidad'), 0, 40) ?: null;
            $claveUnidad = mb_strtoupper($texto('clave_unidad'));
            if ($claveUnidad === '') {
                $claveUnidad = self::UNIDADES[self::normal((string) $unidad)] ?? CatalogosSat::UNIDAD_POR_TIPO[$tipo ?? 'producto'];
            } elseif (! isset($unidadesSat[$claveUnidad])) {
                $errores[] = "La clave de unidad {$claveUnidad} no está en el catálogo del SAT";
            }

            $clave = preg_replace('/\D/', '', $texto('clave_prod_serv'));
            if ($clave === '') {
                $clave = '01010101';
                $avisos[] = 'Sin clave SAT: se usa 01010101';
            } elseif (strlen($clave) !== 8) {
                $errores[] = 'La clave SAT de producto debe tener 8 dígitos';
            }

            $caducidad = null;
            if ($texto('caducidad') !== '') {
                $caducidad = self::fecha($v('caducidad'));
                if (! $caducidad) {
                    $errores[] = 'Caducidad no válida (usa dd/mm/aaaa)';
                } elseif ($caducidad < now()->toDateString()) {
                    $avisos[] = 'La caducidad ya pasó';
                }
            }

            $tasa = is_numeric($iva) ? (float) $iva : 0.0;
            $salida[] = [
                'fila' => $n + 1, 'descripcion' => $descripcion, 'tipo' => $tipo ?? 'producto', 'unidad' => $unidad, 'clave_unidad' => $claveUnidad,
                'clave_prod_serv' => $clave, 'precio_iva' => $precio !== null ? round($precio, 2) : null,
                'precio' => $precio !== null ? round($precio / (1 + $tasa), 4) : null, 'objeto_imp' => '02', 'iva' => $iva ?? '0.16',
                'lote' => mb_substr($texto('lote'), 0, 40) ?: null, 'caducidad' => $caducidad, 'detalle' => mb_substr($texto('detalle'), 0, 255) ?: null,
                'codigo' => mb_strtoupper(mb_substr($texto('codigo'), 0, 40)) ?: null,
                'errores' => $errores, 'avisos' => $avisos,
            ];
        }

        return $salida;
    }

    private static function mapear(array $fila): array
    {
        $mapa = [];
        foreach ($fila as $i => $celda) {
            $t = trim(preg_replace('/[^a-z0-9 ]/', ' ', self::normal((string) $celda)));
            $t = preg_replace('/\s+/', ' ', $t);
            if ($t === '') {
                continue;
            }
            foreach (self::COLUMNAS as $k => $c) {
                if (! isset($mapa[$k]) && (in_array($t, $c[2], true) || $t === trim(preg_replace('/[^a-z0-9 ]/', ' ', self::normal($c[0]))))) {
                    $mapa[$k] = $i;
                    break;
                }
            }
        }

        // «Descripción» es la columna adicional solo si ya se reconoció «Artículo»
        return $mapa;
    }

    private static function normal(string $t): string
    {
        $t = mb_strtolower(trim($t));

        return strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'ñ']);
    }

    private static function numero(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $t = str_replace(['$', ',', ' ', 'MXN'], '', (string) $v);

        return is_numeric($t) ? (float) $t : null;
    }

    /** @return array{0: ?string, 1: ?string} [iva, error] */
    private static function iva(mixed $v): array
    {
        $t = self::normal((string) $v);
        if ($t === '') {
            return ['0.16', null];
        }
        if (str_starts_with($t, 'exen')) {
            return ['exento', null];
        }
        $n = self::numero(str_replace('%', '', $t));
        if ($n === null) {
            return [null, 'IVA no válido (usa 16%, 8%, 0% o Exento)'];
        }
        $n = $n > 1 ? $n / 100 : $n;

        return match (true) {
            abs($n - 0.16) < 0.0001 => ['0.16', null],
            abs($n - 0.08) < 0.0001 => ['0.08', null],
            abs($n) < 0.0001 => ['0.00', null],
            default => [null, 'IVA no válido (usa 16%, 8%, 0% o Exento)'],
        };
    }

    private static function fecha(mixed $v): ?string
    {
        try {
            if (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v) && (float) $v > 20000)) {
                return Carbon::instance(ExcelFecha::excelToDateTimeObject((float) $v))->toDateString();
            }
            $t = trim((string) $v);
            foreach (['d/m/Y', 'd-m-Y', 'd/m/y', 'Y-m-d', 'd.m.Y'] as $f) {
                $d = \DateTime::createFromFormat("!$f", $t);
                if ($d && $d->format($f) === $t) {
                    return $d->format('Y-m-d');
                }
            }
        } catch (Throwable) {
        }

        return null;
    }
}
