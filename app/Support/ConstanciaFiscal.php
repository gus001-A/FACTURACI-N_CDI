<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;
use Smalot\PdfParser\Parser;

/**
 * Lee la Constancia de Situación Fiscal (PDF que emite el SAT) y extrae los datos del contribuyente
 * para llenar el formulario de cliente. El archivo no se guarda: solo se lee en memoria.
 */
class ConstanciaFiscal
{
    /** Etiquetas de la constancia, en el orden en que suelen aparecer. El valor de cada una termina donde empieza la siguiente. */
    private const ETIQUETAS = [
        'idCIF:', 'RFC:', 'CURP:', 'Nombre (s):', 'Primer Apellido:', 'Segundo Apellido:', 'Denominación/Razón Social:', 'Denominación o Razón Social:', 'Régimen Capital:',
        'Nombre Comercial:', 'Fecha inicio de operaciones:', 'Estatus en el padrón:', 'Fecha de último cambio de estado:', 'Lugar y Fecha de Emisión',
        'Datos del domicilio registrado', 'Código Postal:', 'Tipo de Vialidad:', 'Nombre de Vialidad:', 'Número Exterior:', 'Número Interior:',
        'Nombre de la Colonia:', 'Nombre de la Localidad:', 'Nombre del Municipio o Demarcación Territorial:', 'Nombre de la Entidad Federativa:',
        'Entre Calle:', 'Y Calle:', 'Correo Electrónico:', 'Tel. Fijo Lada:', 'Tel. Movil Lada:', 'Número:', 'Estado de la situación', 'Actividades Económicas',
        'Regímenes:', 'Obligaciones:', 'Sus datos personales', 'Cadena Original Sello:', 'Página',
    ];

    public static function desdeArchivo(string $ruta): array
    {
        try {
            $texto = (new Parser)->parseFile($ruta)->getText();
        } catch (\Throwable) {
            throw new RuntimeException('No se pudo leer el PDF. Verifica que sea la constancia original descargada del SAT.');
        }

        return self::desdeTexto($texto);
    }

