<?php

namespace Database\Seeders;

use App\Models\CfdiRecibido;
use App\Models\Empresa;
use App\Models\SysLog;
use App\Models\User;
use App\Support\LectorCfdi;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Datos de prueba de CFDI recibidos para Iluminadora (proveedores ficticios).
 * Se registran en dos cargas acumulativas, como si se hubiera subido la descarga del SAT dos veces:
 * la 2ª repite parte de la 1ª y solo agrega lo que falta. Se puede correr de nuevo: no duplica.
 *   php artisan db:seed --class=RecibidosIluminadoraSeeder
 */
class RecibidosIluminadoraSeeder extends Seeder
{
    public const PROVEEDORES = [
        'luz' => ['LEM980512KT3', 'LUMINARIAS Y ENERGIA DEL CENTRO', '601'],
        'cable' => ['CEM071120QX8', 'CABLES ELECTRICOS DE MORELOS', '601'],
        'papel' => ['PAO110303HN5', 'PAPELERIA Y OFICINA CUAUHNAHUAC', '601'],
        'flete' => ['TRA150918PL2', 'TRANSPORTES RAPIDOS DEL SUR', '601'],
        'renta' => ['GOPM800415TZ9', 'MARTHA GONZALEZ PEREZ', '606'],
        'conta' => ['ROLA770921BC4', 'ALEJANDRO ROMERO LUNA', '612'],
        'net' => ['TEL990101RS7', 'TELECOMUNICACIONES INTEGRALES', '601'],
        'banco' => ['BFI930714GU1', 'BANCO FICTICIO DEL VALLE', '601'],
        'import' => ['XEXX010101000', 'SHENZHEN BRIGHT LED CO LTD', ''],
    ];

    public function run(): void
    {
        $empresa = Empresa::where('rfc', 'IIA040805DZ4')->firstOrFail();

        // [clave, proveedor, tipo, folio, fecha, método, forma, moneda, conceptos [desc, clave SAT, cant, unidad, precio, iva, ret ISR, ret IVA], extra]
        $octNov = [
            ['01', 'luz', 'I', 'A-4501', '2026-10-03 11:20', 'PUE', '03', 'MXN', [['Lámpara LED industrial 150 W', '39111500', 24, 'H87', 1850, .16], ['Balastro electrónico', '39121000', 12, 'H87', 320, .16]]],
            ['02', 'cable', 'I', 'F-1188', '2026-10-08 09:05', 'PPD', '99', 'MXN', [['Cable THW calibre 12 (rollo 100 m)', '26121600', 30, 'XRO', 1490, .16], ['Tubo conduit 3/4"', '39131700', 80, 'H87', 64.5, .16]]],
            ['03', 'renta', 'I', '312', '2026-10-01 08:00', 'PUE', '03', 'MXN', [['Arrendamiento de bodega octubre', '80131500', 1, 'E48', 18000, .16, .10, .106667]]],
            ['04', 'conta', 'I', 'H-77', '2026-10-31 18:00', 'PUE', '03', 'MXN', [['Honorarios contables octubre', '84111500', 1, 'E48', 6500, .16, .10, .106667]]],
            ['05', 'papel', 'I', 'PO-9921', '2026-10-15 13:40', 'PUE', '04', 'MXN', [['Hojas bond carta (caja)', '14111500', 6, 'H87', 545, .16], ['Tóner láser', '44103100', 2, 'H87', 1290, .16], ['Libros contables', '14111800', 3, 'H87', 180, 0.0]]],
            ['06', 'flete', 'I', 'T-3020', '2026-11-04 16:10', 'PUE', '03', 'MXN', [['Flete Cuernavaca–Querétaro', '78101800', 1, 'E48', 7200, .16, 0, .04]]],
            ['07', 'net', 'I', 'TI-55012', '2026-11-01 07:00', 'PUE', '03', 'MXN', [['Servicio de internet empresarial noviembre', '81161700', 1, 'E48', 1724.14, .16]]],
            ['08', 'renta', 'I', '318', '2026-11-01 08:00', 'PUE', '03', 'MXN', [['Arrendamiento de bodega noviembre', '80131500', 1, 'E48', 18000, .16, .10, .106667]]],
            ['09', 'luz', 'I', 'A-4630', '2026-11-12 10:00', 'PPD', '99', 'MXN', [['Panel LED 60x60 40 W', '39111500', 60, 'H87', 690, .16], ['Reflector LED 200 W', '39111600', 10, 'H87', 2350, .16]]],
            ['10', 'cable', 'P', 'P-201', '2026-11-20 12:00', null, null, 'XXX', [], ['pagos' => [['02', 1, 'tot' => 57837.60, 'pago' => 30000]]]],
            ['11', 'banco', 'I', 'CB-112026', '2026-11-30 23:00', 'PUE', '03', 'MXN', [['Comisión por manejo de cuenta', '84121500', 1, 'E48', 350, .16], ['Comisión por transferencias SPEI', '84121500', 18, 'E48', 7.5, .16]]],
        ];
        $dic = [
            ...array_slice($octNov, 5), // la descarga de diciembre repite noviembre: no se duplica
            ['12', 'luz', 'E', 'NC-311', '2026-12-02 09:30', 'PUE', '15', 'MXN', [['Bonificación por lámparas defectuosas', '84111506', 1, 'ACT', 3700, .16]], ['rel' => ['01', '01']]],
            ['13', 'cable', 'P', 'P-245', '2026-12-10 12:00', null, null, 'XXX', [], ['pagos' => [['02', 2, 'tot' => 57837.60, 'pago' => 27837.60, 'ant' => 27837.60]]]],
            ['14', 'renta', 'I', '325', '2026-12-01 08:00', 'PUE', '03', 'MXN', [['Arrendamiento de bodega diciembre', '80131500', 1, 'E48', 18000, .16, .10, .106667]]],
            ['15', 'import', 'I', 'INV-2026-884', '2026-12-05 03:00', 'PUE', '03', 'USD', [['LED strip 5050 RGB 5 m', '39111500', 400, 'H87', 6.75, null], ['LED driver 24 V', '39121000', 120, 'H87', 11.2, null]], ['tc' => 17.85]],
            ['16', 'net', 'I', 'TI-58840', '2026-12-01 07:00', 'PUE', '03', 'MXN', [['Servicio de internet empresarial diciembre', '81161700', 1, 'E48', 1724.14, .16]]],
            ['17', 'papel', 'I', 'PO-10233', '2026-12-09 17:25', 'PUE', '01', 'MXN', [['Folders y carpetas', '44122000', 50, 'H87', 18.5, .16], ['Agenda 2027', '14111800', 4, 'H87', 240, 0.0]]],
            ['18', 'flete', 'I', 'T-3155', '2026-12-11 08:45', 'PPD', '99', 'MXN', [['Flete Cuernavaca–Monterrey', '78101800', 1, 'E48', 14800, .16, 0, .04], ['Maniobras de carga', '78141500', 1, 'E48', 1500, .16, 0, .04]]],
        ];

        $this->cargar($empresa, [['descarga_sat_oct_nov_2026.zip', $octNov], ['descarga_sat_dic_2026.zip', $dic]]);
    }

