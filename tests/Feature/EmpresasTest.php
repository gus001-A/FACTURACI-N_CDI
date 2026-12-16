<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Giro;
use App\Models\User;
use App\Support\Bancos;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmpresasTest extends TestCase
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

    private function super(): User
    {
        return User::where('email', 'super@sifac.mx')->firstOrFail();
    }

    private function clabe(): string
    {
        return Bancos::conVerificador('01218000012345678');
    }

    private function datos(array $extra = []): array
    {
        return [
            'nombre_corto' => 'Farmacias del Centro', 'rfc' => 'aaa010101aaa', 'razon_social' => 'comercializadora del centro', 'regimen_fiscal' => '601',
            'calle' => 'Av. Morelos', 'num_exterior' => '10', 'colonia' => 'Cuernavaca Centro', 'codigo_postal' => '62000', 'municipio' => 'Cuernavaca', 'estado' => 'Morelos',
            'telefono' => '7771112233', 'correo' => 'contacto@centro.example', 'color' => '#2563eb',
            'cuentas' => [
                ['banco' => 'BBVA Bancomer', 'alias' => 'Operación', 'cuenta' => '0123456789', 'clabe' => $this->clabe(), 'moneda' => 'MXN'],
                ['banco' => 'BBVA Bancomer', 'alias' => 'Nómina', 'cuenta' => '9876543210', 'clabe' => null, 'moneda' => 'MXN'],
            ],
            'giros' => [
                ['nombre' => 'Farmacia', 'serie' => 'fa', 'folio_siguiente' => 120, 'digitos' => 5, 'color' => '#16a34a', 'leyenda' => 'Gracias por su compra'],
                ['nombre' => 'Laboratorio', 'serie' => 'LB', 'folio_siguiente' => 1, 'digitos' => 5, 'color' => '#2563eb'],
            ],
            'series' => [
                ['tipo' => 'factura', 'serie' => 'cf', 'folio_siguiente' => 10, 'digitos' => 6],
                ['tipo' => 'factura', 'serie' => 'CF2', 'folio_siguiente' => 1, 'digitos' => 6],
            ],
            ...$extra,
        ];
    }

    public function test_solo_el_super_entra_a_empresas_y_configuracion_redirige(): void
    {
        $this->actingAs($this->super())->get('/empresas')->assertOk();
        $this->actingAs($this->super())->get('/configuracion')->assertRedirect('/empresas');
        $admin = User::where('email', 'admin@sifac.mx')->first();
        $this->actingAs($admin)->get('/empresas')->assertForbidden();
    }

    public function test_alta_con_domicilio_cuentas_y_giros_ilimitados(): void
    {
        $this->actingAs($this->super())->post('/empresas', $this->datos())->assertSessionHasNoErrors();

        $e = Empresa::where('rfc', 'AAA010101AAA')->firstOrFail();
        $this->assertSame('COMERCIALIZADORA DEL CENTRO', $e->razon_social);
        $this->assertSame('México', $e->pais);
        $this->assertTrue($e->activo);
        $this->assertSame(2, $e->cuentas()->where('banco', 'BBVA Bancomer')->count());
        $this->assertSame(['FA', 'LB'], $e->giros->pluck('serie')->all());
        $this->assertSame('FA-00120', $e->giros->first()->siguiente());
        $this->assertTrue($e->series()->where('serie', 'CF')->first()->predeterminada);
        $this->assertFalse($e->series()->where('serie', 'CF2')->first()->predeterminada);
    }

    public function test_valida_clabe_y_series_repetidas(): void
    {
        $malo = $this->datos([
            'cuentas' => [['banco' => 'Banorte', 'cuenta' => null, 'clabe' => substr($this->clabe(), 0, 17).((int) substr($this->clabe(), -1) + 1) % 10, 'moneda' => 'MXN']],
            'giros' => [['nombre' => 'Farmacia', 'serie' => 'CF', 'folio_siguiente' => 1, 'digitos' => 5, 'color' => '#16a34a']],
        ]);
        $this->actingAs($this->super())->post('/empresas', $malo)->assertSessionHasErrors(['cuentas.0.clabe', 'giros.0.serie']);
        $this->assertTrue(Bancos::clabeValida($this->clabe()));
        $this->assertSame('BBVA Bancomer', Bancos::deClabe($this->clabe()));
    }

    public function test_editar_quitar_giro_y_conservar_logotipos_anteriores(): void
    {
        Storage::fake('public');
        $this->actingAs($this->super())->post('/empresas', $this->datos(['logo' => UploadedFile::fake()->image('logo.png')]));
        $e = Empresa::where('rfc', 'AAA010101AAA')->firstOrFail();
        $logoAnterior = $e->logo;
        $farmacia = $e->giros->first();

        $datos = $this->datos(['_method' => 'put', 'logo' => UploadedFile::fake()->image('nuevo.png')]);
        $datos['giros'] = [[...$datos['giros'][0], 'id' => $farmacia->id, 'nombre' => 'Farmacia 24 h', 'logo' => UploadedFile::fake()->image('farmacia.png')]];
        $r = $this->actingAs($this->super())->post("/empresas/{$e->id}", $datos);
        $r->assertRedirect()->assertSessionHasNoErrors();

        $e->refresh();
        $this->assertNotSame($logoAnterior, $e->logo);
        Storage::disk('public')->assertExists($logoAnterior); // las notas emitidas conservan el logotipo original
        $this->assertSame(['Farmacia 24 h'], $e->giros->pluck('nombre')->all());
        $this->assertSame(1, Giro::onlyTrashed()->where('empresa_id', $e->id)->count()); // baja lógica del giro quitado
        $this->assertNotNull($e->giros->first()->logo);
        $this->assertSame($e->giros->first()->logo, $e->giros->first()->datosFormato()['logo']);
    }

    public function test_giro_sin_logotipo_usa_el_de_la_empresa(): void
    {
        $e = Empresa::first();
        $e->forceFill(['logo' => 'empresas/general.png'])->save();
        $g = $e->giros()->first();
        $this->assertNull($g->logo);
        $this->assertSame('empresas/general.png', $g->datosFormato()['logo']);
        $this->assertSame($e->nombre_corto, $g->datosFormato()['nombre_comercial']);
    }

    public function test_vista_previa_y_pdf_del_formato(): void
    {
        $e = Empresa::first();
        $g = $e->giros()->first();
        $this->actingAs($this->super())->get("/empresas/{$e->id}/giros/{$g->id}/formato")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Empresas/FormatoNota')->where('giroId', $g->id)->where('empresa.razon_social', $e->razon_social)
                ->where('giros.0.siguiente', $e->giros()->orderBy('orden')->orderBy('id')->first()->siguiente()));
        $pdf = $this->actingAs($this->super())->get("/empresas/{$e->id}/giros/{$g->id}/formato?pdf=1");
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
        $this->assertStringContainsString('inline', $pdf->headers->get('content-disposition'));
        $bajar = $this->actingAs($this->super())->get("/empresas/{$e->id}/giros/{$g->id}/formato?pdf=1&descargar=1");
        $this->assertStringContainsString('attachment', $bajar->headers->get('content-disposition'));
        // Un giro de otra empresa no se puede ver por esta ruta
        $otro = Empresa::where('id', '!=', $e->id)->first()->giros()->first();
        $this->actingAs($this->super())->get("/empresas/{$e->id}/giros/{$otro->id}/formato")->assertNotFound();
    }

    public function test_desactivar_y_eliminar_con_bitacora(): void
    {
        $e = Empresa::first();
        $this->actingAs($this->super())->put("/empresas/{$e->id}/estado")->assertRedirect();
        $this->assertFalse($e->fresh()->activo);
        $this->actingAs($this->super())->delete("/empresas/{$e->id}")->assertRedirect('/empresas');
        $this->assertSoftDeleted($e);
        $this->assertDatabaseHas('sys_logs', ['tabla' => 'empresas', 'registro_id' => $e->id, 'accion' => 'Eliminación']);
    }
}
