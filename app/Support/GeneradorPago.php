<?php

namespace App\Support;

use App\Models\CfdiEmitido;
use App\Models\Empresa;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;

/**
 * XML de un CFDI 4.0 tipo P (recepción de pagos) con el complemento Pagos 2.0.
 * Los impuestos de cada documento se prorratean según la proporción pagada de su total.
 */
class GeneradorPago
{
    public const NS_PAGO = 'http://www.sat.gob.mx/Pagos20';

    /**
     * @param  array  $receptor  rfc, nombre, cp, regimen
     * @param  array  $pago  fecha (Y-m-d H:i:s), forma, monto, num_operacion?
     * @param  list<array{cfdi: CfdiEmitido, parcialidad: int, saldo_anterior: float, pagado: float}>  $docs
     */
    public static function xml(Empresa $empresa, array $receptor, array $pago, array $docs, ?string $serie, string $folio, CarbonInterface $fecha): string
    {
        $f = fn ($n, int $d = 2) => number_format((float) $n, $d, '.', '');
        $doc = new DOMDocument('1.0', 'UTF-8');
        $raiz = $doc->createElementNS(GeneradorCfdi::NS, 'cfdi:Comprobante');
        $doc->appendChild($raiz);
        $raiz->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $raiz->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:pago20', self::NS_PAGO);
        $raiz->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation', GeneradorCfdi::NS.' http://www.sat.gob.mx/sitio_internet/cfd/4/cfdv40.xsd '
            .self::NS_PAGO.' http://www.sat.gob.mx/sitio_internet/cfd/Pagos/Pagos20.xsd');
        self::attrs($raiz, ['Version' => '4.0', 'Serie' => $serie, 'Folio' => $folio, 'Fecha' => $fecha->format('Y-m-d\TH:i:s'), 'Sello' => '', 'NoCertificado' => '', 'Certificado' => '',
            'SubTotal' => '0', 'Moneda' => 'XXX', 'Total' => '0', 'TipoDeComprobante' => 'P', 'Exportacion' => '01', 'LugarExpedicion' => $empresa->codigo_postal]);
        self::nodo($doc, $raiz, GeneradorCfdi::NS, 'cfdi:Emisor', ['Rfc' => $empresa->rfc, 'Nombre' => mb_strtoupper($empresa->razon_social), 'RegimenFiscal' => $empresa->regimen_fiscal]);
        self::nodo($doc, $raiz, GeneradorCfdi::NS, 'cfdi:Receptor', ['Rfc' => $receptor['rfc'], 'Nombre' => mb_strtoupper($receptor['nombre']), 'DomicilioFiscalReceptor' => $receptor['cp'],
            'RegimenFiscalReceptor' => $receptor['regimen'], 'UsoCFDI' => 'CP01']);
        $cs = self::nodo($doc, $raiz, GeneradorCfdi::NS, 'cfdi:Conceptos');
        self::nodo($doc, $cs, GeneradorCfdi::NS, 'cfdi:Concepto', ['ClaveProdServ' => '84111506', 'Cantidad' => '1', 'ClaveUnidad' => 'ACT', 'Descripcion' => 'Pago',
            'ValorUnitario' => '0', 'Importe' => '0', 'ObjetoImp' => '01']);

        $comp = self::nodo($doc, $raiz, GeneradorCfdi::NS, 'cfdi:Complemento');
        $pagos = self::nodo($doc, $comp, self::NS_PAGO, 'pago20:Pagos', ['Version' => '2.0']);
        $totales = self::nodo($doc, $pagos, self::NS_PAGO, 'pago20:Totales');
        $nodoPago = self::nodo($doc, $pagos, self::NS_PAGO, 'pago20:Pago', ['FechaPago' => date('Y-m-d\TH:i:s', strtotime($pago['fecha'])), 'FormaDePagoP' => $pago['forma'],
            'MonedaP' => 'MXN', 'TipoCambioP' => '1', 'Monto' => $f($pago['monto']), 'NumOperacion' => $pago['num_operacion'] ?? null]);

        $trasP = [];
        $retP = [];
        foreach ($docs as $d) {
            $c = $d['cfdi'];
            $factor = $c->total > 0 ? $d['pagado'] / $c->total : 0;
            [$tras, $ret] = self::impuestos($c);
            $dr = self::nodo($doc, $nodoPago, self::NS_PAGO, 'pago20:DoctoRelacionado', ['IdDocumento' => $c->uuid, 'Serie' => $c->serie, 'Folio' => $c->folio, 'MonedaDR' => 'MXN',
                'EquivalenciaDR' => '1', 'NumParcialidad' => (string) $d['parcialidad'], 'ImpSaldoAnt' => $f($d['saldo_anterior']), 'ImpPagado' => $f($d['pagado']),
                'ImpSaldoInsoluto' => $f($d['saldo_anterior'] - $d['pagado']), 'ObjetoImpDR' => $tras || $ret ? '02' : '01']);
            if (! $tras && ! $ret) {
                continue;
            }
            $imp = self::nodo($doc, $dr, self::NS_PAGO, 'pago20:ImpuestosDR');
            if ($ret) {
                $n = self::nodo($doc, $imp, self::NS_PAGO, 'pago20:RetencionesDR');
                foreach ($ret as $impuesto => $r) {
                    $base = round($r['base'] * $factor, 2);
                    $importe = round($r['importe'] * $factor, 2);
                    self::nodo($doc, $n, self::NS_PAGO, 'pago20:RetencionDR', ['BaseDR' => $f($base), 'ImpuestoDR' => $impuesto, 'TipoFactorDR' => 'Tasa',
                        'TasaOCuotaDR' => $f($r['base'] > 0 ? $r['importe'] / $r['base'] : 0, 6), 'ImporteDR' => $f($importe)]);
                    $retP[$impuesto] = ($retP[$impuesto] ?? 0) + $importe;
                }
            }
            if ($tras) {
                $n = self::nodo($doc, $imp, self::NS_PAGO, 'pago20:TrasladosDR');
                foreach ($tras as $k => $t) {
                    $base = round($t['base'] * $factor, 2);
                    $importe = round($t['importe'] * $factor, 2);
                    self::nodo($doc, $n, self::NS_PAGO, 'pago20:TrasladoDR', $k === 'exento'
                        ? ['BaseDR' => $f($base), 'ImpuestoDR' => '002', 'TipoFactorDR' => 'Exento']
                        : ['BaseDR' => $f($base), 'ImpuestoDR' => '002', 'TipoFactorDR' => 'Tasa', 'TasaOCuotaDR' => $k, 'ImporteDR' => $f($importe)]);
                    $trasP[$k] = ['base' => ($trasP[$k]['base'] ?? 0) + $base, 'importe' => ($trasP[$k]['importe'] ?? 0) + $importe];
                }
            }
        }

