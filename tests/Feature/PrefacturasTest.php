<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\Serie;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PrefacturasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $kemper;

    private Cliente $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        $this->seed(DatabaseSeeder::class);
        $this->kemper = Empresa::where('nombre_corto', 'Kemper')->firstOrFail();
        $this->kemper->update(['codigo_postal' => '62000', 'regimen_fiscal' => '601']);
        $this->cliente = Cliente::create(['rfc' => 'EKU9003173C9', 'razon_social' => 'ESCUELA KEMPER URGATE', 'nombre_comercial' => 'EKU', 'regimen_fiscal' => '601',
            'uso_cfdi' => 'G03', 'pais' => 'MEX', 'codigo_postal' => '62550', 'activo' => true]);
    }

    private function usuario(string $email): User
    {
        $u = User::where('email', $email)->firstOrFail();
        $u->forceFill(['empresa_activa_id' => $this->kemper->id])->save();

        return $u->fresh();
    }

    private function serie(): Serie
    {
        return Serie::where('empresa_id', $this->kemper->id)->where('tipo', 'prefactura')->firstOrFail();
    }

    private function datos(array $extra = []): array
    {
        return [
            'serie_id' => $this->serie()->id, 'fecha' => now()->toDateString(), 'cliente_id' => $this->cliente->id, 'uso_cfdi' => 'G03',
            'metodo_pago' => 'PUE', 'forma_pago' => '03', 'moneda' => 'MXN',
            'conceptos' => [
                ['clave_prod_serv' => '85121502', 'cantidad' => 2, 'clave_unidad' => 'E48', 'descripcion' => 'Consulta  médica', 'valor_unitario' => 500, 'objeto_imp' => '02', 'iva' => '0.16'],
                ['clave_prod_serv' => '51101500', 'cantidad' => 3, 'clave_unidad' => 'H87', 'descripcion' => 'Medicamento', 'valor_unitario' => 33.333333, 'objeto_imp' => '02', 'iva' => '0.00'],
                ['clave_prod_serv' => '84111506', 'cantidad' => 1, 'clave_unidad' => 'E48', 'descripcion' => 'Honorarios', 'valor_unitario' => 1000, 'descuento' => 100,
                    'objeto_imp' => '02', 'iva' => '0.16', 'ret_isr_tasa' => '0.100000', 'ret_iva_tasa' => '0.106667'],
            ],
            ...$extra,
        ];
    }

    public function test_alta_calcula_impuestos_folio_y_pdf(): void
    {
        $admin = $this->usuario('admin@sifac.mx');
        $sig = $this->serie()->folio_siguiente;
        $this->actingAs($admin)->getJson('/prefacturas/nueva')->assertOk()->assertJsonCount(1, 'series');
        $this->actingAs($admin)->get('/prefacturas/nueva')->assertInertia(fn ($pg) => $pg->component('Prefacturas/Form')->has('series', 1)->where('prefactura', null));
        $this->actingAs($admin)->post('/prefacturas', $this->datos())->assertSessionHas('success')->assertSessionHas('prefactura');

        $p = Prefactura::sole();
        $this->actingAs($admin)->get("/prefacturas/{$p->id}/editar")->assertInertia(fn ($pg) => $pg->component('Prefacturas/Form')->where('prefactura.folio', $p->folio));
        $this->actingAs($admin)->get("/prefacturas/{$p->id}/duplicar")->assertInertia(fn ($pg) => $pg->component('Prefacturas/Form')->where('prefactura.origen', $p->folio));
        $this->assertSame($this->serie()->serie.'-'.str_pad((string) $sig, $this->serie()->digitos, '0', STR_PAD_LEFT), $p->folio);
        $this->assertSame([$sig + 1, 'borrador', 'EKU9003173C9', '62550', '601'], [$this->serie()->folio_siguiente, $p->estado, $p->receptor_rfc, $p->receptor_cp, $p->receptor_regimen]);
        // 1000 + 100 + 1000 = 2100; desc 100; IVA 16 % de (1000 + 900) = 304; base 0 % = 100; ret ISR 90; ret IVA 96
        $this->assertEquals([2100, 100, 304, 100, 90, 96, 2118], [$p->subtotal, $p->descuento, $p->iva_16, $p->base_iva_0, $p->ret_isr, $p->ret_iva, $p->total]);
        $this->assertSame('Consulta médica', $p->conceptos[0]->descripcion);

        $pdf = $this->actingAs($admin)->get("/prefacturas/{$p->id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->actingAs($admin)->get('/prefacturas')->assertOk()->assertInertia(fn ($pg) => $pg->component('Prefacturas/Index')->where('prefacturas.0.total', 2118));
    }

    public function test_reglas_del_cfdi(): void
    {
        $admin = $this->usuario('admin@sifac.mx');
        // PPD exige forma 99 y PUE no la admite
        $this->actingAs($admin)->post('/prefacturas', $this->datos(['metodo_pago' => 'PPD']))->assertSessionHasErrors('forma_pago');
        $this->actingAs($admin)->post('/prefacturas', $this->datos(['forma_pago' => '99']))->assertSessionHasErrors('forma_pago');
        // Uso CFDI de persona física no aplica a una moral
        $this->actingAs($admin)->post('/prefacturas', $this->datos(['uso_cfdi' => 'D01']))->assertSessionHasErrors('uso_cfdi');
        // Sin conceptos, clave mal y moneda extranjera sin tipo de cambio
        $this->actingAs($admin)->post('/prefacturas', $this->datos(['conceptos' => []]))->assertSessionHasErrors('conceptos');
        $this->actingAs($admin)->post('/prefacturas', $this->datos(['moneda' => 'USD']))->assertSessionHasErrors('tipo_cambio');
        $mala = $this->datos();
        $mala['conceptos'][0]['clave_prod_serv'] = '123';
        $this->actingAs($admin)->post('/prefacturas', $mala)->assertSessionHasErrors('conceptos.0.clave_prod_serv');

        // Público en general: S01, información global y bimestre solo con periodicidad bimestral
        $pub = $this->datos(['cliente_id' => null, 'uso_cfdi' => 'S01', 'periodicidad' => '04', 'meses' => '13', 'anio' => now()->year]);
        $this->actingAs($admin)->post('/prefacturas', $pub)->assertSessionHasErrors('meses');
        $this->actingAs($admin)->post('/prefacturas', [...$pub, 'periodicidad' => null])->assertSessionHasErrors('periodicidad');
        $this->actingAs($admin)->post('/prefacturas', [...$pub, 'meses' => '11'])->assertSessionHas('success');
        $p = Prefactura::sole();
        $this->assertSame(['XAXX010101000', 'PUBLICO EN GENERAL', '62000', '616', '04', '11'], [$p->receptor_rfc, $p->receptor_nombre, $p->receptor_cp, $p->receptor_regimen, $p->periodicidad, $p->meses]);
        $this->assertSame(0, Prefactura::where('receptor_rfc', 'EKU9003173C9')->count());
    }

    public function test_notas_de_venta_estados_y_permisos(): void
    {
        $admin = $this->usuario('admin@sifac.mx');
        $this->actingAs($admin)->post('/notas', ['giro_id' => $this->kemper->giros()->first()->id, 'fecha' => now()->toDateString(), 'forma_pago' => '01',
            'conceptos' => [['cantidad' => 1, 'descripcion' => 'Venta mostrador', 'precio' => 116]]]);
        $nota = NotaVenta::sole();
        $con = fn () => $this->datos(['conceptos' => [['nota_venta_id' => $nota->id, 'no_identificacion' => $nota->folio, 'clave_prod_serv' => '01010101', 'cantidad' => 1, 'clave_unidad' => 'ACT',
            'descripcion' => 'Venta', 'valor_unitario' => 100, 'objeto_imp' => '02', 'iva' => '0.16']]]);
        $this->actingAs($admin)->post('/prefacturas', $con())->assertSessionHas('success');
        $p = Prefactura::sole();
        $this->assertEquals(116, $p->total);
        // La misma nota no puede ir en otra prefactura vigente
        $this->actingAs($admin)->post('/prefacturas', $con())->assertSessionHasErrors('conceptos');
        $this->actingAs($admin)->getJson('/prefacturas/nueva')->assertJsonCount(0, 'notas');

        // Lista para timbrar: ya no se edita; regresa a borrador
        $this->actingAs($admin)->put("/prefacturas/{$p->id}/estado", ['accion' => 'lista'])->assertSessionHas('success');
        $this->assertSame(['lista', $admin->id], [$p->fresh()->estado, $p->fresh()->revisada_por]);
        $this->actingAs($admin)->put("/prefacturas/{$p->id}", $con())->assertStatus(422);
        $this->actingAs($admin)->getJson("/prefacturas/{$p->id}/editar")->assertStatus(422);
        $this->actingAs($admin)->put("/prefacturas/{$p->id}/estado", ['accion' => 'borrador'])->assertSessionHas('success');
        $this->actingAs($admin)->put("/prefacturas/{$p->id}", [...$con(), 'lista' => true])->assertSessionHas('success');
        $this->assertSame('lista', $p->fresh()->estado);

        // Descartar libera la nota
        $this->actingAs($admin)->put("/prefacturas/{$p->id}/descartar", ['motivo' => 'x'])->assertSessionHasErrors('motivo');
        $this->actingAs($admin)->put("/prefacturas/{$p->id}/descartar", ['motivo' => 'Otro receptor'])->assertSessionHas('success');
        $this->actingAs($admin)->post('/prefacturas', $con())->assertSessionHas('success');

        // Duplicar sin las notas
        $this->actingAs($admin)->getJson("/prefacturas/{$p->id}/duplicar")->assertOk()->assertJsonPath('prefactura.id', null)->assertJsonCount(0, 'prefactura.conceptos');

        // El capturista solo ve y edita las suyas
        $cap = $this->usuario('capturista@sifac.mx');
        if ($cap->puedeEn($this->kemper, 'prefacturas')) {
            $this->actingAs($cap)->get('/prefacturas')->assertInertia(fn ($pg) => $pg->has('prefacturas', 0));
            $this->actingAs($cap)->get("/prefacturas/{$p->id}/pdf")->assertForbidden();
        }
        $this->assertSame(6, DB::table('sys_logs')->where('tabla', 'prefacturas')->where('registro_id', $p->id)->count());
    }
}
