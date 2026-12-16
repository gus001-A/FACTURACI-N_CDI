<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Lee un CFDI completo para mostrarlo en el visor: comprobante, emisor, receptor, conceptos con sus impuestos,
 * resumen de impuestos, relacionados, pagos, timbre y revisiones de consistencia. Además deja el XML con sangría.
 */
class VisorCfdi
{
    public const EXPORTACION = ['01' => 'No aplica', '02' => 'Definitiva con clave A1', '03' => 'Temporal', '04' => 'Definitiva con clave distinta a A1'];

    public const RELACIONES = [
        '01' => 'Nota de crédito de los documentos relacionados', '02' => 'Nota de débito de los documentos relacionados', '03' => 'Devolución de mercancía',
        '04' => 'Sustitución de los CFDI previos', '05' => 'Traslados de mercancías facturados previamente', '06' => 'Factura generada por los traslados previos',
        '07' => 'CFDI por aplicación de anticipo',
    ];

    public const IMPUESTOS = ['001' => 'ISR', '002' => 'IVA', '003' => 'IEPS'];

    public static function analizar(string $xml): array
    {
        $base = LectorCfdi::leer($xml); // valida que sea un CFDI timbrado 3.3 o 4.0
        $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = false;
        $previo = libxml_use_internal_errors(true);
        $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previo);
        $raiz = $doc->documentElement;
        $x = new DOMXPath($doc);
        $uno = fn (string $ruta, ?DOMElement $ctx = null) => $x->query($ruta, $ctx ?? $raiz)->item(0);
        $todos = fn (string $ruta, ?DOMElement $ctx = null) => iterator_to_array($x->query($ruta, $ctx ?? $raiz));
        $at = fn (?\DOMNode $n, string $a) => $n instanceof DOMElement && $n->hasAttribute($a) ? trim($n->getAttribute($a)) : null;
        $num = fn (?string $v) => $v === null || $v === '' ? 0.0 : (float) $v;
        $et = fn (?string $k, array $cat) => $k === null || $k === '' ? null : $k.(isset($cat[$k]) ? ' · '.(is_array($cat[$k]) ? $cat[$k][0] : $cat[$k]) : '');
        $impuestos = function (?DOMElement $nodo) use ($todos, $at, $num) {
            $lista = fn (string $q) => array_map(fn ($n) => [
                'base' => $at($n, 'Base') !== null ? $num($at($n, 'Base')) : null, 'impuesto' => self::IMPUESTOS[$at($n, 'Impuesto')] ?? $at($n, 'Impuesto'),
                'factor' => $at($n, 'TipoFactor'), 'tasa' => $at($n, 'TasaOCuota') !== null ? (float) $at($n, 'TasaOCuota') : null,
                'importe' => $at($n, 'Importe') !== null ? $num($at($n, 'Importe')) : null,
            ], $nodo ? $todos($q, $nodo) : []);

            return ['traslados' => $lista('./*[local-name()="Traslados"]/*[local-name()="Traslado"]'), 'retenciones' => $lista('./*[local-name()="Retenciones"]/*[local-name()="Retencion"]')];
        };

        $emisor = $uno('./*[local-name()="Emisor"]');
        $receptor = $uno('./*[local-name()="Receptor"]');
        $global = $uno('./*[local-name()="InformacionGlobal"]');
        $tfd = $uno('.//*[local-name()="Complemento"]/*[local-name()="TimbreFiscalDigital"]');

        $conceptos = [];
        foreach ($todos('./*[local-name()="Conceptos"]/*[local-name()="Concepto"]') as $c) {
            $conceptos[] = [
                'clave' => $at($c, 'ClaveProdServ'), 'no_identificacion' => $at($c, 'NoIdentificacion'), 'cantidad' => $num($at($c, 'Cantidad')),
                'clave_unidad' => $at($c, 'ClaveUnidad'), 'unidad' => $at($c, 'Unidad'), 'descripcion' => $at($c, 'Descripcion'),
                'valor_unitario' => $num($at($c, 'ValorUnitario')), 'importe' => $num($at($c, 'Importe')), 'descuento' => $num($at($c, 'Descuento')),
                'objeto_imp' => $et($at($c, 'ObjetoImp'), CatalogosSat::OBJETOS_IMPUESTO),
                ...$impuestos($uno('./*[local-name()="Impuestos"]', $c)),
            ];
        }
        $resumen = $uno('./*[local-name()="Impuestos"]');
        $trasladados = $num($at($resumen, 'TotalImpuestosTrasladados'));
        $retenidos = $num($at($resumen, 'TotalImpuestosRetenidos'));

        $relacionados = [];
        foreach ($todos('./*[local-name()="CfdiRelacionados"]') as $g) {
            foreach ($todos('./*[local-name()="CfdiRelacionado"]', $g) as $r) {
                $relacionados[] = ['tipo' => $et($at($g, 'TipoRelacion'), self::RELACIONES), 'uuid' => mb_strtoupper((string) $at($r, 'UUID'))];
            }
        }

