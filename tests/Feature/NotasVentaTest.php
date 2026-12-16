<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\MovimientoBancario;
use App\Models\NotaVenta;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotasVentaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $kemper;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        $this->seed(DatabaseSeeder::class);
        $this->kemper = Empresa::where('nombre_corto', 'Kemper')->firstOrFail();
    }

    /** Usuario con Kemper como empresa de trabajo. */
    private function usuario(string $email): User
    {
        $u = User::where('email', $email)->firstOrFail();
        $u->forceFill(['empresa_activa_id' => $this->kemper->id])->save();

        return $u->fresh();
    }

    private function datos(array $extra = []): array
    {
        return [
            'giro_id' => $this->kemper->giros()->orderBy('orden')->first()->id, 'fecha' => now()->toDateString(), 'forma_pago' => '03',
            'conceptos' => [['cantidad' => 2, 'descripcion' => 'Consulta  general', 'precio' => 350], ['cantidad' => 1.5, 'descripcion' => 'Material', 'precio' => 100.10], ['cantidad' => '', 'descripcion' => '', 'precio' => '']],
            ...$extra,
        ];
    }

    public function test_emite_notas_con_folio_consecutivo_y_pdf(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $giro = $this->kemper->giros()->orderBy('orden')->first();

        $this->actingAs($super)->post('/notas', $this->datos())->assertSessionHas('success')->assertSessionHas('nota');
        $this->actingAs($super)->post('/notas', $this->datos(['cliente_nombre' => 'Juan Pérez']))->assertSessionHas('success');

        [$a, $b] = NotaVenta::orderBy('id')->get()->all();
        $this->assertSame([$giro->folio(1), $giro->folio(2)], [$a->folio, $b->folio]);
        $this->assertSame(3, $giro->fresh()->folio_siguiente);
        $this->assertSame(850.15, $a->total); // 2 × 350 + 1.5 × 100.10; el renglón vacío se ignora
        $this->assertSame(['Consulta general', 'Material'], $a->conceptos->pluck('descripcion')->all());
        $this->assertSame([NotaVenta::PUBLICO, 'Juan Pérez'], [$a->cliente_nombre, $b->cliente_nombre]);
        $this->assertSame($giro->nombre, $a->formato['giro']); // foto del formato al emitir

        $pdf = $this->actingAs($super)->get("/notas/{$a->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAs($super)->get('/notas')->assertOk()->assertInertia(fn ($p) => $p->component('Notas/Index')->has('notas', 2)->where('notas.0.folio', $giro->folio(2)));
    }

    public function test_cliente_del_catalogo_edicion_y_cancelacion(): void
    {
        $admin = $this->usuario('admin@sifac.mx');
        $cliente = Cliente::where('activo', true)->where('rfc', '!=', 'XAXX010101000')->first();
        $this->actingAs($admin)->post('/notas', $this->datos(['cliente_id' => $cliente->id]));
        $nota = NotaVenta::sole();
        $this->assertSame([$cliente->razon_social, $cliente->rfc], [$nota->cliente_nombre, $nota->cliente_rfc]);

        $this->actingAs($admin)->put("/notas/{$nota->id}", $this->datos(['conceptos' => [['cantidad' => 1, 'descripcion' => 'Solo consulta', 'precio' => 500]]]))->assertSessionHas('success');
        $this->assertSame(500.0, $nota->fresh()->total);

        // Cancelar exige motivo; una vez cancelada no se edita y el folio no se reutiliza
        $this->actingAs($admin)->put("/notas/{$nota->id}/cancelar", ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->actingAs($admin)->put("/notas/{$nota->id}/cancelar", ['motivo' => 'Importe equivocado'])->assertSessionHas('success');
        $this->assertSame('cancelada', $nota->fresh()->estado);
        $this->actingAs($admin)->put("/notas/{$nota->id}", $this->datos())->assertStatus(422);
        $this->actingAs($admin)->post('/notas', $this->datos());
        $this->assertNotSame($nota->folio, NotaVenta::latest('id')->first()->folio);
        $this->assertStringContainsString('cancelada', $this->actingAs($admin)->get("/notas/{$nota->id}")->json('historial.0.accion'));
    }

    public function test_observaciones_se_guardan_solas_con_renglones(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $this->actingAs($super)->post('/notas', $this->datos());
        $nota = NotaVenta::sole();
        $texto = "Referencia de pago: SPEI 123\nDocumentación pendiente: comprobante";
        $this->actingAs($super)->putJson("/notas/{$nota->id}/observaciones", ['observaciones' => $texto])->assertOk()->assertJsonPath('observaciones', $texto);
        $this->assertSame($texto, $nota->fresh()->observaciones);
    }

    public function test_capturista_solo_ve_sus_notas_y_no_cancela(): void
    {
        $admin = $this->usuario('admin@sifac.mx');
        $this->actingAs($admin)->post('/notas', $this->datos());
        $deAdmin = NotaVenta::sole();

        $jorge = $this->usuario('capturista@sifac.mx');
        if (! $jorge->puedeEn($this->kemper, 'notas')) {
            $this->markTestSkipped('El capturista de prueba no tiene Kemper asignada.');
        }
        $this->actingAs($jorge)->post('/notas', $this->datos())->assertSessionHas('success');
        $propia = NotaVenta::latest('id')->first();

        $this->actingAs($jorge)->get('/notas')->assertInertia(fn ($p) => $p->has('notas', 1)->where('notas.0.id', $propia->id)->where('puedeCancelar', false));
        $this->actingAs($jorge)->get("/notas/{$deAdmin->id}/pdf")->assertForbidden();
        $this->actingAs($jorge)->put("/notas/{$propia->id}/cancelar", ['motivo' => 'Me equivoqué'])->assertForbidden();
    }

    public function test_cobro_reconocido_desde_la_conciliacion(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $this->actingAs($super)->post('/notas', $this->datos(['conceptos' => [['cantidad' => 1, 'descripcion' => 'Colegiatura', 'precio' => 1200]]]));
        $nota = NotaVenta::sole();
        $cuenta = $this->kemper->cuentas()->first();
        $mov = MovimientoBancario::create(['empresa_id' => $this->kemper->id, 'cuenta_bancaria_id' => $cuenta->id, 'fecha' => now()->toDateString(),
            'concepto' => 'SPEI RECIBIDO', 'deposito' => 1200, 'retiro' => 0, 'llave' => 'x', 'huella' => 'y']);

        // En la hoja se escribe «a-1»: se normaliza al folio de la nota y la hoja la reconoce
        $numero = (int) substr($nota->folio, strpos($nota->folio, '-') + 1);
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$mov->id}", ['folio' => strtolower($nota->serie).'-'.$numero])
            ->assertOk()->assertJsonPath('folio', $nota->folio)->assertJsonPath('nota.total', 1200)->assertJsonPath('nota.estado', 'vigente');
        $this->actingAs($super)->get('/notas')->assertInertia(fn ($p) => $p->where('notas.0.cobro_estado', 'Cobrada')->where('notas.0.cobro.monto', 1200));

        // Observación de varios renglones en el movimiento: se conservan los saltos de línea
        $obs = "Concepto real: colegiatura de septiembre\nAclaración: pagó el tío";
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$mov->id}", ['observacion' => $obs])->assertJsonPath('observacion', $obs);
    }

    public function test_credito_con_anticipo_saldo_y_fecha_de_factura(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $base = $this->datos(['conceptos' => [['cantidad' => 2, 'descripcion' => 'Avanten', 'precio' => 260]]]);
        $this->actingAs($super)->post('/notas', [...$base, 'condiciones' => 'credito'])->assertSessionHasErrors('vencimiento');
        $this->actingAs($super)->post('/notas', [...$base, 'condiciones' => 'credito', 'vencimiento' => now()->addDays(30)->toDateString(), 'pago_recibido' => 200,
            'fecha_factura' => now()->subDays(3)->toDateString(), 'observaciones_cliente' => 'Gracias por su confianza.'])->assertSessionHas('success');
        $nota = NotaVenta::sole();
        $this->assertSame(['credito', 200.0, 'Gracias por su confianza.'], [$nota->condiciones, $nota->pago_recibido, $nota->observaciones_cliente]);
        $this->actingAs($super)->get('/notas')->assertInertia(fn ($p) => $p->where('notas.0.saldo', 320)->where('notas.0.facturacion', 'Sin facturar'));
        $this->actingAs($super)->get("/notas/{$nota->id}/pdf")->assertOk();

        // De contado queda pagada completa
        $this->actingAs($super)->put("/notas/{$nota->id}", [...$base, 'condiciones' => 'contado'])->assertSessionHas('success');
        $this->assertSame([520.0, null], [$nota->fresh()->pago_recibido, $nota->fresh()->vencimiento]);
    }
}
