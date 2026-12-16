<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Lee un CFDI timbrado (versión 3.3 o 4.0) y devuelve sus datos: timbre, emisor, receptor, totales,
 * impuestos (IVA 16/8/0/exento, IEPS, retenciones de ISR e IVA), conceptos, CFDI relacionados y complemento de pagos (1.0 y 2.0).
 * Se busca por nombre local de los nodos para no depender del prefijo del espacio de nombres.
 */
class LectorCfdi
{
    public const TIPOS = ['I' => 'Ingreso', 'E' => 'Egreso', 'P' => 'Pago', 'N' => 'Nómina', 'T' => 'Traslado'];

    public static function leer(string $xml): array
    {
        $xml = ltrim($xml, "\xEF\xBB\xBF \t\r\n");
        if ($xml === '' || ! str_starts_with($xml, '<')) {
            throw new RuntimeException('No es un archivo XML.');
        }
        $doc = new DOMDocument;
        $previo = libxml_use_internal_errors(true);
        // Sin red ni entidades externas
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previo);
        if (! $ok || ! $doc->documentElement) {
            throw new RuntimeException('El XML está dañado o incompleto.');
        }
        $raiz = $doc->documentElement;
        if ($raiz->localName !== 'Comprobante') {
            throw new RuntimeException('El XML no es un CFDI (no tiene el nodo Comprobante).');
        }
        $x = new DOMXPath($doc);
        $uno = fn (string $ruta, ?DOMElement $ctx = null) => $x->query($ruta, $ctx ?? $raiz)->item(0);
        $at = fn (?\DOMNode $n, string $a) => $n instanceof DOMElement && $n->hasAttribute($a) ? trim($n->getAttribute($a)) : null;
        $num = fn (?string $v) => $v === null || $v === '' ? 0.0 : (float) $v;