        // Revisiones de consistencia
        $revisiones = [];
        $agrega = function (string $nivel, string $texto) use (&$revisiones) {
            $revisiones[] = ['nivel' => $nivel, 'texto' => $texto];
        };
        $sello = (string) $at($raiz, 'Sello');
        $prueba = str_contains($sello, 'SIN-VALIDEZ') || str_contains((string) $at($tfd, 'SelloSAT'), 'SIN-VALIDEZ');
        $base['version'] === '4.0' ? $agrega('ok', 'CFDI versión 4.0') : $agrega('warn', "CFDI versión {$base['version']}: desde abril de 2023 solo se emite la 4.0.");
        $prueba ? $agrega('bad', 'Timbrado de pruebas: no tiene validez fiscal.') : $agrega('ok', 'Timbrado: trae el complemento TimbreFiscalDigital con UUID.');
        if ($base['tipo'] !== 'P') {
            $sumaConceptos = round(array_sum(array_column($conceptos, 'importe')), 2);
            abs($sumaConceptos - $base['subtotal']) <= 0.01 * max(1, count($conceptos))
                ? $agrega('ok', 'La suma de los conceptos coincide con el subtotal.')
                : $agrega('bad', 'La suma de los conceptos ($'.number_format($sumaConceptos, 2).') no coincide con el subtotal ($'.number_format($base['subtotal'], 2).').');
            $calculado = round($base['subtotal'] - $base['descuento'] + $trasladados - $retenidos, 2);
            abs($calculado - $base['total']) <= 0.02
                ? $agrega('ok', 'El total cuadra: subtotal − descuento + traslados − retenciones.')
                : $agrega('bad', 'El total ($'.number_format($base['total'], 2).') no cuadra con subtotal − descuento + impuestos ($'.number_format($calculado, 2).').');
        }
        if ($base['metodo_pago'] === 'PPD' && $base['forma_pago'] && $base['forma_pago'] !== '99') {
            $agrega('warn', 'Método PPD con forma de pago distinta de 99 (por definir).');
        }

        $rfcEmisor = $base['emisor_rfc'];
        $rfcReceptor = $base['receptor_rfc'];

        return [
            ...$base,
            'conceptos' => $conceptos,
            'tipo_txt' => LectorCfdi::TIPOS[$base['tipo']] ?? $base['tipo'],
            'lugar_expedicion' => $at($raiz, 'LugarExpedicion'), 'exportacion' => $et($at($raiz, 'Exportacion'), self::EXPORTACION),
            'condiciones' => $at($raiz, 'CondicionesDePago'), 'no_certificado' => $at($raiz, 'NoCertificado'),
            'forma_txt' => $et($base['forma_pago'], Sat::FORMAS_PAGO), 'metodo_txt' => $et($base['metodo_pago'], CatalogosSat::METODOS_PAGO),
            'emisor_regimen_txt' => $et($base['emisor_regimen'], Sat::REGIMENES),
            'receptor_cp' => $at($receptor, 'DomicilioFiscalReceptor'), 'receptor_regimen' => $et($at($receptor, 'RegimenFiscalReceptor'), Sat::REGIMENES),
            'receptor_extranjero' => $at($receptor, 'ResidenciaFiscal') ? $at($receptor, 'ResidenciaFiscal').' · '.$at($receptor, 'NumRegIdTrib') : null,
            'uso_txt' => $et($base['uso_cfdi'], Sat::USOS_CFDI),
            'global' => $global ? ['periodicidad' => $et($at($global, 'Periodicidad'), CatalogosSat::PERIODICIDADES), 'meses' => $et($at($global, 'Meses'), CatalogosSat::MESES), 'anio' => $at($global, 'Año')] : null,
            'impuestos' => [...$impuestos($resumen), 'total_trasladados' => $trasladados, 'total_retenidos' => $retenidos],
            'relacionados' => $relacionados,
            'timbre' => ['uuid' => $base['uuid'], 'fecha' => $base['fecha_timbrado'], 'rfc_prov' => $at($tfd, 'RfcProvCertif'), 'no_certificado_sat' => $at($tfd, 'NoCertificadoSAT'),
                'sello_cfd' => $at($tfd, 'SelloCFD'), 'sello_sat' => $at($tfd, 'SelloSAT'), 'version' => $at($tfd, 'Version')],
            'prueba' => $prueba,
            'revisiones' => $revisiones,
            // Liga para verificar el CFDI en el portal del SAT
            'verificar' => 'https://verificacfdi.facturaelectronica.sat.gob.mx/default.aspx?'.http_build_query(['id' => $base['uuid'], 're' => $rfcEmisor, 'rr' => $rfcReceptor,
                'tt' => number_format($base['total'], 6, '.', ''), 'fe' => substr($sello, -8)]),
            'xml' => self::sangria($doc),
        ];
    }

    /** XML con sangría para leerlo; si es enorme se devuelve tal cual. */
    private static function sangria(DOMDocument $doc): string
    {
        $doc->formatOutput = true;
        $txt = (string) $doc->saveXML();

        return strlen($txt) > 2_000_000 ? mb_substr($txt, 0, 2_000_000)."\n<!-- … XML recortado para mostrarlo … -->" : $txt;
    }
}
