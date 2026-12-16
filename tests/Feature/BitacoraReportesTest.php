<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Serie;
use App\Models\SysLog;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class BitacoraReportesTest extends TestCase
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

    private function u(string $email): User
    {
        $u = User::where('email', $email)->firstOrFail();
        $u->forceFill(['empresa_activa_id' => $this->kemper->id])->save();

        return $u->fresh();
    }

    private function facturar(User $u, string $metodo = 'PUE'): void
    {
        $cliente = Cliente::where('rfc', 'URE180429TM6')->firstOrFail();
        $this->actingAs($u)->post('/facturar', ['origen' => 'individual', 'serie_id' => Serie::where('empresa_id', $this->kemper->id)->where('tipo', 'factura')->value('id'),
            'fecha' => now()->toDateString(), 'cliente_id' => $cliente->id, 'uso_cfdi' => 'G03', 'metodo_pago' => $metodo, 'forma_pago' => $metodo === 'PPD' ? '99' : '03', 'moneda' => 'MXN',
            'conceptos' => [['clave_prod_serv' => '86121700', 'cantidad' => 1, 'clave_unidad' => 'E48', 'descripcion' => 'Colegiatura', 'valor_unitario' => 1000, 'objeto_imp' => '02', 'iva' => '0.16']]])
            ->assertSessionHas('factura');
    }

    public function test_bitacora_redactada_y_por_perfil(): void
    {
        $this->post('/login', ['usuario' => 'jorge.salgado', 'password' => 'mala'])->assertSessionHasErrors('usuario');
        $cap = $this->u('capturista@sifac.mx');
        $this->facturar($cap);
        $super = $this->u('super@sifac.mx');

        $this->actingAs($super)->get('/bitacora')->assertOk()->assertInertia(fn ($p) => $p->component('Bitacora/Index')
            ->where('movimientos', function ($m) {
                $frases = collect($m)->pluck('frase');

                return $frases->contains(fn ($f) => str_starts_with($f, 'Jorge') && str_contains($f, 'timbró la factura') && str_contains($f, 'UNIVERSIDAD ROBOTICA'))
                    && $frases->contains(fn ($f) => str_contains($f, 'intentó entrar con una contraseña incorrecta'));
            })
            ->where('resumen.fiscal', 1)->where('resumen.fallidos', 1));
        $this->assertSame($this->kemper->id, SysLog::where('accion', 'like', 'CFDI timbrado%')->value('empresa_id'));

        // Filtro por módulo y búsqueda
        $this->actingAs($super)->get('/bitacora?modulo=emitidos')->assertInertia(fn ($p) => $p->where('movimientos', fn ($m) => collect($m)->every(fn ($x) => $x['modulo'] === 'Facturación y registro')));
        $this->actingAs($super)->get('/bitacora?buscar=Colegiatura')->assertOk();
        $this->actingAs($super)->get('/bitacora/exportar')->assertOk()->assertDownload();

        // El capturista no entra; el administrador solo ve sus empresas
        $this->actingAs($cap)->get('/bitacora')->assertForbidden();
        $admin = $this->u('admin@sifac.mx');
        $otra = Empresa::whereNotIn('id', $admin->empresas()->pluck('empresas.id'))->first();
        if ($otra) {
            SysLog::create(['empresa_id' => $otra->id, 'modulo' => 'clientes', 'tabla' => 'clientes', 'accion' => 'Alta de cliente', 'usuario_id' => $super->id]);
            $this->actingAs($admin)->get('/bitacora')->assertInertia(fn ($p) => $p->where('movimientos', fn ($m) => collect($m)->every(fn ($x) => $x['empresa'] !== $otra->nombre_corto)));
        }
    }

    public function test_reportes(): void
    {
        $super = $this->u('super@sifac.mx');
        $this->facturar($super);
        $this->facturar($super, 'PPD');

        $this->actingAs($super)->get('/reportes')->assertOk()->assertInertia(fn ($p) => $p->component('Reportes/Index')
            ->where('resumen.facturado', 2320)->where('resumen.iva_trasladado', 320)->where('resumen.facturas', 2)->where('resumen.por_cobrar', 1160)
            ->where('clientes.0.rfc', 'URE180429TM6')->where('clientes.0.porcentaje', 100)
            ->where('cobranza.cubos.0.saldo', 1160));
        $this->actingAs($super)->get('/reportes?desde=2020-01-01&hasta=2020-01-31')->assertInertia(fn ($p) => $p->where('resumen.facturado', 0)->has('mensual', 1));
        $this->actingAs($super)->get('/reportes?desde=2026-02-01&hasta=2026-01-01')->assertSessionHasErrors('hasta');
        $this->actingAs($super)->get('/reportes/exportar')->assertOk()->assertDownload();
        $pdf = $this->actingAs($super)->get('/reportes/pdf?secciones=resumen,cobranza');
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->actingAs($super)->get('/reportes/pdf?descargar=1')->assertOk()->assertDownload();
        $this->actingAs($super)->get('/reportes/pdf?secciones=nada')->assertStatus(422);

        // Cada reporte por separado: el Excel trae solo su hoja y el PDF solo su sección
        $xls = $this->actingAs($super)->get('/reportes/exportar?seccion=clientes');
        $xls->assertOk()->assertDownload();
        $tmp = tempnam(sys_get_temp_dir(), 'rep');
        file_put_contents($tmp, $xls->streamedContent());
        $libro = IOFactory::load($tmp);
        unlink($tmp);
        $this->assertSame(['Clientes'], $libro->getSheetNames());
        $this->assertSame('URE180429TM6', $libro->getActiveSheet()->getCell('B4')->getValue());
        $this->assertStringContainsString('Clientes', $this->actingAs($super)->get('/reportes/pdf?secciones=clientes&descargar=1')->headers->get('content-disposition'));
        $this->actingAs($super)->get('/reportes/exportar?seccion=otra')->assertStatus(422);
        $this->actingAs($this->u('capturista@sifac.mx'))->get('/reportes')->assertForbidden();
    }
}
