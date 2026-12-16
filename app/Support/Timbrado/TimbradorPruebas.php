<?php

namespace App\Support\Timbrado;

use App\Models\Empresa;
use DOMDocument;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Timbrado de pruebas: agrega un TimbreFiscalDigital simulado (UUID aleatorio) para probar todo el flujo sin PAC.
 * El CFDI resultante NO tiene validez fiscal; el PDF y el Registro lo marcan así.
 */
class TimbradorPruebas implements Timbrador
{
    public const SELLO = 'SIN-VALIDEZ-FISCAL-TIMBRADO-DE-PRUEBAS';

    public function timbrar(string $xml, Empresa $empresa): string
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml)) {
            throw new RuntimeException('El XML generado no es válido.');
        }
        $raiz = $doc->documentElement;
        $raiz->setAttribute('Sello', self::SELLO);
        $raiz->setAttribute('NoCertificado', '00000000000000000000');
        $ns = 'http://www.sat.gob.mx/cfd/4';
        // Si el CFDI ya trae complemento (p. ej. Pagos 2.0), el timbre va en el mismo nodo
        $comp = null;
        foreach ($raiz->childNodes as $n) {
            if ($n instanceof \DOMElement && $n->localName === 'Complemento') {
                $comp = $n;
            }
        }
        if (! $comp) {
            $comp = $doc->createElementNS($ns, 'cfdi:Complemento');
            $raiz->appendChild($comp);
        }
        $tfd = $doc->createElementNS('http://www.sat.gob.mx/TimbreFiscalDigital', 'tfd:TimbreFiscalDigital');
        $tfd->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:schemaLocation',
            'http://www.sat.gob.mx/TimbreFiscalDigital http://www.sat.gob.mx/sitio_internet/cfd/TimbreFiscalDigital/TimbreFiscalDigitalv11.xsd');
        foreach (['Version' => '1.1', 'UUID' => mb_strtoupper((string) Str::uuid()), 'FechaTimbrado' => now()->format('Y-m-d\TH:i:s'), 'RfcProvCertif' => 'SAT970701NN3',
            'SelloCFD' => self::SELLO, 'NoCertificadoSAT' => '00000000000000000000', 'SelloSAT' => self::SELLO] as $k => $v) {
            $tfd->setAttribute($k, $v);
        }
        $comp->appendChild($tfd);

        return $doc->saveXML();
    }

    public function esPrueba(): bool
    {
        return true;
    }
}
