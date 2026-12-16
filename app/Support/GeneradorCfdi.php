<?php

namespace App\Support;

use App\Models\Empresa;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;

/**
 * Arma el XML de un CFDI 4.0 de ingreso a partir del encabezado y los conceptos ya calculados con CalculoCfdi
 * (impuestos por concepto y resumen de traslados y retenciones agrupados por impuesto, tipo de factor y tasa).
 * El sello y el certificado los pone el timbrado; aquí quedan vacíos.
 */
class GeneradorCfdi
{
    public const NS = 'http://www.sat.gob.mx/cfd/4';

    /**
     * @param  array  $enc  receptor_*, uso_cfdi, metodo_pago, forma_pago, moneda, tipo_cambio, condiciones, periodicidad, meses, anio y totales
     * @param  list<array>  $conceptos
     */
    public static function xml(Empresa $empresa, array $enc, array $conceptos, ?string $serie, string $folio, CarbonInterface $fecha): string
    {
        $f = fn ($n, int $d = 2) => number_format((float) $n, $d, '.', '');
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;
        $raiz = $doc->createElementNS(self::NS, 'cfdi:Comprobante');
        $doc->appendChild($raiz);
        $raiz->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $raiz->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation', self::NS.' http://www.sat.gob.mx/sitio_internet/cfd/4/cfdv40.xsd');
        $attrs = [
            'Version' => '4.0', 'Serie' => $serie, 'Folio' => $folio, 'Fecha' => $fecha->format('Y-m-d\TH:i:s'), 'Sello' => '',
            'FormaPago' => $enc['forma_pago'], 'NoCertificado' => '', 'Certificado' => '', 'CondicionesDePago' => $enc['condiciones'] ?? null,
            'SubTotal' => $f($enc['subtotal']), 'Descuento' => ($enc['descuento'] ?? 0) > 0 ? $f($enc['descuento']) : null,
            'Moneda' => $enc['moneda'], 'TipoCambio' => $enc['moneda'] !== 'MXN' && ! empty($enc['tipo_cambio']) ? $f($enc['tipo_cambio'], 6) : null,
            'Total' => $f($enc['total']), 'TipoDeComprobante' => 'I', 'Exportacion' => '01', 'MetodoPago' => $enc['metodo_pago'], 'LugarExpedicion' => $empresa->codigo_postal,
        ];
        self::atributos($raiz, $attrs);

        if (! empty($enc['periodicidad'])) {
            $g = self::nodo($doc, $raiz, 'InformacionGlobal', ['Periodicidad' => $enc['periodicidad'], 'Meses' => $enc['meses'], 'Año' => (string) $enc['anio']]);
        }
        self::nodo($doc, $raiz, 'Emisor', ['Rfc' => $empresa->rfc, 'Nombre' => mb_strtoupper($empresa->razon_social), 'RegimenFiscal' => $empresa->regimen_fiscal]);
        self::nodo($doc, $raiz, 'Receptor', ['Rfc' => $enc['receptor_rfc'], 'Nombre' => mb_strtoupper($enc['receptor_nombre']), 'DomicilioFiscalReceptor' => $enc['receptor_cp'],
            'RegimenFiscalReceptor' => $enc['receptor_regimen'], 'UsoCFDI' => $enc['uso_cfdi']]);

        $nodoConceptos = self::nodo($doc, $raiz, 'Conceptos');
        $traslados = [];
        $retenciones = [];
        foreach ($conceptos as $c) {
            $base = round($c['importe'] - $c['descuento'], 2);
            $nc = self::nodo($doc, $nodoConceptos, 'Concepto', [
                'ClaveProdServ' => $c['clave_prod_serv'], 'NoIdentificacion' => $c['no_identificacion'] ?? null, 'Cantidad' => rtrim(rtrim($f($c['cantidad'], 3), '0'), '.'),
                'ClaveUnidad' => $c['clave_unidad'], 'Unidad' => $c['unidad'] ?? null, 'Descripcion' => $c['descripcion'], 'ValorUnitario' => $f($c['valor_unitario'], 6),
                'Importe' => $f($c['importe']), 'Descuento' => $c['descuento'] > 0 ? $f($c['descuento']) : null, 'ObjetoImp' => $c['objeto_imp'],
            ]);
            if ($c['objeto_imp'] !== '02') {
                continue;
            }
            $imp = self::nodo($doc, $nc, 'Impuestos');
            $tr = self::nodo($doc, $imp, 'Traslados');
            if ($c['iva'] === 'exento') {
                self::nodo($doc, $tr, 'Traslado', ['Base' => $f($base), 'Impuesto' => '002', 'TipoFactor' => 'Exento']);
                $k = '002|Exento|';
            } else {
                $tasa = $f($c['iva'], 6);
                self::nodo($doc, $tr, 'Traslado', ['Base' => $f($base), 'Impuesto' => '002', 'TipoFactor' => 'Tasa', 'TasaOCuota' => $tasa, 'Importe' => $f($c['iva_importe'])]);
                $k = "002|Tasa|{$tasa}";
            }
            $traslados[$k] = ['base' => ($traslados[$k]['base'] ?? 0) + $base, 'importe' => ($traslados[$k]['importe'] ?? 0) + $c['iva_importe']];
            if ($c['ret_isr'] > 0 || $c['ret_iva'] > 0) {
                $rt = self::nodo($doc, $imp, 'Retenciones');
                foreach (['001' => ['ret_isr_tasa', 'ret_isr'], '002' => ['ret_iva_tasa', 'ret_iva']] as $impuesto => [$tasaK, $impK]) {
                    if ($c[$impK] > 0) {
                        self::nodo($doc, $rt, 'Retencion', ['Base' => $f($base), 'Impuesto' => $impuesto, 'TipoFactor' => 'Tasa', 'TasaOCuota' => $f($c[$tasaK], 6), 'Importe' => $f($c[$impK])]);
                        $retenciones[$impuesto] = ($retenciones[$impuesto] ?? 0) + $c[$impK];
                    }
                }
            }
        }

        if ($traslados || $retenciones) {
            $totalTras = collect($traslados)->filter(fn ($v, $k) => ! str_contains($k, 'Exento'))->sum('importe');
            $soloExento = $traslados && collect($traslados)->keys()->every(fn ($k) => str_contains($k, 'Exento'));
            $imp = self::nodo($doc, $raiz, 'Impuestos', [
                'TotalImpuestosRetenidos' => $retenciones ? $f(array_sum($retenciones)) : null,
                'TotalImpuestosTrasladados' => $traslados && ! $soloExento ? $f($totalTras) : null,
            ]);
            if ($retenciones) {
                $rt = self::nodo($doc, $imp, 'Retenciones');
                ksort($retenciones);
                foreach ($retenciones as $impuesto => $v) {
                    self::nodo($doc, $rt, 'Retencion', ['Impuesto' => $impuesto, 'Importe' => $f($v)]);
                }
            }
            if ($traslados) {
                $tr = self::nodo($doc, $imp, 'Traslados');
                foreach ($traslados as $k => $v) {
                    [$impuesto, $factor, $tasa] = explode('|', $k);
                    self::nodo($doc, $tr, 'Traslado', $factor === 'Exento'
                        ? ['Base' => $f($v['base']), 'Impuesto' => $impuesto, 'TipoFactor' => 'Exento']
                        : ['Base' => $f($v['base']), 'Impuesto' => $impuesto, 'TipoFactor' => 'Tasa', 'TasaOCuota' => $tasa, 'Importe' => $f($v['importe'])]);
                }
            }
        }

        return $doc->saveXML();
    }

    private static function nodo(DOMDocument $doc, DOMElement $padre, string $nombre, array $attrs = []): DOMElement
    {
        $n = $doc->createElementNS(self::NS, "cfdi:{$nombre}");
        self::atributos($n, $attrs);
        $padre->appendChild($n);

        return $n;
    }

    private static function atributos(DOMElement $n, array $attrs): void
    {
        foreach ($attrs as $k => $v) {
            if ($v !== null && $v !== '' || in_array($k, ['Sello', 'NoCertificado', 'Certificado'], true)) {
                $n->setAttribute($k, (string) $v);
            }
        }
    }
}
