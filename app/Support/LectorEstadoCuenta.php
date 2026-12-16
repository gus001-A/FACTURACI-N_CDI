<?php

namespace App\Support;

use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use RuntimeException;
use Throwable;

/**
 * Lee el archivo original de cualquier banco (XLS, XLSX o CSV) sin plantilla ni configuración:
 * busca la fila de encabezados, reconoce cada dato por sus nombres habituales, convierte fechas e importes
 * y valida cada movimiento (y la secuencia de saldos, si el archivo los trae).
 */
class LectorEstadoCuenta
{
    /** Orden en que se asignan las columnas: el concepto antes que la referencia («Concepto / Referencia» es el concepto). */
    private const ORDEN = ['fecha', 'concepto', 'deposito', 'retiro', 'importe', 'saldo', 'tipo', 'movimiento', 'referencia'];

    /** Datos que se importan de un estado de cuenta. */
    public const CAMPOS = [
        'fecha' => 'Fecha',
        'movimiento' => 'Número de movimiento',
        'concepto' => 'Concepto',
        'referencia' => 'Referencia',
        'deposito' => 'Abono',
        'retiro' => 'Cargo',
        'importe' => 'Importe (con signo)',
        'tipo' => 'Tipo (cargo o abono)',
        'saldo' => 'Saldo',
    ];

    /** Encabezados con que los bancos nombran cada dato, en orden de preferencia (BBVA, Banorte, Santander, Banamex, HSBC…). */
    public const ENCABEZADOS = [
        'fecha' => ['Fecha', 'Día', 'Fecha de operación', 'Fecha operación', 'Fecha de movimiento', 'Fecha movimiento', 'Fecha de aplicación', 'Fecha valor', 'Date'],
        'movimiento' => ['Movimiento', 'No. movimiento', 'Número de movimiento', 'Núm. movimiento', 'No. de movimiento', 'Folio', 'Secuencia', 'Número'],
        'concepto' => ['Concepto / Referencia', 'Concepto', 'Descripción detallada', 'Descripción', 'Detalle', 'Detalle del movimiento', 'Description'],
        'referencia' => ['Referencia', 'Referencia numérica', 'Referencia alfanumérica', 'Reference'],
        'deposito' => ['Abono', 'Abonos', 'Depósito', 'Depósitos', 'Ingreso', 'Ingresos', 'Crédito', 'Créditos', 'Credit'],
        'retiro' => ['Cargo', 'Cargos', 'Retiro', 'Retiros', 'Egreso', 'Egresos', 'Débito', 'Débitos', 'Debit'],
        'importe' => ['Importe', 'Monto', 'Cantidad', 'Amount'],
        'tipo' => ['Tipo', 'Tipo de movimiento', 'Cargo/Abono'],
        'saldo' => ['Saldo', 'Saldo operación', 'Saldo final', 'Saldo disponible', 'Balance'],
    ];

    private const MESES = ['ene' => 1, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7,
        'ago' => 8, 'aug' => 8, 'sep' => 9, 'set' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12];

    /**
     * @return array{banco: ?string, fila_encabezado: int, mapeo: array<string, string>, movimientos: array<int, array>, avisos: array<int, string>}
     */
    public static function leer(string $ruta, string $extension, ?string $nombre = null): array
    {
        $hojas = self::hojas($ruta, strtolower($extension));
        $mejor = null;
        foreach ($hojas as $filas) {
            $d = self::detectar($filas);
            if ($d && (! $mejor || $d['puntos'] > $mejor['puntos'])) {
                $mejor = [...$d, 'filas' => $filas];
            }
        }
        if (! $mejor) {
            throw new RuntimeException('No se reconocieron los encabezados del archivo (fecha, concepto e importes). Revisa que sea el archivo original del banco.');
        }

        $idx = $mejor['indices'];
        $encabezados = $mejor['filas'][$mejor['fila']];
        $datos = array_filter($mejor['filas'], fn ($n) => $n > $mejor['fila'], ARRAY_FILTER_USE_KEY);
        $orden = self::ordenFechas(array_map(fn ($f) => $f[$idx['fecha']] ?? null, $datos));
        $movs = [];
        foreach ($datos as $n => $fila) {
            $m = self::movimiento($fila, $idx, $orden);
            if ($m === null) {
                continue;
            }
            $m['fila'] = $n + 1; // número de renglón como se ve en Excel
            $movs[] = $m;
        }
        $movs = self::identificar($movs);

        $avisos = [];
        if (! array_filter($movs, fn ($m) => ! $m['error'])) {
            $avisos[] = 'No se encontraron movimientos con fecha e importe debajo de los encabezados.';
        }
        if (isset($idx['saldo']) && ($sinCuadrar = self::saldosSinCuadrar($movs)) > 0) {
            $avisos[] = "{$sinCuadrar} movimiento(s) no cuadran con el saldo del renglón anterior. Revisa que el archivo esté completo.";
        }

        return [
            'banco' => self::banco(array_filter($mejor['filas'], fn ($n) => $n < $mejor['fila'], ARRAY_FILTER_USE_KEY), $nombre),
            'fila_encabezado' => $mejor['fila'] + 1,
            'mapeo' => collect($idx)->map(fn ($i) => trim((string) $encabezados[$i]))->all(),
            'movimientos' => $movs,
            'avisos' => $avisos,
        ];
    }