        if ($trasP || $retP) {
            $imp = self::nodo($doc, $nodoPago, self::NS_PAGO, 'pago20:ImpuestosP');
            if ($retP) {
                $n = self::nodo($doc, $imp, self::NS_PAGO, 'pago20:RetencionesP');
                foreach ($retP as $impuesto => $v) {
                    self::nodo($doc, $n, self::NS_PAGO, 'pago20:RetencionP', ['ImpuestoP' => $impuesto, 'ImporteP' => $f($v)]);
                }
            }
            if ($trasP) {
                $n = self::nodo($doc, $imp, self::NS_PAGO, 'pago20:TrasladosP');
                foreach ($trasP as $k => $t) {
                    self::nodo($doc, $n, self::NS_PAGO, 'pago20:TrasladoP', $k === 'exento'
                        ? ['BaseP' => $f($t['base']), 'ImpuestoP' => '002', 'TipoFactorP' => 'Exento']
                        : ['BaseP' => $f($t['base']), 'ImpuestoP' => '002', 'TipoFactorP' => 'Tasa', 'TasaOCuotaP' => $k, 'ImporteP' => $f($t['importe'])]);
                }
            }
        }
        $tot = ['TotalRetencionesIVA' => $retP['002'] ?? null, 'TotalRetencionesISR' => $retP['001'] ?? null,
            'TotalTrasladosBaseIVA16' => $trasP['0.160000']['base'] ?? null, 'TotalTrasladosImpuestoIVA16' => $trasP['0.160000']['importe'] ?? null,
            'TotalTrasladosBaseIVA8' => $trasP['0.080000']['base'] ?? null, 'TotalTrasladosImpuestoIVA8' => $trasP['0.080000']['importe'] ?? null,
            'TotalTrasladosBaseIVA0' => $trasP['0.000000']['base'] ?? null, 'TotalTrasladosImpuestoIVA0' => isset($trasP['0.000000']) ? 0 : null,
            'TotalTrasladosBaseIVAExento' => $trasP['exento']['base'] ?? null, 'MontoTotalPagos' => $pago['monto']];
        self::attrs($totales, array_map(fn ($v) => $v === null ? null : $f($v), $tot));

        return $doc->saveXML();
    }

    /**
     * Traslados de IVA por tasa y retenciones del CFDI, a partir de sus conceptos.
     *
     * @return array{0: array<string, array{base: float, importe: float}>, 1: array<string, array{base: float, importe: float}>}
     */
    private static function impuestos(CfdiEmitido $c): array
    {
        $tras = [];
        $baseCon = 0;
        foreach ($c->conceptos ?? [] as $k) {
            if (($k['objeto_imp'] ?? null) !== '02' || ($k['iva'] ?? null) === null) {
                continue;
            }
            $base = round(($k['importe'] ?? 0) - ($k['descuento'] ?? 0), 2);
            $baseCon += $base;
            $clave = $k['iva'] === 'exento' ? 'exento' : number_format(((float) $k['iva']) / 100, 6, '.', '');
            $tras[$clave]['base'] = ($tras[$clave]['base'] ?? 0) + $base;
        }
        foreach ($tras as $clave => &$t) {
            $t['importe'] = match ($clave) {
                '0.160000' => (float) $c->iva_16, '0.080000' => (float) $c->iva_8, default => 0.0,
            };
        }
        unset($t);
        $ret = array_filter(['001' => ['base' => $baseCon, 'importe' => (float) $c->ret_isr], '002' => ['base' => $baseCon, 'importe' => (float) $c->ret_iva]], fn ($r) => $r['importe'] > 0);

        return [$tras, $ret];
    }

    private static function nodo(DOMDocument $doc, DOMElement $padre, string $ns, string $nombre, array $attrs = []): DOMElement
    {
        $n = $doc->createElementNS($ns, $nombre);
        self::attrs($n, $attrs);
        $padre->appendChild($n);

        return $n;
    }

    private static function attrs(DOMElement $n, array $attrs): void
    {
        foreach ($attrs as $k => $v) {
            if ($v !== null && $v !== '' || in_array($k, ['Sello', 'NoCertificado', 'Certificado'], true)) {
                $n->setAttribute($k, (string) $v);
            }
        }
    }
}