        $version = $at($raiz, 'Version') ?? $at($raiz, 'version');
        if (! in_array($version, ['3.3', '4.0'], true)) {
            throw new RuntimeException('Versión de CFDI no soportada ('.($version ?: 'sin versión').'); se aceptan 3.3 y 4.0.');
        }
        $tfd = $uno('.//*[local-name()="Complemento"]/*[local-name()="TimbreFiscalDigital"]');
        $uuid = mb_strtoupper((string) $at($tfd, 'UUID'));
        if (! preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $uuid)) {
            throw new RuntimeException('El CFDI no está timbrado (no trae el UUID del timbre fiscal).');
        }
        $emisor = $uno('./*[local-name()="Emisor"]');
        $receptor = $uno('./*[local-name()="Receptor"]');
        $tipo = mb_strtoupper((string) $at($raiz, 'TipoDeComprobante'));
        if (! isset(self::TIPOS[$tipo])) {
            throw new RuntimeException("Tipo de comprobante desconocido ({$tipo}).");
        }

        // Impuestos por concepto (más confiables que el resumen cuando hay tasas mixtas)
        $imp = ['iva_16' => 0.0, 'iva_8' => 0.0, 'base_iva_0' => 0.0, 'base_exenta' => 0.0, 'ieps' => 0.0, 'ret_isr' => 0.0, 'ret_iva' => 0.0];
        $conceptos = [];
        foreach ($x->query('./*[local-name()="Conceptos"]/*[local-name()="Concepto"]', $raiz) as $c) {
            $ivaConcepto = null;
            foreach ($x->query('./*[local-name()="Impuestos"]/*[local-name()="Traslados"]/*[local-name()="Traslado"]', $c) as $t) {
                $impuesto = $at($t, 'Impuesto');
                $tasa = $num($at($t, 'TasaOCuota'));
                if ($impuesto === '002' || $impuesto === 'IVA') {
                    if ($at($t, 'TipoFactor') === 'Exento') {
                        $imp['base_exenta'] += $num($at($t, 'Base'));
                        $ivaConcepto = 'exento';
                    } elseif (abs($tasa) < 0.00001) {
                        $imp['base_iva_0'] += $num($at($t, 'Base'));
                        $ivaConcepto = '0';
                    } else {
                        $imp[$tasa > 0.1 ? 'iva_16' : 'iva_8'] += $num($at($t, 'Importe'));
                        $ivaConcepto = rtrim(rtrim(number_format($tasa * 100, 2), '0'), '.');
                    }
                } elseif ($impuesto === '003' || $impuesto === 'IEPS') {
                    $imp['ieps'] += $num($at($t, 'Importe'));
                }
            }
            foreach ($x->query('./*[local-name()="Impuestos"]/*[local-name()="Retenciones"]/*[local-name()="Retencion"]', $c) as $r) {
                $impuesto = $at($r, 'Impuesto');
                if ($impuesto === '001' || $impuesto === 'ISR') {
                    $imp['ret_isr'] += $num($at($r, 'Importe'));
                } elseif ($impuesto === '002' || $impuesto === 'IVA') {
                    $imp['ret_iva'] += $num($at($r, 'Importe'));
                }
            }
            $conceptos[] = [
                'clave' => $at($c, 'ClaveProdServ'), 'no_identificacion' => $at($c, 'NoIdentificacion'), 'cantidad' => $num($at($c, 'Cantidad')),
                'clave_unidad' => $at($c, 'ClaveUnidad'), 'unidad' => $at($c, 'Unidad'), 'descripcion' => mb_substr((string) $at($c, 'Descripcion'), 0, 1000),
                'valor_unitario' => $num($at($c, 'ValorUnitario')), 'importe' => $num($at($c, 'Importe')), 'descuento' => $num($at($c, 'Descuento')),
                'objeto_imp' => $at($c, 'ObjetoImp'), 'iva' => $ivaConcepto,
            ];
        }
        // Sin impuestos por concepto (CFDI antiguos): se toma el resumen del comprobante
        if (array_sum($imp) == 0) {
            foreach ($x->query('./*[local-name()="Impuestos"]/*[local-name()="Traslados"]/*[local-name()="Traslado"]', $raiz) as $t) {
                $tasa = $num($at($t, 'TasaOCuota'));
                if ($at($t, 'Impuesto') === '002' && $tasa > 0) {
                    $imp[$tasa > 0.1 ? 'iva_16' : 'iva_8'] += $num($at($t, 'Importe'));
                } elseif ($at($t, 'Impuesto') === '003') {
                    $imp['ieps'] += $num($at($t, 'Importe'));
                }
            }
            foreach ($x->query('./*[local-name()="Impuestos"]/*[local-name()="Retenciones"]/*[local-name()="Retencion"]', $raiz) as $r) {
                $imp[$at($r, 'Impuesto') === '001' ? 'ret_isr' : 'ret_iva'] += $num($at($r, 'Importe'));
            }
        }

        $relacionados = [];
        foreach ($x->query('./*[local-name()="CfdiRelacionados"]', $raiz) as $grupo) {
            foreach ($x->query('./*[local-name()="CfdiRelacionado"]', $grupo) as $r) {
                $relacionados[] = ['tipo_relacion' => $at($grupo, 'TipoRelacion'), 'uuid' => mb_strtoupper((string) $at($r, 'UUID'))];
            }
        }

        // Complemento de recepción de pagos (1.0 o 2.0)
        $pagos = [];
        foreach ($x->query('.//*[local-name()="Complemento"]/*[local-name()="Pagos"]/*[local-name()="Pago"]', $raiz) as $p) {
            $docs = [];
            foreach ($x->query('./*[local-name()="DoctoRelacionado"]', $p) as $d) {
                $docs[] = ['uuid' => mb_strtoupper((string) $at($d, 'IdDocumento')), 'serie' => $at($d, 'Serie'), 'folio' => $at($d, 'Folio'),
                    'parcialidad' => (int) $at($d, 'NumParcialidad'), 'pagado' => $num($at($d, 'ImpPagado')), 'saldo' => $num($at($d, 'ImpSaldoInsoluto')),
                    'moneda' => $at($d, 'MonedaDR')];
            }
            $pagos[] = ['fecha' => $at($p, 'FechaPago'), 'forma' => $at($p, 'FormaDePagoP'), 'moneda' => $at($p, 'MonedaP'), 'monto' => $num($at($p, 'Monto')), 'documentos' => $docs];
        }

        $fecha = $at($raiz, 'Fecha');
        if (! $fecha || strtotime($fecha) === false) {
            throw new RuntimeException('El CFDI no trae una fecha válida.');
        }

        return [
            'uuid' => $uuid, 'version' => $version, 'tipo' => $tipo,
            'serie' => $at($raiz, 'Serie'), 'folio' => $at($raiz, 'Folio'),
            'fecha' => date('Y-m-d H:i:s', strtotime($fecha)),
            'fecha_timbrado' => ($ft = $at($tfd, 'FechaTimbrado')) && strtotime($ft) ? date('Y-m-d H:i:s', strtotime($ft)) : null,
            'emisor_rfc' => mb_strtoupper((string) $at($emisor, 'Rfc')), 'emisor_nombre' => $at($emisor, 'Nombre'), 'emisor_regimen' => $at($emisor, 'RegimenFiscal'),
            'receptor_rfc' => mb_strtoupper((string) $at($receptor, 'Rfc')), 'receptor_nombre' => $at($receptor, 'Nombre'), 'uso_cfdi' => $at($receptor, 'UsoCFDI'),
            'metodo_pago' => $at($raiz, 'MetodoPago'), 'forma_pago' => $at($raiz, 'FormaPago'),
            'moneda' => mb_substr($at($raiz, 'Moneda') ?: 'MXN', 0, 3), 'tipo_cambio' => ($tc = $at($raiz, 'TipoCambio')) ? (float) $tc : null,
            'subtotal' => round($num($at($raiz, 'SubTotal')), 2), 'descuento' => round($num($at($raiz, 'Descuento')), 2), 'total' => round($num($at($raiz, 'Total')), 2),
            ...array_map(fn ($v) => round($v, 2), $imp),
            'conceptos' => $conceptos, 'relacionados' => $relacionados ?: null, 'pagos' => $pagos ?: null,
        ];
    }

    /**
     * Archivos XML de una carga: sueltos o dentro de ZIP (como la descarga masiva del SAT).
     *
     * @param  iterable<UploadedFile>  $archivos
     * @return list<array{nombre: string, xml: ?string, error: ?string}>
     */
    public static function extraer(iterable $archivos, int $maximo = 1000): array
    {
        $salida = [];
        foreach ($archivos as $a) {
            $nombre = $a->getClientOriginalName();
            if (preg_match('/\.zip$/i', $nombre)) {
                $zip = new \ZipArchive;
                if ($zip->open($a->getRealPath()) !== true) {
                    $salida[] = ['nombre' => $nombre, 'xml' => null, 'error' => 'No se pudo abrir el ZIP.'];

                    continue;
                }
                for ($i = 0; $i < $zip->numFiles && count($salida) < $maximo; $i++) {
                    $st = $zip->statIndex($i);
                    if (! $st || ! preg_match('/\.xml$/i', $st['name']) || str_contains($st['name'], '__MACOSX')) {
                        continue;
                    }
                    if ($st['size'] > 5 * 1024 * 1024) {
                        $salida[] = ['nombre' => basename($st['name']), 'xml' => null, 'error' => 'El XML pesa más de 5 MB.'];

                        continue;
                    }
                    $salida[] = ['nombre' => basename($st['name']), 'xml' => (string) $zip->getFromIndex($i), 'error' => null];
                }
                $zip->close();
            } else {
                $salida[] = ['nombre' => $nombre, 'xml' => (string) file_get_contents($a->getRealPath()), 'error' => null];
            }
            if (count($salida) >= $maximo) {
                break;
            }
        }

        return $salida;
    }
}