    /** Orden de las fechas escritas como texto: si algún primer número pasa de 12 es día/mes; si es el segundo, mes/día. Por omisión día/mes. */
    public static function ordenFechas(array $valores): string
    {
        foreach ($valores as $v) {
            if (is_string($v) && preg_match('/^\s*(\d{1,2})[-\/.](\d{1,2})[-\/.]\d{2,4}/', $v, $m)) {
                if ((int) $m[1] > 12) {
                    return 'dmy';
                }
                if ((int) $m[2] > 12) {
                    return 'mdy';
                }
            }
        }

        return 'dmy';
    }

    /** Banco que aparece en los renglones de arriba de los encabezados (logotipo, datos de la cuenta) o en el nombre del archivo. */
    public static function banco(array $filas, ?string $nombre): ?string
    {
        $texto = ' '.self::normal(implode(' ', [$nombre ?? '', ...array_map(fn ($f) => implode(' ', array_filter($f, 'is_scalar')), $filas)])).' ';
        foreach (Bancos::TODOS as $banco) {
            $clave = self::normal(str_replace(['Banco ', ' México', ' by OXXO'], '', $banco));
            $palabras = $banco === 'BBVA Bancomer' ? ['bbva', 'bancomer'] : [$clave];
            foreach ($palabras as $p) {
                if (mb_strlen($p) >= 4 && preg_match('/[^a-z0-9]'.preg_quote($p, '/').'[^a-z0-9]/', $texto)) {
                    return $banco;
                }
            }
        }

        return null;
    }

    /**
     * Llave (identidad) y huella (datos) de cada movimiento válido, para la importación acumulativa.
     * Con número de movimiento del banco: fecha + número. Sin él: fecha + importe + orden dentro de los que comparten fecha e importe,
     * ordenados por concepto y saldo (así el orden no depende de si el banco lista ascendente o descendente).
     */
    public static function identificar(array $movs): array
    {
        $grupos = [];
        foreach ($movs as $i => $m) {
            if (! $m['error'] && ! $m['movimiento']) {
                $grupos[implode('|', [$m['fecha'], $m['deposito'], $m['retiro']])][] = $i;
            }
        }
        $orden = [];
        foreach ($grupos as $g => $indices) {
            usort($indices, fn ($a, $b) => [self::normal($movs[$a]['concepto']), $movs[$a]['saldo'], $a] <=> [self::normal($movs[$b]['concepto']), $movs[$b]['saldo'], $b]);
            foreach ($indices as $n => $i) {
                $orden[$i] = $n + 1;
            }
        }
        foreach ($movs as $i => &$m) {
            if ($m['error']) {
                continue;
            }
            $m['llave'] = hash('sha256', $m['movimiento'] ? "m|{$m['fecha']}|".self::normal($m['movimiento']) : "f|{$m['fecha']}|{$m['deposito']}|{$m['retiro']}|#{$orden[$i]}");
            $m['huella'] = self::huella($m);
        }
        unset($m);

        return $movs;
    }

    /** Huella de los datos del banco de un movimiento (para detectar diferencias al reimportar). */
    public static function huella(array $m): string
    {
        $saldo = $m['saldo'] === null ? '' : number_format((float) $m['saldo'], 2, '.', '');

        return hash('sha256', implode('|', [self::normal((string) $m['movimiento']), self::normal($m['concepto']), self::normal((string) $m['referencia']),
            number_format((float) $m['deposito'], 2, '.', ''), number_format((float) $m['retiro'], 2, '.', ''), $saldo]));
    }