    private int $empresaId = 3;

    /** Prefijo de los UUID de prueba (los CFDI emitidos de prueba usan otro). */
    public string $prefijo = '11111111';

    public function paraEmpresa(Empresa $empresa): static
    {
        $this->empresaId = (int) $empresa->id;

        return $this;
    }

    /**
     * Registra los CFDI como cargas acumulativas de la empresa (para reutilizarlo con otras empresas).
     *
     * @param  list<array{0: string, 1: list<array>}>  $cargas  [nombre del archivo, CFDI]
     */
    public function cargar(Empresa $empresa, array $cargas): void
    {
        $this->empresaId = (int) $empresa->id;
        $usuario = User::where('rol', 'super')->value('id');
        $disco = Storage::disk('local');
        foreach ($cargas as [$archivo, $lista]) {
            $carga = DB::table('cargas_recibidos')->insertGetId(['empresa_id' => $empresa->id, 'user_id' => $usuario, 'archivos' => $archivo, 'created_at' => now()]);
            $r = ['nuevos' => 0, 'duplicados' => 0, 'periodos' => []];
            foreach ($lista as $c) {
                $xml = $this->xml($empresa, ...$c);
                $d = LectorCfdi::leer($xml);
                if (CfdiRecibido::withTrashed()->where('empresa_id', $empresa->id)->where('uuid', $d['uuid'])->exists()) {
                    $r['duplicados']++;

                    continue;
                }
                $ruta = "recibidos/{$empresa->id}/".substr($d['fecha'], 0, 4)."/{$d['uuid']}.xml";
                $disco->put($ruta, $xml);
                CfdiRecibido::create([...$d, 'empresa_id' => $empresa->id, 'carga_recibido_id' => $carga, 'archivo' => $ruta, 'created_by' => $usuario, 'updated_by' => $usuario]);
                $r['nuevos']++;
                $r['periodos'][substr($d['fecha'], 0, 7)] = true;
            }
            krsort($r['periodos']);
            DB::table('cargas_recibidos')->where('id', $carga)->update(['leidos' => $r['nuevos'] + $r['duplicados'], 'nuevos' => $r['nuevos'], 'duplicados' => $r['duplicados'],
                'periodos' => implode(',', array_keys($r['periodos'])) ?: null]);
            SysLog::registrar('recibidos', $empresa, 'Carga de CFDI recibidos', "{$empresa->nombre_corto} · {$r['nuevos']} nuevo(s), {$r['duplicados']} ya registrado(s) · {$archivo} (datos de prueba)", $usuario);
            $this->command?->info("{$archivo}: {$r['nuevos']} nuevo(s), {$r['duplicados']} ya registrado(s)");
        }
    }