    public static function desdeTexto(string $texto): array
    {
        $t = trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $texto)));
        if (mb_strlen($t) < 80) {
            throw new RuntimeException('El PDF no tiene texto legible (¿es una imagen escaneada?). Descarga la constancia original del portal del SAT.');
        }
        $n = Str::upper(Str::ascii($t));
        if (! str_contains($n, 'CONSTANCIA DE SITUACION FISCAL') && ! str_contains($n, 'CEDULA DE IDENTIFICACION FISCAL')) {
            throw new RuntimeException('El archivo no parece una Constancia de Situación Fiscal del SAT.');
        }

        $v = fn (string ...$etiquetas) => collect($etiquetas)->map(fn ($e) => self::valor($t, $e))->first(fn ($x) => $x !== null);

        $rfc = mb_strtoupper(preg_replace('/\s/', '', (string) $v('RFC:')));
        if (! preg_match(Sat::RFC_REGEX, $rfc)) {
            // Respaldo: primer RFC con formato válido que aparezca en el documento
            preg_match('/\b([A-ZÑ&]{3,4}\d{6}[A-Z\d]{3})\b/u', $t, $m);
            $rfc = $m[1] ?? '';
        }
        if ($rfc === '') {
            throw new RuntimeException('No se encontró el RFC en la constancia.');
        }
        $moral = Sat::esMoral($rfc);

        $razon = $moral
            ? $v('Denominación/Razón Social:', 'Denominación o Razón Social:')
            : trim(implode(' ', array_filter([$v('Nombre (s):'), $v('Primer Apellido:'), $v('Segundo Apellido:')])));
        $razon = $razon ? mb_strtoupper(trim(preg_replace(Sat::REGIMEN_CAPITAL_REGEX, '', $razon))) : null;

        $tipoVialidad = $v('Tipo de Vialidad:');
        $vialidad = $v('Nombre de Vialidad:');
        $calle = $vialidad ? trim((in_array(Str::upper(Str::ascii((string) $tipoVialidad)), ['', 'CALLE'], true) ? '' : $tipoVialidad.' ').$vialidad) : null;

        $regimenes = self::regimenes($t);
        $cp = preg_replace('/\D/', '', (string) $v('Código Postal:'));

        return [
            'rfc' => $rfc,
            'persona' => $moral ? 'moral' : 'fisica',
            'razon_social' => $razon,
            'nombre_comercial' => $v('Nombre Comercial:'),
            'regimen_fiscal' => $regimenes[0] ?? null,
            'regimenes' => $regimenes,
            'codigo_postal' => strlen($cp) === 5 ? $cp : null,
            'calle' => $calle,
            'num_exterior' => $v('Número Exterior:'),
            'num_interior' => $v('Número Interior:'),
            'colonia' => $v('Nombre de la Colonia:'),
            'localidad' => $v('Nombre de la Localidad:'),
            'municipio' => $v('Nombre del Municipio o Demarcación Territorial:'),
            'estado' => self::estado($v('Nombre de la Entidad Federativa:')),
            'referencia' => ($a = $v('Entre Calle:')) ? 'Entre '.$a.(($b = $v('Y Calle:')) ? " y $b" : '') : null,
            'correo' => ($c = mb_strtolower((string) $v('Correo Electrónico:'))) && filter_var($c, FILTER_VALIDATE_EMAIL) ? $c : null,
            'id_cif' => preg_replace('/\D/', '', (string) $v('idCIF:')) ?: null,
            'estatus' => $v('Estatus en el padrón:'),
            'telefono' => self::telefono($t, 'Fijo'),
            'celular' => self::telefono($t, 'M[oó]vil'),
        ];
    }

    /** «Tel. Fijo Lada: 777 Número: 3123456» → 7773123456 (solo si quedan 10 dígitos). */
    private static function telefono(string $t, string $tipo): ?string
    {
        if (! preg_match('/Tel\.?\s*'.$tipo.'\s*Lada:\s*([\d\s]*?)\s*Número:\s*([\d\s-]*)/iu', $t, $m)) {
            return null;
        }
        $num = preg_replace('/\D/', '', $m[1].$m[2]);

        return strlen($num) === 10 ? $num : null;
    }

    /** Texto entre la etiqueta y la siguiente etiqueta conocida. */
    private static function valor(string $t, string $etiqueta): ?string
    {
        $i = mb_stripos($t, $etiqueta);
        if ($i === false) {
            return null;
        }
        $inicio = $i + mb_strlen($etiqueta);
        $fin = mb_strlen($t);
        foreach (self::ETIQUETAS as $otra) {
            if ($otra === $etiqueta) {
                continue;
            }
            $j = mb_stripos($t, $otra, $inicio);
            // «Número:» (teléfono) no debe cortar «Número Exterior:»
            if ($j !== false && $j < $fin && ! ($otra === 'Número:' && $j === $inicio)) {
                $fin = $j;
            }
        }
        $valor = trim(mb_substr($t, $inicio, $fin - $inicio), " \t:");

        return $valor === '' ? null : $valor;
    }

    /** Claves de régimen vigentes (sin fecha de fin) en el orden de la constancia. */
    private static function regimenes(string $t): array
    {
        $i = mb_stripos($t, 'Regímenes:');
        if ($i === false) {
            return [];
        }
        $fin = mb_stripos($t, 'Obligaciones:', $i) ?: mb_strlen($t);
        $seccion = Str::upper(Str::ascii(mb_substr($t, $i, $fin - $i)));

        $hallados = [];
        foreach (Sat::REGIMENES as $clave => [$desc]) {
            $d = Str::upper(Str::ascii($desc));
            $pos = strpos($seccion, $d);
            if ($pos === false) {
                continue;
            }
            // Si tras las fechas aparece una segunda fecha, el régimen ya terminó
            $resto = substr($seccion, $pos + strlen($d), 40);
            if (preg_match_all('#\d{2}/\d{2}/\d{4}#', $resto) >= 2) {
                continue;
            }
            $hallados[$pos] = (string) $clave;
        }
        ksort($hallados);

        return array_values($hallados);
    }

    /** «VERACRUZ DE IGNACIO DE LA LLAVE» → «Veracruz»; «MEXICO» → «Estado de México». */
    public static function estado(?string $texto): ?string
    {
        if (! $texto) {
            return null;
        }
        $n = Str::upper(Str::ascii(trim($texto)));
        $especiales = ['MEXICO' => 'Estado de México', 'ESTADO DE MEXICO' => 'Estado de México', 'DISTRITO FEDERAL' => 'Ciudad de México'];
        if (isset($especiales[$n])) {
            return $especiales[$n];
        }
        foreach (Sat::ESTADOS as $e) {
            $ne = Str::upper(Str::ascii($e));
            if ($n === $ne || str_starts_with($n, $ne.' ')) {
                return $e;
            }
        }

        return null;
    }
}
