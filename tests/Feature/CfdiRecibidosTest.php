<?php

namespace Tests\Feature;

use App\Models\CfdiRecibido;
use App\Models\ConceptoPrefactura;
use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\User;
use App\Support\LectorCfdi;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DatosPruebaSeeder;
use Database\Seeders\RecibidosIluminadoraSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CfdiRecibidosTest extends TestCase
{
    use RefreshDatabase;

    private const PPD = 'AAAAAAAA-1111-4111-8111-000000000001';

    private Empresa $kemper;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
        $this->kemper = Empresa::where('nombre_corto', 'Kemper')->firstOrFail();
    }

    private function usuario(string $email): User
    {
        $u = User::where('email', $email)->firstOrFail();
        $u->forceFill(['empresa_activa_id' => $this->kemper->id])->save();

        return $u->fresh();
    }

    /** CFDI 4.0 de ejemplo (timbrado) con los atributos indicados. */
    public static function xml(array $o = []): string
    {
        $o += ['uuid' => self::PPD, 'tipo' => 'I', 'serie' => 'F', 'folio' => '1001', 'fecha' => '2026-12-05T10:30:00', 'emisor' => 'PRO010101AB1', 'receptor' => 'EKU9003173C9',
            'metodo' => 'PPD', 'forma' => '99', 'subtotal' => '1000.00', 'total' => '1046.67', 'conceptos' => null, 'complemento' => '', 'relacion' => ''];
        $conceptos = $o['conceptos'] ?? '<cfdi:Concepto ClaveProdServ="72101500" Cantidad="1" ClaveUnidad="E48" Descripcion="Mantenimiento de aulas" ValorUnitario="1000.00" Importe="1000.00" ObjetoImp="02">'
            .'<cfdi:Impuestos><cfdi:Traslados><cfdi:Traslado Base="1000.00" Impuesto="002" TipoFactor="Tasa" TasaOCuota="0.160000" Importe="160.00"/></cfdi:Traslados>'
            .'<cfdi:Retenciones><cfdi:Retencion Base="1000.00" Impuesto="001" TipoFactor="Tasa" TasaOCuota="0.100000" Importe="100.00"/>'
            .'<cfdi:Retencion Base="1000.00" Impuesto="002" TipoFactor="Tasa" TasaOCuota="0.013333" Importe="13.33"/></cfdi:Retenciones></cfdi:Impuestos></cfdi:Concepto>';
        $metodo = $o['metodo'] ? "MetodoPago=\"{$o['metodo']}\" FormaPago=\"{$o['forma']}\"" : '';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" xmlns:pago20="http://www.sat.gob.mx/Pagos20" '
            ."Version=\"4.0\" Serie=\"{$o['serie']}\" Folio=\"{$o['folio']}\" Fecha=\"{$o['fecha']}\" {$metodo} SubTotal=\"{$o['subtotal']}\" Moneda=\"MXN\" Total=\"{$o['total']}\" "
            ."TipoDeComprobante=\"{$o['tipo']}\" Exportacion=\"01\" LugarExpedicion=\"62000\">"
            .$o['relacion']
            ."<cfdi:Emisor Rfc=\"{$o['emisor']}\" Nombre=\"PROVEEDORA DE SERVICIOS\" RegimenFiscal=\"612\"/>"
            ."<cfdi:Receptor Rfc=\"{$o['receptor']}\" Nombre=\"ESCUELA KEMPER URGATE\" DomicilioFiscalReceptor=\"62000\" RegimenFiscalReceptor=\"601\" UsoCFDI=\"G03\"/>"
            ."<cfdi:Conceptos>{$conceptos}</cfdi:Conceptos>"
            ."<cfdi:Complemento>{$o['complemento']}<tfd:TimbreFiscalDigital Version=\"1.1\" UUID=\"{$o['uuid']}\" FechaTimbrado=\"2026-12-05T10:31:00\" RfcProvCertif=\"SAT970701NN3\" SelloCFD=\"x\" NoCertificadoSAT=\"1\" SelloSAT=\"x\"/></cfdi:Complemento>"
            .'</cfdi:Comprobante>';
    }

    private static function pago(string $uuid, string $monto, int $parc, string $saldo): string
    {
        return self::xml(['uuid' => $uuid, 'tipo' => 'P', 'serie' => 'P', 'folio' => (string) $parc, 'metodo' => null, 'subtotal' => '0', 'total' => '0',
            'conceptos' => '<cfdi:Concepto ClaveProdServ="84111506" Cantidad="1" ClaveUnidad="ACT" Descripcion="Pago" ValorUnitario="0" Importe="0" ObjetoImp="01"/>',
            'complemento' => "<pago20:Pagos Version=\"2.0\"><pago20:Totales MontoTotalPagos=\"{$monto}\"/><pago20:Pago FechaPago=\"2026-12-20T12:00:00\" FormaDePagoP=\"03\" MonedaP=\"MXN\" Monto=\"{$monto}\">"
                .'<pago20:DoctoRelacionado IdDocumento="'.strtolower(self::PPD)."\" Serie=\"F\" Folio=\"1001\" MonedaDR=\"MXN\" NumParcialidad=\"{$parc}\" ImpSaldoAnt=\"1046.67\" ImpPagado=\"{$monto}\" ImpSaldoInsoluto=\"{$saldo}\" ObjetoImpDR=\"01\"/>"
                .'</pago20:Pago></pago20:Pagos>']);
    }

    private function archivo(string $nombre, string $contenido): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'cfdi');
        file_put_contents($ruta, $contenido);

        return new UploadedFile($ruta, $nombre, null, null, true);
    }

    private function zip(array $archivos): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'zip');
        $z = new \ZipArchive;
        $z->open($ruta, \ZipArchive::OVERWRITE);
        foreach ($archivos as $n => $c) {
            $z->addFromString($n, $c);
        }
        $z->close();

        return new UploadedFile($ruta, 'descarga_sat.zip', 'application/zip', null, true);
    }

    public function test_lector_obtiene_timbre_impuestos_y_complemento_de_pago(): void
    {
        $d = LectorCfdi::leer("\xEF\xBB\xBF".self::xml());
        $this->assertSame(self::PPD, $d['uuid']);
        $this->assertSame('I', $d['tipo']);
        $this->assertSame('PRO010101AB1', $d['emisor_rfc']);
        $this->assertSame(160.0, $d['iva_16']);
        $this->assertSame(100.0, $d['ret_isr']);
        $this->assertSame(13.33, $d['ret_iva']);
        $this->assertSame(1046.67, $d['total']);
        $this->assertSame('16', $d['conceptos'][0]['iva']);

        $p = LectorCfdi::leer(self::pago('BBBBBBBB-1111-4111-8111-000000000002', '500.00', 1, '546.67'));
        $this->assertSame('P', $p['tipo']);
        $this->assertSame(self::PPD, $p['pagos'][0]['documentos'][0]['uuid']);
        $this->assertSame(500.0, $p['pagos'][0]['documentos'][0]['pagado']);

        foreach (['hola' => 'No es un archivo XML', '<a/>' => 'no tiene el nodo Comprobante', str_replace('UUID="'.self::PPD.'"', '', self::xml()) => 'no está timbrado'] as $xml => $msj) {
            try {
                LectorCfdi::leer($xml);
                $this->fail('Debió rechazar el XML');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString($msj, $e->getMessage());
            }
        }
    }

    public function test_carga_con_vista_previa_zip_duplicados_y_omitidos(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $egreso = self::xml(['uuid' => 'CCCCCCCC-1111-4111-8111-000000000003', 'tipo' => 'E', 'folio' => 'NC1', 'metodo' => 'PUE', 'forma' => '03', 'subtotal' => '100.00', 'total' => '116.00',
            'conceptos' => '<cfdi:Concepto ClaveProdServ="84111506" Cantidad="1" ClaveUnidad="ACT" Descripcion="Bonificación" ValorUnitario="100" Importe="100" ObjetoImp="02"><cfdi:Impuestos><cfdi:Traslados><cfdi:Traslado Base="100" Impuesto="002" TipoFactor="Tasa" TasaOCuota="0.160000" Importe="16.00"/></cfdi:Traslados></cfdi:Impuestos></cfdi:Concepto>',
            'relacion' => '<cfdi:CfdiRelacionados TipoRelacion="01"><cfdi:CfdiRelacionado UUID="'.self::PPD.'"/></cfdi:CfdiRelacionados>']);
        $ajeno = self::xml(['uuid' => 'DDDDDDDD-1111-4111-8111-000000000004', 'receptor' => 'AAA010101AAA']);
        $emitido = self::xml(['uuid' => 'EEEEEEEE-1111-4111-8111-000000000005', 'emisor' => 'EKU9003173C9', 'receptor' => 'AAA010101AAA']);
        $xenon = self::xml(['uuid' => 'FFFFFFFF-1111-4111-8111-000000000006', 'receptor' => 'XIA190128J61']);

        $r = $this->actingAs($super)->post('/recibidos/previsualizar', ['archivos' => [
            $this->archivo('factura.xml', self::xml()),
            $this->zip(['a/nc.xml' => $egreso, 'ajeno.xml' => $ajeno, 'emitido.xml' => $emitido, 'xenon.xml' => $xenon, 'repetido.xml' => self::xml(), 'leeme.txt' => 'x', 'roto.xml' => '<cfdi:Comprobante']),
        ]], ['Accept' => 'application/json'])->assertOk();
        $this->assertEquals(['leidos' => 7, 'nuevos' => 3, 'duplicados' => 1, 'omitidos' => 2, 'errores' => 1, 'total' => 1977.34], $r->json('resumen'));
        $filas = collect($r->json('filas'))->keyBy('archivo');
        $this->assertStringContainsString('Xenon', $filas['xenon.xml']['mensaje']);
        $this->assertStringContainsString('emitido', $filas['emitido.xml']['mensaje']);
        $this->assertStringContainsString('dañado', $filas['roto.xml']['mensaje']);
        $this->assertSame(0, CfdiRecibido::count());

        $this->actingAs($super)->post('/recibidos/importar', ['token' => $r->json('token')])->assertSessionHas('success');
        $this->assertSame(2, CfdiRecibido::where('empresa_id', $this->kemper->id)->count());
        $this->assertSame(1, CfdiRecibido::where('empresa_id', Empresa::where('nombre_corto', 'Xenon')->value('id'))->count());
        $ppd = CfdiRecibido::where('uuid', self::PPD)->firstOrFail();
        Storage::disk('local')->assertExists($ppd->archivo);
        $this->assertSame(2, DB::table('cargas_recibidos')->count());
        // El token ya se usó y los XML ya registrados se reportan como duplicados
        $this->actingAs($super)->post('/recibidos/importar', ['token' => $r->json('token')])->assertSessionHasErrors('token');
        $r2 = $this->actingAs($super)->post('/recibidos/previsualizar', ['archivos' => [$this->archivo('factura.xml', self::xml())]], ['Accept' => 'application/json']);
        $this->assertSame(1, $r2->json('resumen.duplicados'));
    }

    public function test_carga_acumulativa_conserva_clasificacion_restaura_y_se_puede_deshacer(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $cargar = function (array $xmls) use ($super) {
            $token = $this->actingAs($super)->post('/recibidos/previsualizar', ['archivos' => collect($xmls)->map(fn ($x, $i) => $this->archivo("c{$i}.xml", $x))->values()->all()],
                ['Accept' => 'application/json'])->json('token');

            return $this->actingAs($super)->post('/recibidos/importar', ['token' => $token]);
        };
        $a = self::xml();
        $b = self::xml(['uuid' => 'BBBBBBBB-2222-4222-8222-000000000002', 'folio' => '1002', 'fecha' => '2026-11-10T09:00:00']);
        $c = self::xml(['uuid' => 'CCCCCCCC-2222-4222-8222-000000000003', 'folio' => '1003']);

        // 1ª carga: abre el periodo más reciente y marca la carga para resaltarla
        $cargar([$a])->assertRedirect('/recibidos?periodo=2026-12')->assertSessionHas('carga_recibidos');
        $primero = CfdiRecibido::where('uuid', self::PPD)->firstOrFail();
        $primero->update(['observaciones' => 'Ya revisado', 'marcador_id' => null]);

        // 2ª carga con lo mismo y más: solo agrega lo que falta y no toca lo ya registrado
        $cargar([$a, $b, $c])->assertSessionHas('success');
        $this->assertSame(3, CfdiRecibido::count());
        $this->assertSame('Ya revisado', $primero->fresh()->observaciones);
        $segunda = DB::table('cargas_recibidos')->orderByDesc('id')->first();
        $this->assertSame([2, 1, '2026-12,2026-11'], [(int) $segunda->nuevos, (int) $segunda->duplicados, $segunda->periodos]);
        $this->assertSame($primero->carga_recibido_id, $primero->fresh()->carga_recibido_id);

        // La 1ª carga no se puede deshacer porque su CFDI ya tiene observaciones; la 2ª sí
        $this->actingAs($super)->delete("/recibidos/cargas/{$primero->carga_recibido_id}")->assertSessionHas('error');
        $this->actingAs($super)->delete("/recibidos/cargas/{$segunda->id}")->assertSessionHas('success');
        $this->assertSame(1, CfdiRecibido::count());
        $this->assertNotNull(DB::table('cargas_recibidos')->where('id', $segunda->id)->value('deshecha_at'));
        $this->actingAs($super)->getJson('/recibidos/cargas')->assertJsonPath('cargas.0.vigentes', 0)->assertJsonPath('cargas.1.vigentes', 1);

        // Un CFDI quitado vuelve con su clasificación al cargarlo otra vez
        $marcador = DB::table('marcadores')->insertGetId(['nombre' => 'Papelería', 'color' => '#2563eb', 'created_at' => now(), 'updated_at' => now()]);
        $primero->update(['marcador_id' => $marcador]);
        $this->actingAs($super)->delete("/recibidos/{$primero->id}");
        $vista = $this->actingAs($super)->post('/recibidos/previsualizar', ['archivos' => [$this->archivo('a.xml', $a)]], ['Accept' => 'application/json']);
        $this->assertSame('nuevo', $vista->json('filas.0.situacion'));
        $this->assertStringContainsString('Se había quitado', $vista->json('filas.0.mensaje'));
        $this->actingAs($super)->post('/recibidos/importar', ['token' => $vista->json('token')]);
        $this->assertSame($marcador, (int) $primero->fresh()->marcador_id);
        $this->assertSame(1, (int) DB::table('cargas_recibidos')->orderByDesc('id')->value('restaurados'));

        // El capturista no deshace cargas
        $this->actingAs($this->usuario('capturista@sifac.mx'))->delete("/recibidos/cargas/{$segunda->id}")->assertForbidden();
    }

    public function test_datos_de_prueba_de_iluminadora(): void
    {
        $this->seed(RecibidosIluminadoraSeeder::class);
        $this->seed(RecibidosIluminadoraSeeder::class); // otra vez: no duplica
        $ilu = Empresa::where('nombre_corto', 'Iluminadora')->firstOrFail();
        $this->assertSame(18, CfdiRecibido::where('empresa_id', $ilu->id)->count());
        $cargas = DB::table('cargas_recibidos')->orderBy('id')->get();
        $this->assertSame([11, 7, 0, 0], $cargas->pluck('nuevos')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(6, (int) $cargas[1]->duplicados);

        $super = User::where('email', 'super@sifac.mx')->firstOrFail();
        $super->forceFill(['empresa_activa_id' => $ilu->id])->save();
        $ppd = CfdiRecibido::where('folio', '1188')->firstOrFail();
        $this->assertSame(57837.6, $ppd->total);
        $this->actingAs($super->fresh())->getJson("/recibidos/{$ppd->id}")->assertJsonPath('pago_estado', 'Pagada')->assertJsonCount(2, 'complementos');
        $renta = CfdiRecibido::where('folio', '325')->firstOrFail();
        $this->assertSame([2880.0, 1800.0, 1920.01, 17159.99], [$renta->iva_16, $renta->ret_isr, $renta->ret_iva, $renta->total]);
        $this->actingAs($super->fresh())->get('/recibidos?periodo=2026-12')->assertInertia(fn ($p) => $p->has('cfdis', 7));
    }

    public function test_datos_de_prueba_de_todos_los_modulos(): void
    {
        $this->seed(DatosPruebaSeeder::class);
        $conteo = fn () => collect(['clientes', 'articulos', 'notas_venta', 'conceptos_nota', 'prefacturas', 'conceptos_prefactura', 'movimientos_bancarios', 'cfdi_recibidos', 'cargas_recibidos'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all();
        $primera = $conteo();
        foreach (['articulos', 'notas_venta', 'prefacturas', 'movimientos_bancarios', 'cfdi_recibidos'] as $t) {
            $this->assertSame(3, DB::table($t)->distinct()->count('empresa_id'), "{$t} en las tres empresas");
        }
        $this->seed(DatosPruebaSeeder::class); // otra vez: no duplica nada
        $this->assertSame($primera, $conteo());

        // Coherencia: folios consecutivos, prefacturas con notas, totales y cancelada
        $this->assertSame(1, NotaVenta::where('folio', 'A-00001')->where('empresa_id', $this->kemper->id)->count());
        $this->assertTrue(NotaVenta::where('estado', 'cancelada')->exists());
        $this->assertTrue(ConceptoPrefactura::whereNotNull('nota_venta_id')->exists());
        foreach (Prefactura::with('conceptos')->get() as $p) {
            $this->assertEqualsWithDelta($p->conceptos->sum('importe') - $p->conceptos->sum('descuento'), $p->subtotal - $p->descuento, 0.02, $p->folio);
        }
        // Las pantallas abren con los datos
        $super = User::where('email', 'super@sifac.mx')->firstOrFail();
        $super->forceFill(['empresa_activa_id' => $this->kemper->id])->save();
        foreach (['/notas', '/prefacturas', '/articulos', '/clientes', '/conciliacion', '/recibidos?periodo=2026-12'] as $url) {
            $this->actingAs($super->fresh())->get($url)->assertOk();
        }
    }

    public function test_pagos_ppd_detalle_clasificacion_y_permisos(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $subir = fn (array $xmls) => $this->actingAs($super)->post('/recibidos/importar', ['token' => $this->actingAs($super)->post('/recibidos/previsualizar',
            ['archivos' => collect($xmls)->map(fn ($x, $i) => $this->archivo("c{$i}.xml", $x))->values()->all()], ['Accept' => 'application/json'])->json('token')]);
        $subir([self::xml(), self::pago('BBBBBBBB-1111-4111-8111-000000000002', '500.00', 1, '546.67')]);

        $this->actingAs($super)->get('/recibidos?periodo=2026-12')->assertInertia(fn ($p) => $p->component('Recibidos/Index')->has('cfdis', 2)
            ->where('cfdis', fn ($c) => collect($c)->firstWhere('uuid', self::PPD)['pago_estado'] === 'Pago parcial' && collect($c)->firstWhere('uuid', self::PPD)['saldo'] == 546.67));

        $ppd = CfdiRecibido::where('uuid', self::PPD)->firstOrFail();
        $this->actingAs($super)->getJson("/recibidos/{$ppd->id}")->assertOk()->assertJsonPath('complementos.0.pagado', 500)->assertJsonPath('ret_isr', 100);

        $subir([self::pago('BBBBBBBB-1111-4111-8111-000000000007', '546.67', 2, '0')]);
        $this->actingAs($super)->getJson("/recibidos/{$ppd->id}")->assertJsonPath('pago_estado', 'Pagada')->assertJsonPath('saldo', 0);

        $marcador = DB::table('marcadores')->insertGetId(['nombre' => 'Mantenimiento', 'color' => '#16a34a', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($super)->putJson("/recibidos/{$ppd->id}", ['marcador_id' => $marcador, 'observaciones' => ' Aulas planta baja '])->assertOk()->assertJsonPath('marcador.nombre', 'Mantenimiento');
        $this->assertSame('Aulas planta baja', $ppd->fresh()->observaciones);
        $this->assertSame(1, DB::table('sys_logs')->where('tabla', 'cfdi_recibidos')->where('registro_id', $ppd->id)->count());

        $this->actingAs($super)->get("/recibidos/{$ppd->id}/xml")->assertOk()->assertDownload();
        $this->actingAs($super)->get("/recibidos/{$ppd->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($super)->get('/recibidos/exportar?periodo=2026-12')->assertOk()->assertDownload();

        // El capturista no tiene el permiso «consultar»
        $cap = $this->usuario('capturista@sifac.mx');
        $this->actingAs($cap)->get('/recibidos')->assertForbidden();
        $this->actingAs($cap)->getJson("/recibidos/{$ppd->id}")->assertForbidden();

        $this->actingAs($super)->delete("/recibidos/{$ppd->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($ppd);
    }
}