    /** Filas de cada hoja del archivo. @return array<int, array<int, array<int, mixed>>> */
    public static function hojas(string $ruta, string $extension): array
    {
        try {
            $reader = $extension === 'csv' ? null : IOFactory::createReaderForFile($ruta);
        } catch (Throwable) {
            throw new RuntimeException('El archivo no es un Excel ni un CSV válido.');
        }
        if (! $reader || $reader instanceof Csv) {
            return [self::csv($ruta)];
        }
        try {
            $reader->setReadDataOnly(true);
            $libro = $reader->load($ruta);
        } catch (Throwable) {
            throw new RuntimeException('No se pudo abrir el archivo de Excel. Puede estar dañado o protegido con contraseña.');
        }
        $hojas = [];
        foreach ($libro->getWorksheetIterator() as $hoja) {
            // Se conservan las llaves: llave + 1 = número de renglón en Excel
            $filas = array_filter($hoja->toArray(null, true, false, false), fn ($f) => self::tieneDatos($f));
            if ($filas) {
                $hojas[] = $filas;
            }
        }

        return $hojas ?: throw new RuntimeException('El archivo está vacío.');
    }

    /** CSV con cualquier separador (, ; tab |) y codificación (UTF-8 o Windows-1252, como lo exportan los bancos). */
    private static function csv(string $ruta): array
    {
        $texto = (string) file_get_contents($ruta);
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'Windows-1252');
        }
        if (trim($texto) === '') {
            throw new RuntimeException('El archivo está vacío.');
        }
        $muestra = implode("\n", array_slice(preg_split('/\R/', $texto), 0, 15));
        $sep = collect([',', ';', "\t", '|'])->sortByDesc(fn ($s) => substr_count($muestra, $s))->first();

        $h = fopen('php://temp', 'r+');
        fwrite($h, $texto);
        rewind($h);
        $filas = [];
        for ($n = 0; ($f = fgetcsv($h, null, $sep, '"', '')) !== false; $n++) {
            if (self::tieneDatos($f)) {
                $filas[$n] = $f;
            }
        }
        fclose($h);

        return $filas;
    }

    /** Busca, en los primeros renglones, el que tiene más encabezados reconocidos (al menos fecha, concepto e importe). */
    private static function detectar(array $filas): ?array
    {
        $mejor = null;
        foreach (array_slice($filas, 0, 40, true) as $i => $fila) { // array_slice con true conserva el número de renglón
            $idx = self::indices($fila);
            if (! isset($idx['fecha'], $idx['concepto']) || ! (isset($idx['deposito']) || isset($idx['retiro']) || isset($idx['importe']))) {
                continue;
            }
            $puntos = count($idx);
            if (! $mejor || $puntos > $mejor['puntos']) {
                $mejor = ['fila' => $i, 'indices' => $idx, 'puntos' => $puntos];
            }
        }

        return $mejor;
    }

    /** Columna de cada dato: primero por coincidencia exacta del encabezado y luego si lo contiene. */
    public static function indices(array $fila): array
    {
        $enc = array_map(fn ($v) => is_scalar($v) ? self::normal((string) $v) : '', $fila);
        $usadas = [];
        $idx = [];
        foreach (self::ORDEN as $campo) {
            foreach (self::ENCABEZADOS[$campo] as $alias) {
                $a = self::normal($alias);
                if ($a === '') {
                    continue;
                }
                $col = collect($enc)->search(fn ($e, $k) => $e === $a && ! isset($usadas[$k]));
                if ($col === false && mb_strlen($a) >= 4) {
                    $col = collect($enc)->search(fn ($e, $k) => $e !== '' && str_contains($e, $a) && mb_strlen($e) <= mb_strlen($a) + 25 && ! isset($usadas[$k]));
                }
                if ($col !== false) {
                    $idx[$campo] = $col;
                    $usadas[$col] = true;
                    break;
                }
            }
        }

        return $idx;
    }

    /** Un renglón del archivo → movimiento (null si es un renglón vacío, de totales o sin importe). */
    private static function movimiento(array $fila, array $idx, string $orden): ?array
    {
        $val = fn (string $c) => isset($idx[$c]) ? ($fila[$idx[$c]] ?? null) : null;
        $txt = fn (string $c) => ($v = $val($c)) === null ? '' : trim(preg_replace('/\s+/u', ' ', (string) $v));

        $deposito = abs(self::importe($val('deposito')) ?? 0);
        $retiro = abs(self::importe($val('retiro')) ?? 0);
        if (isset($idx['importe'])) {
            $imp = self::importe($val('importe')) ?? 0;
            $tipo = self::normal($txt('tipo'));
            $esCargo = $tipo !== '' ? (bool) preg_match('/cargo|retiro|debito|egreso|^-$|^c$|^d$/', $tipo) && ! preg_match('/abono|deposito|credito|ingreso/', $tipo) : $imp < 0;
            $esCargo ? $retiro += abs($imp) : $deposito += abs($imp);
        }
        $concepto = $txt('concepto');
        $fechaTxt = $val('fecha');
        $fecha = self::fecha($fechaTxt, $orden);

        if ($deposito == 0 && $retiro == 0) {
            return null; // saldo inicial, totales, renglones informativos
        }
        if (! $fecha && preg_match('/total|saldo|suma/', self::normal($concepto.' '.$fechaTxt))) {
            return null;
        }
        $error = match (true) {
            ! $fecha && ($fechaTxt === null || trim((string) $fechaTxt) === '') => 'Sin fecha.',
            ! $fecha => 'Fecha no válida: «'.trim((string) $fechaTxt).'».',
            $deposito > 0 && $retiro > 0 => 'Trae depósito y retiro en el mismo renglón.',
            default => null,
        };

        return [
            'fecha' => $fecha,
            'movimiento' => mb_substr($txt('movimiento'), 0, 40) ?: null,
            'concepto' => $concepto !== '' ? $concepto : ($txt('referencia') ?: 'Sin concepto'),
            'referencia' => mb_substr($txt('referencia'), 0, 120) ?: null,
            'deposito' => round($deposito, 2),
            'retiro' => round($retiro, 2),
            'saldo' => isset($idx['saldo']) ? self::importe($val('saldo')) : null,
            'error' => $error,
        ];
    }

    /** "$1,234.56", "-1,234.56", "(1,234.56)", 1234.56 → número; vacío → null. */
    public static function importe(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_int($v) || is_float($v)) {
            return round((float) $v, 2);
        }
        $s = trim((string) $v);
        $negativo = str_starts_with($s, '(') || str_contains($s, '-');
        $s = preg_replace('/[^\d.,]/', '', $s);
        if ($s === '') {
            return null;
        }
        // "1.234,56" (coma decimal) → "1234.56"; "1,234.56" → "1234.56"
        $s = preg_match('/,\d{1,2}$/', $s) && str_contains($s, '.') || preg_match('/^\d+,\d{1,2}$/', $s) ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);

        return round((float) $s * ($negativo ? -1 : 1), 2);
    }

    /** Número de serie de Excel, "01/09/2026", "2026-09-01", "01/Sep/2026", "1-sep-26"… → "2026-09-01". */
    public static function fecha(mixed $v, string $orden = 'dmy'): ?string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d{5}(\.\d+)?$/', trim($v)))) {
            $n = (float) $v;

            return $n > 20000 && $n < 80000 ? FechaExcel::excelToDateTimeObject($n)->format('Y-m-d') : null;
        }
        $s = mb_strtolower(trim((string) $v));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);
        $anio = fn ($a) => strlen($a) === 2 ? 2000 + (int) $a : (int) $a;

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $s, $m)) {
            [$y, $mes, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})\b/', $s, $m)) {
            [$a, $b, $y] = [(int) $m[1], (int) $m[2], $anio($m[3])];
            [$d, $mes] = $orden === 'mdy' ? [$b, $a] : [$a, $b];
        } elseif (preg_match('/^(\d{1,2})[-\/. ]+([a-z]{3})[a-z]*\.?[-\/. ]+(\d{2}|\d{4})\b/', $s, $m) && isset(self::MESES[$m[2]])) {
            [$d, $mes, $y] = [(int) $m[1], self::MESES[$m[2]], $anio($m[3])];
        } else {
            return null;
        }

        return checkdate($mes, $d, $y) && $y >= 2000 && $y <= 2100 ? sprintf('%04d-%02d-%02d', $y, $mes, $d) : null;
    }

    /** Movimientos cuyo saldo no cuadra con el anterior (se prueba en orden ascendente y descendente; gana el que cuadra mejor). */
    private static function saldosSinCuadrar(array $movs): int
    {
        $v = array_values(array_filter($movs, fn ($m) => ! $m['error'] && $m['saldo'] !== null));
        if (count($v) < 2) {
            return 0;
        }
        $fallas = function (array $lista) {
            $n = 0;
            for ($i = 1; $i < count($lista); $i++) {
                $esperado = $lista[$i - 1]['saldo'] + $lista[$i]['deposito'] - $lista[$i]['retiro'];
                $n += abs($esperado - $lista[$i]['saldo']) > 0.01 ? 1 : 0;
            }

            return $n;
        };

        return min($fallas($v), $fallas(array_reverse($v)));
    }

    public static function normal(string $t): string
    {
        $t = mb_strtolower(trim($t));
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\/ ]/', ' ', $t)));
    }

    private static function tieneDatos(array $fila): bool
    {
        foreach ($fila as $c) {
            if ($c !== null && trim((string) $c) !== '') {
                return true;
            }
        }

        return false;
    }
}
