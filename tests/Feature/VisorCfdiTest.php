<?php

namespace Tests\Feature;

use App\Models\CfdiEmitido;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Serie;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VisorCfdiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        Storage::fake('local');
        $this->seed(DatabaseSeeder::class);
    }

    public function test_visor_lee_xml_subido_y_de_los_registros(): void
    {
        $kemper = Empresa::where('nombre_corto', 'Kemper')->firstOrFail();
        $super = User::where('email', 'super@sifac.mx')->firstOrFail();
        $super->forceFill(['empresa_activa_id' => $kemper->id])->save();
        $cliente = Cliente::where('rfc', 'URE180429TM6')->firstOrFail();
        $this->actingAs($super)->post('/facturar', ['origen' => 'individual', 'serie_id' => Serie::where('empresa_id', $kemper->id)->where('tipo', 'factura')->value('id'),
            'fecha' => now()->toDateString(), 'cliente_id' => $cliente->id, 'uso_cfdi' => 'G03', 'metodo_pago' => 'PUE', 'forma_pago' => '03', 'moneda' => 'MXN',
            'conceptos' => [['clave_prod_serv' => '86121700', 'cantidad' => 2, 'clave_unidad' => 'E48', 'descripcion' => 'Colegiatura', 'valor_unitario' => 500, 'objeto_imp' => '02', 'iva' => '0.16',
                'ret_isr_tasa' => '0.100000']]])->assertSessionHas('factura');
        $c = CfdiEmitido::sole();
        $xml = Storage::disk('local')->get($c->archivo);

        $this->actingAs($super)->get('/visor')->assertOk()->assertInertia(fn ($p) => $p->component('Visor/Index'));

        // XML subido: se lee completo y se puede ver en PDF
        $r = $this->actingAs($super)->post('/visor/leer', ['archivo' => UploadedFile::fake()->createWithContent('factura.xml', $xml)], ['Accept' => 'application/json'])->assertOk()->json();
        $d = $r['datos'];
        $this->assertSame($c->uuid, $d['uuid']);
        $this->assertSame('URE180429TM6', $d['receptor_rfc']);
        $this->assertSame('G03 · Gastos en general', $d['uso_txt']);
        $this->assertTrue($d['prueba']);
        $this->assertSame('IVA', $d['conceptos'][0]['traslados'][0]['impuesto']);
        $this->assertSame('ISR', $d['conceptos'][0]['retenciones'][0]['impuesto']);
        $this->assertEquals(160, $d['impuestos']['total_trasladados']);
        $this->assertEquals(100, $d['impuestos']['total_retenidos']);
        $this->assertCount(1, array_filter($d['revisiones'], fn ($x) => $x['nivel'] === 'bad')); // solo el aviso de pruebas
        $this->assertStringContainsString("\n", $d['xml']);
        $this->actingAs($super)->get($r['pdf'])->assertOk()->assertHeader('content-type', 'application/pdf');

        // Un total alterado se detecta
        $mal = str_replace('Total="1060.00"', 'Total="999.00"', $xml);
        $r2 = $this->actingAs($super)->post('/visor/leer', ['archivo' => UploadedFile::fake()->createWithContent('mal.xml', $mal)], ['Accept' => 'application/json'])->json();
        $this->assertStringContainsString('no cuadra', implode(' ', array_column($r2['datos']['revisiones'], 'texto')));

        // Archivos que no son CFDI
        $this->actingAs($super)->post('/visor/leer', ['archivo' => UploadedFile::fake()->createWithContent('x.xml', '<hola/>')], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('archivo');
        $this->actingAs($super)->post('/visor/leer', ['archivo' => UploadedFile::fake()->createWithContent('x.txt', 'hola')], ['Accept' => 'application/json'])->assertStatus(422);

        // Desde el registro, y permisos
        $this->actingAs($super)->getJson("/visor/cfdi/emitido/{$c->id}")->assertOk()->assertJsonPath('datos.uuid', $c->uuid)->assertJsonPath('pdf', "/emitidos/{$c->id}/pdf");
        $cap = User::where('email', 'capturista@sifac.mx')->firstOrFail();
        $this->actingAs($cap)->getJson("/visor/cfdi/emitido/{$c->id}")->assertForbidden();
        $this->actingAs($cap)->get($r['pdf'])->assertNotFound(); // el PDF del visor es solo de quien subió el XML
    }
}