    /** UUID fijo por clave para que el seeder no duplique al correrlo otra vez. */
    public function uuid(string $clave): string
    {
        return mb_strtoupper(sprintf('%s-%04d-4000-8000-%012d', $this->prefijo, $this->empresaId, (int) $clave));
    }

    /**
     * XML timbrado de prueba. Por omisión lo emite el proveedor y lo recibe la empresa; con $extra['emisor'] = [rfc, nombre, régimen]
     * y $extra['receptor'] = [rfc, nombre, CP, régimen, uso] sirve para CFDI emitidos.
     */
    public function xml(Empresa $e, string $clave, string $prov, string $tipo, string $folio, string $fecha, ?string $metodo, ?string $forma, string $moneda, array $conceptos, array $extra = []): string
    {
        [$rfc, $nombre, $regimen] = $extra['emisor'] ?? self::PROVEEDORES[$prov];
        [$recRfc, $recNombre, $recCp, $recRegimen, $recUso] = $extra['receptor'] ?? [$e->rfc, $e->razon_social, $e->codigo_postal, $e->regimen_fiscal, 'G03'];
        $f = fn ($n, $dec = 2) => number_format($n, $dec, '.', '');
        $sub = 0;
        $tras = [];
        $ret = ['001' => 0, '002' => 0];
        $xmlConc = '';
        foreach ($conceptos as $k) {
            [$desc, $cps, $cant, $uni, $precio] = $k;
            $iva = $k[5] ?? null;
            $importe = round($cant * $precio, 2);
            $sub += $importe;
            $imp = '';
            if ($iva !== null) {
                $ivaImp = round($importe * $iva, 2);
                $tasa = $f($iva, 6);
                $tras[$tasa] = ($tras[$tasa] ?? [0, 0]);
                $tras[$tasa][0] += $importe;
                $tras[$tasa][1] += $ivaImp;
                $imp = "<cfdi:Traslados><cfdi:Traslado Base=\"{$f($importe)}\" Impuesto=\"002\" TipoFactor=\"Tasa\" TasaOCuota=\"{$tasa}\" Importe=\"{$f($ivaImp)}\"/></cfdi:Traslados>";
                $rets = '';
                foreach (['001' => $k[6] ?? 0, '002' => $k[7] ?? 0] as $impuesto => $t) {
                    if ($t > 0) {
                        $ri = round($importe * $t, 2);
                        $ret[$impuesto] += $ri;
                        $rets .= "<cfdi:Retencion Base=\"{$f($importe)}\" Impuesto=\"{$impuesto}\" TipoFactor=\"Tasa\" TasaOCuota=\"{$f($t, 6)}\" Importe=\"{$f($ri)}\"/>";
                    }
                }
                $imp = "<cfdi:Impuestos>{$imp}".($rets ? "<cfdi:Retenciones>{$rets}</cfdi:Retenciones>" : '').'</cfdi:Impuestos>';
            }
            $obj = $iva === null ? '01' : '02';
            $xmlConc .= "<cfdi:Concepto ClaveProdServ=\"{$cps}\" Cantidad=\"{$cant}\" ClaveUnidad=\"{$uni}\" Descripcion=\"".e($desc)."\" ValorUnitario=\"{$f($precio, 4)}\" Importe=\"{$f($importe)}\" ObjetoImp=\"{$obj}\">{$imp}</cfdi:Concepto>";
        }
        $totalTras = array_sum(array_column($tras, 1));
        $total = round($sub + $totalTras - $ret['001'] - $ret['002'], 2);
        $complemento = '';
        if ($tipo === 'P') {
            $xmlConc = '<cfdi:Concepto ClaveProdServ="84111506" Cantidad="1" ClaveUnidad="ACT" Descripcion="Pago" ValorUnitario="0" Importe="0" ObjetoImp="01"/>';
            $pagos = '';
            foreach ($extra['pagos'] as $p) {
                [$doc, $parc] = $p;
                $ant = $p['ant'] ?? $p['tot'];
                $pagos .= '<pago20:Pago FechaPago="'.str_replace(' ', 'T', $fecha).":00\" FormaDePagoP=\"03\" MonedaP=\"MXN\" Monto=\"{$f($p['pago'])}\">"
                    .'<pago20:DoctoRelacionado IdDocumento="'.$this->uuid($doc).'" Serie="'.($p['serie'] ?? 'F').'" Folio="'.($p['folio'] ?? '1188')."\" MonedaDR=\"MXN\" NumParcialidad=\"{$parc}\" ImpSaldoAnt=\"{$f($ant)}\" ImpPagado=\"{$f($p['pago'])}\" ImpSaldoInsoluto=\"{$f($ant - $p['pago'])}\" ObjetoImpDR=\"01\"/></pago20:Pago>";
            }
            $complemento = '<pago20:Pagos Version="2.0"><pago20:Totales MontoTotalPagos="'.$f(array_sum(array_column($extra['pagos'], 'pago'))).'"/>'.$pagos.'</pago20:Pagos>';
            $sub = $total = 0;
        }
        $impuestos = '';
        if ($tras || array_sum($ret)) {
            $impuestos = '<cfdi:Impuestos'.(array_sum($ret) ? " TotalImpuestosRetenidos=\"{$f(array_sum($ret))}\"" : '').($tras ? " TotalImpuestosTrasladados=\"{$f($totalTras)}\"" : '').'>';
            if (array_sum($ret)) {
                $impuestos .= '<cfdi:Retenciones>'.collect($ret)->filter()->map(fn ($v, $i) => "<cfdi:Retencion Impuesto=\"{$i}\" Importe=\"{$f($v)}\"/>")->implode('').'</cfdi:Retenciones>';
            }
            if ($tras) {
                $impuestos .= '<cfdi:Traslados>'.collect($tras)->map(fn ($v, $t) => "<cfdi:Traslado Base=\"{$f($v[0])}\" Impuesto=\"002\" TipoFactor=\"Tasa\" TasaOCuota=\"{$t}\" Importe=\"{$f($v[1])}\"/>")->implode('').'</cfdi:Traslados>';
            }
            $impuestos .= '</cfdi:Impuestos>';
        }
        $rel = isset($extra['rel']) ? "<cfdi:CfdiRelacionados TipoRelacion=\"{$extra['rel'][0]}\"><cfdi:CfdiRelacionado UUID=\"".$this->uuid($extra['rel'][1]).'"/></cfdi:CfdiRelacionados>' : '';
        [$serie, $num] = str_contains($folio, '-') ? explode('-', $folio, 2) : [null, $folio];
        $pago = $metodo ? "MetodoPago=\"{$metodo}\" FormaPago=\"{$forma}\" " : '';
        $tc = isset($extra['tc']) ? "TipoCambio=\"{$extra['tc']}\" " : '';
        $uso = $tipo === 'P' ? 'CP01' : $recUso;
        $regEmisor = $regimen ?: '601';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" xmlns:pago20="http://www.sat.gob.mx/Pagos20" '
            .'Version="4.0" '.($serie ? "Serie=\"{$serie}\" " : '')."Folio=\"{$num}\" Fecha=\"".str_replace(' ', 'T', $fecha).":00\" {$pago}SubTotal=\"{$f($sub)}\" Moneda=\"{$moneda}\" {$tc}Total=\"{$f($total)}\" "
            ."TipoDeComprobante=\"{$tipo}\" Exportacion=\"01\" LugarExpedicion=\"62000\">{$rel}"
            .'<cfdi:Emisor Rfc="'.e($rfc).'" Nombre="'.e($nombre)."\" RegimenFiscal=\"{$regEmisor}\"/>"
            .'<cfdi:Receptor Rfc="'.e($recRfc).'" Nombre="'.e($recNombre)."\" DomicilioFiscalReceptor=\"{$recCp}\" RegimenFiscalReceptor=\"{$recRegimen}\" UsoCFDI=\"{$uso}\"/>"
            ."<cfdi:Conceptos>{$xmlConc}</cfdi:Conceptos>{$impuestos}"
            ."<cfdi:Complemento>{$complemento}<tfd:TimbreFiscalDigital Version=\"1.1\" UUID=\"".$this->uuid($clave).'" FechaTimbrado="'.date('Y-m-d\TH:i:s', strtotime($fecha) + 90)
            .'" RfcProvCertif="SAT970701NN3" SelloCFD="PRUEBA" NoCertificadoSAT="00001000000500000000" SelloSAT="PRUEBA"/></cfdi:Complemento>'
            .'</cfdi:Comprobante>';
    }
}
