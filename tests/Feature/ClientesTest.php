<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\User;
use App\Support\Sat;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClientesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        $this->seed(DatabaseSeeder::class);
    }

    private function usuario(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function datos(array $extra = []): array
    {
        return [
            'rfc' => 'gode561231gr8', 'razon_social' => 'Emilio Gómez Díaz', 'nombre_comercial' => 'Emilio Gómez', 'regimen_fiscal' => '612', 'uso_cfdi' => 'G03',
            'telefono' => '777 123 4567', 'correo' => 'emilio@correo.example', 'pais' => 'MEX', 'codigo_postal' => '62550', 'estado' => 'Morelos', 'municipio' => 'Jiutepec',
            ...$extra,
        ];
    }

    public function test_lista_todos_los_clientes_sin_importar_la_empresa(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $this->actingAs($super)->get('/clientes')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Clientes/Index')->has('clientes', Cliente::count())->missing('empresa'));
    }

    public function test_alta_normaliza_y_registra_bitacora(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $this->actingAs($super)->post('/clientes', $this->datos())->assertRedirect('/clientes')->assertSessionHasNoErrors();
        $c = Cliente::where('rfc', 'GODE561231GR8')->firstOrFail();
        $this->assertSame('EMILIO GÓMEZ DÍAZ', $c->razon_social);
        $this->assertSame('7771234567', $c->telefono);
        $this->assertDatabaseHas('sys_logs', ['tabla' => 'clientes', 'registro_id' => $c->id, 'accion' => 'Alta de cliente', 'usuario_id' => $super->id]);
    }

    public function test_reglas_cfdi_40(): void
    {
        $super = $this->usuario('super@sifac.mx');
        // Dígito verificador incorrecto
        $this->actingAs($super)->post('/clientes', $this->datos(['rfc' => 'GODE561231GR7']))->assertSessionHasErrors('rfc');
        // Régimen de persona moral en una persona física
        $this->actingAs($super)->post('/clientes', $this->datos(['regimen_fiscal' => '601']))->assertSessionHasErrors('regimen_fiscal');
        // Uso no permitido para el régimen (D10 no aplica a 626)
        $this->actingAs($super)->post('/clientes', $this->datos(['regimen_fiscal' => '626', 'uso_cfdi' => 'D10']))->assertSessionHasErrors('uso_cfdi');
        // Razón social con régimen capital
        $this->actingAs($super)->post('/clientes', $this->datos(['rfc' => 'EKU9003173C9', 'razon_social' => 'Escuela Kemper Urgate, S.A. de C.V.', 'regimen_fiscal' => '601']))
            ->assertSessionHasErrors('razon_social');
        // Código postal obligatorio para clientes nacionales
        $this->actingAs($super)->post('/clientes', $this->datos(['codigo_postal' => '']))->assertSessionHasErrors('codigo_postal');
    }

    public function test_rfc_repetido_en_el_catalogo(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $existente = Cliente::where('rfc', 'URE180429TM6')->firstOrFail();
        $this->actingAs($super)->post('/clientes', $this->datos(['rfc' => 'URE180429TM6', 'razon_social' => 'UNIVERSIDAD ROBOTICA ESPAÑOLA', 'regimen_fiscal' => '601']))
            ->assertSessionHasErrors('rfc');
        $this->actingAs($super)->getJson('/clientes/rfc?rfc=URE180429TM6')->assertJsonPath('existe.id', $existente->id);
        $this->actingAs($super)->getJson("/clientes/rfc?rfc=URE180429TM6&ignorar={$existente->id}")->assertJsonPath('existe', null);
    }

    public function test_publico_en_general_y_extranjero(): void
    {
        $super = $this->usuario('super@sifac.mx');
        Cliente::where('rfc', Sat::RFC_PUBLICO)->forceDelete();
        $this->actingAs($super)->post('/clientes', ['rfc' => 'XAXX010101000', 'razon_social' => 'publico en general', 'nombre_comercial' => 'Mostrador', 'regimen_fiscal' => '616', 'uso_cfdi' => 'S01', 'pais' => 'MEX'])
            ->assertSessionHasNoErrors();
        // Sin domicilio propio: al facturar se usará el lugar de expedición de la empresa emisora
        $this->assertNull(Cliente::where('rfc', Sat::RFC_PUBLICO)->first()->codigo_postal);

        $ext = ['rfc' => 'XEXX010101000', 'razon_social' => 'ACME CORP', 'nombre_comercial' => 'Acme', 'regimen_fiscal' => '616', 'uso_cfdi' => 'S01', 'pais' => 'CAN'];
        $this->actingAs($super)->post('/clientes', $ext)->assertSessionHasErrors(['residencia_fiscal', 'num_reg_id_trib']);
        $this->actingAs($super)->post('/clientes', [...$ext, 'residencia_fiscal' => 'CAN', 'num_reg_id_trib' => 'BN-555'])->assertSessionHasNoErrors();
        $this->actingAs($super)->post('/clientes', [...$ext, 'residencia_fiscal' => 'CAN', 'num_reg_id_trib' => 'BN-777', 'uso_cfdi' => 'G03'])->assertSessionHasErrors('uso_cfdi');
    }

    public function test_permiso_de_clientes_en_alguna_empresa(): void
    {
        // Ana no tiene el permiso «clientes» en ninguna de sus empresas
        $ana = $this->usuario('ana.torres@sifac.mx');
        $ana->forceFill(['activo' => true])->save();
        DB::table('empresa_user')->where('user_id', $ana->id)->update(['permisos' => json_encode(['notas'])]);
        $this->actingAs($ana->fresh())->get('/clientes')->assertForbidden();

        // El capturista (con «clientes» en Kemper) ve y edita el catálogo general completo
        $jorge = $this->usuario('capturista@sifac.mx');
        $this->actingAs($jorge)->get('/clientes')->assertOk()->assertInertia(fn ($p) => $p->has('clientes', Cliente::count()));
        $this->actingAs($jorge)->get('/clientes/'.Cliente::first()->id.'/editar')->assertOk();
    }

    public function test_editar_desactivar_y_eliminar(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $c = Cliente::where('rfc', 'FUNK671228PH6')->firstOrFail();
        $this->actingAs($super)->get("/clientes/{$c->id}/editar")->assertOk();
        $this->actingAs($super)->put("/clientes/{$c->id}", [...$c->only('rfc', 'razon_social', 'nombre_comercial', 'regimen_fiscal', 'pais', 'codigo_postal', 'estado'), 'uso_cfdi' => 'D01', 'correo' => 'nuevo@correo.example'])
            ->assertSessionHasNoErrors();
        $this->assertSame('D01', $c->fresh()->uso_cfdi);
        $this->assertDatabaseHas('sys_logs', ['tabla' => 'clientes', 'registro_id' => $c->id, 'accion' => 'Modificación', 'detalle' => 'Cambió: uso CFDI, celular, correo']);
        $this->actingAs($super)->put("/clientes/{$c->id}/estado");
        $this->assertFalse($c->fresh()->activo);
        $this->actingAs($super)->delete("/clientes/{$c->id}");
        $this->assertSoftDeleted($c);
    }
}
