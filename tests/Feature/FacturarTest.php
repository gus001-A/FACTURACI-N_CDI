<?php

namespace Tests\Feature;

use App\Models\Articulo;
use App\Models\CfdiEmitido;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Giro;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\Serie;
use App\Models\User;
use App\Support\CalculoCfdi;
use App\Support\LectorCfdi;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class FacturarTest extends TestCase
{
    use RefreshDatabase;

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

    private function serie(string $tipo): Serie
    {
        return Serie::where('empresa_id', $this->kemper->id)->where('tipo', $tipo)->firstOrFail();
    }

    private static function concepto(array $o = []): array
    {
        return [...['clave_prod_serv' => '86121700', 'cantidad' => 1, 'clave_unidad' => 'E48', 'descripcion' => 'Colegiatura', 'valor_unitario' => 1000, 'objeto_imp' => '02', 'iva' => '0.16'], ...$o];
    }

    public function test_factura_individual_con_impuestos(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $serie = $this->serie('factura');
        $antes = $serie->folio_siguiente;
        $cliente = Cliente::where('rfc', 'URE180429TM6')->firstOrFail();
        $datos = ['origen' => 'individual', 'serie_id' => $serie->id, 'fecha' => now()->toDateString(), 'cliente_id' => $cliente->id, 'uso_cfdi' => 'G03', 'metodo_pago' => 'PUE', 'forma_pago' => '03', 'moneda' => 'MXN',
            'conceptos' => [self::concepto(), self::concepto(['descripcion' => 'Inscripción', 'iva' => 'exento', 'valor_unitario' => 500, 'no_identificacion' => 'INS']),
                self::concepto(['descripcion' => 'Asesoría', 'clave_prod_serv' => '80101500', 'valor_unitario' => 2000, 'ret_isr_tasa' => '0.100000', 'ret_iva_tasa' => '0.106667'])]];

        // PPD exige forma 99
        $this->actingAs($super)->post('/facturar', [...$datos, 'metodo_pago' => 'PPD'])->assertSessionHasErrors('forma_pago');
        $this->assertSame(0, CfdiEmitido::count());

        $this->actingAs($super)->post('/facturar', $datos)->assertSessionHas('factura');
        $c = CfdiEmitido::sole();
        $this->assertTrue($c->prueba);
        $this->assertSame('individual', $c->origen);
        $this->assertSame($cliente->id, $c->cliente_id);
        $this->assertSame($serie->serie, $c->serie);
        $this->assertSame((string) $antes, $c->folio);
        $this->assertSame($antes + 1, $serie->fresh()->folio_siguiente);
        // 1000 + 500 + 2000 = 3500; IVA 16 % de 1000 + 2000 = 480; ret ISR 200, ret IVA 213.33
        $this->assertEquals([3500, 480, 500, 200, 213.33, 3566.67], [$c->subtotal, $c->iva_16, $c->base_exenta, $c->ret_isr, $c->ret_iva, $c->total]);

        // El XML es CFDI 4.0 válido para el lector, con el timbre de pruebas
        $xml = Storage::disk('local')->get($c->archivo);
        $this->assertStringContainsString('Version="4.0"', $xml);
        $this->assertStringContainsString('TipoFactor="Exento"', $xml);
        $this->assertStringContainsString('TotalImpuestosRetenidos="413.33"', $xml);
        $this->assertSame($c->uuid, LectorCfdi::leer($xml)['uuid']);

        $this->actingAs($super)->get("/facturar/{$c->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($super)->get("/facturar/{$c->id}/xml")->assertOk();
        $this->actingAs($super)->get('/facturar/individual')->assertOk()->assertInertia(fn ($p) => $p->component('Facturar/Individual')->has('series', 2));
    }

    public function test_publico_en_general_con_notas_y_cancelacion(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $giro = Giro::where('empresa_id', $this->kemper->id)->firstOrFail();
        $articulo = Articulo::create(['empresa_id' => $this->kemper->id, 'giro_id' => $giro->id, 'codigo' => 'T1', 'descripcion' => 'Uniforme', 'tipo' => 'producto', 'clave_prod_serv' => '53102700',
            'clave_unidad' => 'H87', 'unidad' => 'Pieza', 'precio' => 100, 'objeto_imp' => '02', 'iva' => '0.16', 'activo' => true]);
        $nota = NotaVenta::create(['empresa_id' => $this->kemper->id, 'giro_id' => $giro->id, 'serie' => $giro->serie, 'numero' => 1, 'folio' => $giro->folio(1), 'fecha' => now()->toDateString(),
            'cliente_nombre' => NotaVenta::PUBLICO, 'forma_pago' => '01', 'condiciones' => 'contado', 'total' => 116, 'pago_recibido' => 116, 'formato' => [], 'estado' => 'vigente']);
        $nota->conceptos()->create(['articulo_id' => $articulo->id, 'orden' => 1, 'cantidad' => 1, 'descripcion' => 'Venta', 'precio' => 116, 'importe' => 116]);

        $this->actingAs($super)->get('/facturar/publico')->assertOk()->assertInertia(fn ($p) => $p->component('Facturar/Publico')->has('notas', 1));

        $datos = ['origen' => 'publico', 'serie_id' => $this->serie('publico')->id, 'fecha' => now()->toDateString(), 'cliente_id' => null, 'uso_cfdi' => 'S01',
            'periodicidad' => '04', 'meses' => now()->format('m'), 'anio' => now()->year, 'metodo_pago' => 'PUE', 'forma_pago' => '01', 'moneda' => 'MXN',
            'conceptos' => [
                self::concepto(['clave_prod_serv' => '01010101', 'clave_unidad' => 'ACT', 'descripcion' => 'Venta', 'no_identificacion' => $nota->folio, 'nota_venta_id' => $nota->id, 'valor_unitario' => 100]),
                self::concepto(['clave_prod_serv' => '01010101', 'clave_unidad' => 'ACT', 'descripcion' => 'Venta', 'no_identificacion' => 'T-77', 'valor_unitario' => 50, 'iva' => '0.00']),
            ]];
        $this->actingAs($super)->post('/facturar', $datos)->assertSessionHas('factura');
        $c = CfdiEmitido::sole();
        $this->assertSame('XAXX010101000', $c->receptor_rfc);
        $this->assertEquals([150, 16, 50, 166], [$c->subtotal, $c->iva_16, $c->base_iva_0, $c->total]);
        $this->assertStringContainsString('InformacionGlobal Periodicidad="04"', Storage::disk('local')->get($c->archivo));
        $this->assertSame($c->id, $nota->fresh()->cfdi_emitido_id);

        // La nota ya no se puede volver a facturar… hasta que se cancela el CFDI
        $this->actingAs($super)->post('/facturar', $datos)->assertSessionHasErrors('conceptos');
        $this->actingAs($super)->post("/emitidos/{$c->id}/cancelar", ['motivo' => '02', 'resultado' => 'cancelado'])->assertSessionHas('success');
        $this->assertNull($nota->fresh()->cfdi_emitido_id);
        $this->actingAs($super)->post('/facturar', $datos)->assertSessionHas('factura');
    }

    public function test_plantilla_masiva_se_lee_tal_cual(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $r = $this->actingAs($super)->get('/facturar/masiva/plantilla');
        $r->assertOk()->assertDownload();
        $ruta = tempnam(sys_get_temp_dir(), 'pla').'.xlsx';
        file_put_contents($ruta, $r->streamedContent());
        $this->assertSame(['Notas', 'Instrucciones', 'Claves SAT'], IOFactory::load($ruta)->getSheetNames());

        // La plantilla con sus ejemplos se puede subir directo: 3 notas, la de varias partidas cuadra con su TOTAL
        $j = $this->actingAs($super)->post('/facturar/masiva/leer', ['archivo' => new UploadedFile($ruta, 'plantilla.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertOk()->json();
        @unlink($ruta);
        $this->assertSame(['1001', '1002', '1003'], array_column($j['bloques'], 'nota'));
        $this->assertSame([500.0, 550.0, 1160.0], array_map('floatval', array_column($j['bloques'], 'importe')));
        $this->assertSame([[], [], []], array_column($j['bloques'], 'avisos'));
        $this->assertSame(2, $j['bloques'][1]['partidas']);
    }

    public function test_masiva_desde_excel(): void
    {
        $libro = new Spreadsheet;
        $h = $libro->getActiveSheet();
        $h->fromArray([
            [null, 'NOTA', 'ESTUDIOS', 'PRECIO', 'CLAVE DE PRODUCTO/ SERVICIO', 'CLAVE DE UNIDAD'],
            [null, 2430, 'MARGARITA ROMAN PATRICIO', null, '85121807', 'E48'],
            [null, null, 'RECURSOS MATERIALES'],
            [null, null, 'ULTRASONIDO DE PARTES BLANDAS', 650],
            [null, null, 'COMPLEMENTO RX', 100],
            [null, null, 'TOTAL', 750],
            [],
            [null, 2432, 'AGUSTINA VIRGINIA ALCORER', null, 85121808, 'E48'],
            [null, null, 'SERVICIOS PUBLICOS'],
            [null, null, 'AP Y LAT COLUMNA LUMBAR', 400],
            [null, null, 'COMPLEMENTO RX', 100],
            [null, null, 'TOTAL', 499],
        ], null, 'A1', true);
        $ruta = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        (new Xlsx($libro))->save($ruta);
        $super = $this->usuario('super@sifac.mx');

        $r = $this->actingAs($super)->post('/facturar/masiva/leer', ['archivo' => new UploadedFile($ruta, 'notas.xlsx', null, null, true)], ['Accept' => 'application/json'])->assertOk()->json();
        $this->assertCount(2, $r['bloques']);
        [$a, $b] = $r['bloques'];
        $this->assertSame(['2430', '85121807', 'E48', 750.0, []], [$a['nota'], $a['clave'], $a['unidad'], (float) $a['importe'], $a['avisos']]);
        $this->assertSame("MARGARITA ROMAN PATRICIO\nRECURSOS MATERIALES\nULTRASONIDO DE PARTES BLANDAS\nCOMPLEMENTO RX", $a['descripcion']);
        $this->assertStringContainsString('no coincide', $b['avisos'][0]);

        $cliente = Cliente::where('rfc', 'URE180429TM6')->firstOrFail();
        $conceptos = collect($r['bloques'])->map(fn ($x) => self::concepto(['clave_prod_serv' => $x['clave'], 'clave_unidad' => $x['unidad'], 'descripcion' => $x['descripcion'],
            'no_identificacion' => $x['nota'], 'valor_unitario' => CalculoCfdi::baseDesdeTotal($x['importe'], 0.16)]))->all();
        $this->actingAs($super)->post('/facturar', ['origen' => 'masiva', 'serie_id' => $this->serie('factura')->id, 'fecha' => now()->toDateString(), 'cliente_id' => $cliente->id,
            'uso_cfdi' => 'G03', 'metodo_pago' => 'PPD', 'forma_pago' => '99', 'moneda' => 'MXN', 'conceptos' => $conceptos])->assertSessionHas('factura');
        $c = CfdiEmitido::sole();
        $this->assertSame('masiva', $c->origen);
        // Con IVA 16 % no siempre existe una base que dé el centavo exacto (500 → 499.99)
        $this->assertEqualsWithDelta(1250, $c->total, 0.011);
        $this->assertCount(2, $c->conceptos);
    }

    public function test_timbrar_prefactura_y_permisos(): void
    {
        $cap = $this->usuario('capturista@sifac.mx');
        $cliente = Cliente::where('rfc', 'URE180429TM6')->firstOrFail();
        $this->actingAs($cap)->post('/prefacturas', ['serie_id' => $this->serie('prefactura')->id, 'fecha' => now()->toDateString(), 'cliente_id' => $cliente->id, 'uso_cfdi' => 'G03',
            'metodo_pago' => 'PUE', 'forma_pago' => '03', 'moneda' => 'MXN', 'conceptos' => [self::concepto()], 'lista' => false])->assertSessionHas('success');
        $p = Prefactura::sole();
        $this->actingAs($cap)->post("/prefacturas/{$p->id}/timbrar")->assertSessionHas('error'); // borrador
        $this->actingAs($cap)->put("/prefacturas/{$p->id}/estado", ['accion' => 'lista']);
        $this->actingAs($cap)->post("/prefacturas/{$p->id}/timbrar")->assertSessionHas('factura');
        $p->refresh();
        $this->assertSame('timbrada', $p->estado);
        $c = CfdiEmitido::sole();
        $this->assertSame($c->id, $p->cfdi_emitido_id);
        $this->assertSame('prefactura', $c->origen);
        $this->assertEquals(1160, $c->total);
        $this->actingAs($cap)->post("/prefacturas/{$p->id}/timbrar")->assertSessionHas('error');
        $this->actingAs($cap)->put("/prefacturas/{$p->id}/estado", ['accion' => 'borrador'])->assertStatus(422);

        // El capturista descarga su PDF pero no ve el registro; otro capturista no descarga la factura ajena
        $this->actingAs($cap)->get("/facturar/{$c->id}/pdf")->assertOk();
        $this->actingAs($cap)->get('/emitidos')->assertForbidden();
        $c->update(['created_by' => User::where('email', 'admin@sifac.mx')->value('id')]);
        $this->actingAs($cap)->get("/facturar/{$c->id}/pdf")->assertForbidden();
        $this->actingAs($cap)->get('/facturar/masiva')->assertOk();
    }

    public function test_complemento_de_pago_parcialidades(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $cliente = Cliente::where('rfc', 'URE180429TM6')->firstOrFail();
        $factura = fn () => $this->actingAs($super)->post('/facturar', ['origen' => 'individual', 'serie_id' => $this->serie('factura')->id, 'fecha' => now()->toDateString(), 'cliente_id' => $cliente->id,
            'uso_cfdi' => 'G03', 'metodo_pago' => 'PPD', 'forma_pago' => '99', 'moneda' => 'MXN',
            'conceptos' => [self::concepto(), self::concepto(['descripcion' => 'Libros', 'iva' => '0.00', 'valor_unitario' => 200])]])->assertSessionHas('factura');
        $factura();
        $factura();
        [$a, $b] = CfdiEmitido::orderBy('id')->get()->all(); // 1160 + 200 = 1360 cada una

        $this->actingAs($super)->get('/facturar/pago?factura='.$a->id)->assertOk()
            ->assertInertia(fn ($p) => $p->component('Facturar/Pago')->has('clientes', 1)->where('clientes.0.saldo', 2720)->has('series', 1));
        $base = ['serie_id' => $this->serie('pago')->id, 'rfc' => $cliente->rfc, 'fecha_pago' => now()->toDateString(), 'forma_pago' => '03', 'num_operacion' => 'SPEI-123'];

        // No cuadra el monto, o se paga más que el saldo
        $this->actingAs($super)->post('/facturar/pago', [...$base, 'monto' => 500, 'documentos' => [['id' => $a->id, 'pagado' => 400]]])->assertSessionHasErrors('monto');
        $this->actingAs($super)->post('/facturar/pago', [...$base, 'monto' => 1500, 'documentos' => [['id' => $a->id, 'pagado' => 1500]]])->assertSessionHasErrors('documentos');
        $this->actingAs($super)->post('/facturar/pago', [...$base, 'forma_pago' => '99', 'monto' => 100, 'documentos' => [['id' => $a->id, 'pagado' => 100]]])->assertSessionHasErrors('forma_pago');

        // Primer pago: 680 a la factura A (mitad) y 1360 a la B (liquida)
        $this->actingAs($super)->post('/facturar/pago', [...$base, 'monto' => 2040, 'documentos' => [['id' => $a->id, 'pagado' => 680], ['id' => $b->id, 'pagado' => 1360]]])->assertSessionHas('factura');
        $p = CfdiEmitido::where('tipo', 'P')->sole();
        $this->assertSame('pago', $p->origen);
        $this->assertSame('CP01', $p->uso_cfdi);
        $xml = Storage::disk('local')->get($p->archivo);
        $this->assertStringContainsString('pago20:Pagos Version="2.0"', $xml);
        $this->assertStringContainsString('MontoTotalPagos="2040.00"', $xml);
        $this->assertStringContainsString('ImpSaldoInsoluto="680.00"', $xml);
        $this->assertStringContainsString('TotalTrasladosBaseIVA16="1500.00"', $xml); // 500 de A + 1000 de B
        $this->assertStringContainsString('TotalTrasladosImpuestoIVA16="240.00"', $xml);
        $this->assertStringContainsString('TotalTrasladosBaseIVA0="300.00"', $xml);
        $this->assertSame(1, substr_count($xml, '<cfdi:Complemento'));
        $this->assertSame(2, count($p->pagos[0]['documentos']));

        // Segunda parcialidad de A; B ya no aparece
        $this->actingAs($super)->get('/facturar/pago')->assertInertia(fn ($pg) => $pg->has('clientes.0.facturas', 1)->where('clientes.0.facturas.0.parcialidad', 2)->where('clientes.0.saldo', 680));
        $this->actingAs($super)->post('/facturar/pago', [...$base, 'monto' => 680, 'documentos' => [['id' => $a->id, 'pagado' => 680]]])->assertSessionHas('factura');
        $this->assertStringContainsString('NumParcialidad="2"', Storage::disk('local')->get(CfdiEmitido::where('tipo', 'P')->latest('id')->first()->archivo));
        $this->actingAs($super)->get('/facturar/pago')->assertInertia(fn ($pg) => $pg->has('clientes', 0));

        // En el Registro las dos quedan cobradas
        $this->actingAs($super)->get('/emitidos')->assertInertia(fn ($pg) => $pg->where('cfdis', fn ($f) => collect($f)->where('tipo', 'I')->every(fn ($c) => $c['cobro_estado'] === 'Cobrada')));
    }
}
