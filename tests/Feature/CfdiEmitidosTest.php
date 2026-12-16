<?php

namespace Tests\Feature;

use App\Mail\CfdiEmitidoMail;
use App\Models\CfdiEmitido;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DatosPruebaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CfdiEmitidosTest extends TestCase
{
    use RefreshDatabase;

    private const FACTURA = 'BBBBBBBB-1111-4111-8111-000000000001';

    private const PAGO = 'BBBBBBBB-1111-4111-8111-000000000002';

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

    /** XML emitido por Kemper a un cliente del catálogo. */
    private static function emitido(array $o = []): string
    {
        return CfdiRecibidosTest::xml([...['uuid' => self::FACTURA, 'emisor' => 'EKU9003173C9', 'receptor' => 'URE180429TM6'], ...$o]);
    }

    private function subir(array $archivos): array
    {
        $files = [];
        foreach ($archivos as $nombre => $xml) {
            $ruta = tempnam(sys_get_temp_dir(), 'cfdi');
            file_put_contents($ruta, $xml);
            $files[] = new UploadedFile($ruta, $nombre, null, null, true);
        }

        return $this->actingAs($this->usuario('super@sifac.mx'))->post('/emitidos/previsualizar', ['archivos' => $files], ['Accept' => 'application/json'])->assertOk()->json();
    }

    public function test_carga_acumulativa_de_emitidos(): void
    {
        $recibido = CfdiRecibidosTest::xml(['uuid' => 'CCCCCCCC-1111-4111-8111-000000000009']); // Kemper es receptor: no va aquí
        $vista = $this->subir(['f1.xml' => self::emitido(), 'otra.xml' => $recibido, 'copia.xml' => self::emitido()]);
        $this->assertSame(['leidos' => 3, 'nuevos' => 1, 'duplicados' => 1, 'omitidos' => 1, 'errores' => 0], collect($vista['resumen'])->except('total')->all());
        $this->assertStringContainsString('CFDI recibido', collect($vista['filas'])->firstWhere('archivo', 'otra.xml')['mensaje']);

        $super = $this->usuario('super@sifac.mx');
        $this->actingAs($super)->post('/emitidos/importar', ['token' => $vista['token']])->assertRedirect('/emitidos?periodo=2026-12');
        $c = CfdiEmitido::sole();
        $this->assertSame(Cliente::where('rfc', 'URE180429TM6')->value('id'), $c->cliente_id);
        $this->assertSame('vigente', $c->estado);
        Storage::disk('local')->assertExists($c->archivo);

        // Otra vez el mismo XML: ya estaba
        $otra = $this->subir(['f1.xml' => self::emitido()]);
        $this->assertSame(0, $otra['resumen']['nuevos']);

        // La pantalla, la búsqueda por folio y el Excel
        $this->actingAs($super)->get('/emitidos?periodo=2026-12')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Emitidos/Index')->has('cfdis', 1)->where('cfdis.0.cobro_estado', 'Por cobrar'));
        $this->actingAs($super)->get('/emitidos?buscar=F-1001')->assertOk()->assertInertia(fn ($p) => $p->has('cfdis', 1));
        $this->actingAs($super)->get('/emitidos?buscar=NOEXISTE')->assertOk()->assertInertia(fn ($p) => $p->has('cfdis', 0));
        $this->actingAs($super)->get('/emitidos/exportar?periodo=2026-12')->assertOk();

        // El capturista no ve el registro
        $this->actingAs($this->usuario('capturista@sifac.mx'))->get('/emitidos')->assertForbidden();

        // Deshacer la carga
        $carga = DB::table('cargas_emitidos')->where('nuevos', 1)->value('id');
        $this->actingAs($super)->delete("/emitidos/cargas/{$carga}")->assertSessionHas('success');
        $this->assertSame(0, CfdiEmitido::count());
    }

    public function test_cobro_cancelacion_descargas_y_correo(): void
    {
        $pago = CfdiRecibidosTest::xml(['uuid' => self::PAGO, 'emisor' => 'EKU9003173C9', 'receptor' => 'URE180429TM6', 'tipo' => 'P', 'serie' => 'P', 'folio' => '1', 'metodo' => null, 'subtotal' => '0', 'total' => '0',
            'conceptos' => '<cfdi:Concepto ClaveProdServ="84111506" Cantidad="1" ClaveUnidad="ACT" Descripcion="Pago" ValorUnitario="0" Importe="0" ObjetoImp="01"/>',
            'complemento' => '<pago20:Pagos Version="2.0"><pago20:Totales MontoTotalPagos="500.00"/><pago20:Pago FechaPago="2026-12-20T12:00:00" FormaDePagoP="03" MonedaP="MXN" Monto="500.00">'
                .'<pago20:DoctoRelacionado IdDocumento="'.self::FACTURA.'" Serie="F" Folio="1001" MonedaDR="MXN" NumParcialidad="1" ImpSaldoAnt="1046.67" ImpPagado="500.00" ImpSaldoInsoluto="546.67" ObjetoImpDR="01"/>'
                .'</pago20:Pago></pago20:Pagos>']);
        $vista = $this->subir(['f.xml' => self::emitido(), 'p.xml' => $pago]);
        $super = $this->usuario('super@sifac.mx');
        $this->actingAs($super)->post('/emitidos/importar', ['token' => $vista['token']]);
        $factura = CfdiEmitido::where('uuid', self::FACTURA)->firstOrFail();
        $complemento = CfdiEmitido::where('uuid', self::PAGO)->firstOrFail();

        $det = $this->actingAs($super)->getJson("/emitidos/{$factura->id}")->assertOk()->json();
        $this->assertSame('Cobro parcial', $det['cobro_estado']);
        $this->assertEquals(546.67, $det['saldo']);
        $this->assertSame('compras@ure.example', $det['cliente']['correo']);

        // No se cancela con pagos vigentes; motivo 01 exige sustituto
        $this->actingAs($super)->post("/emitidos/{$factura->id}/cancelar", ['motivo' => '02', 'resultado' => 'cancelado'])->assertSessionHasErrors('motivo');
        $this->actingAs($super)->post("/emitidos/{$complemento->id}/cancelar", ['motivo' => '01', 'resultado' => 'cancelado'])->assertSessionHasErrors('folio_sustitucion');
        $this->actingAs($super)->post("/emitidos/{$complemento->id}/cancelar", ['motivo' => '02', 'resultado' => 'cancelado'])->assertSessionHas('success');
        $this->assertSame('Por cobrar', $this->actingAs($super)->getJson("/emitidos/{$factura->id}")->json('cobro_estado'));

        // Cancelación en proceso → el receptor la acepta
        $this->actingAs($super)->post("/emitidos/{$factura->id}/cancelar", ['motivo' => '03', 'resultado' => 'en_proceso'])->assertSessionHas('success');
        $this->assertSame('en_proceso', $factura->fresh()->estado);
        $this->actingAs($super)->post("/emitidos/{$factura->id}/cancelacion", ['resultado' => 'aceptada'])->assertSessionHas('success');
        $this->assertSame('cancelado', $factura->fresh()->estado);
        $this->assertSame(0, $factura->fresh()->signo());
        $this->actingAs($super)->post("/emitidos/{$factura->id}/cancelar", ['motivo' => '02', 'resultado' => 'cancelado'])->assertSessionHas('error');

        // PDF con sello y ZIP de XML y PDF
        $this->actingAs($super)->get("/emitidos/{$factura->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $zip = $this->actingAs($super)->get("/emitidos/descargar?que=ambos&ids={$factura->id},{$complemento->id}")->assertOk();
        $z = new \ZipArchive;
        $z->open($zip->getFile()->getPathname());
        $this->assertSame(4, $z->numFiles);
        $z->close();
        $this->actingAs($super)->get('/emitidos/descargar?que=xml&periodo=2026-12')->assertOk();

        // Correo al cliente con XML y PDF; sin correo se informa
        Mail::fake();
        $this->actingAs($super)->post('/emitidos/enviar', ['ids' => [$factura->id]])->assertSessionHas('success');
        Mail::assertSent(CfdiEmitidoMail::class, fn ($m) => $m->hasTo('compras@ure.example') && count($m->attachments()) === 2);
        $this->assertNotNull($factura->fresh()->enviado_at);
        Cliente::where('rfc', 'URE180429TM6')->update(['correo' => null]);
        $this->actingAs($super)->post('/emitidos/enviar', ['ids' => [$complemento->id]])->assertSessionHas('error');
        $this->actingAs($super)->post('/emitidos/enviar', ['ids' => [$complemento->id], 'correos' => ['pagos@cliente.example']])->assertSessionHas('success');
        Mail::assertSent(CfdiEmitidoMail::class, 2);

        // Historial y quitar
        $this->actingAs($super)->getJson("/emitidos/{$factura->id}/historial")->assertOk()->assertJsonPath('historial.0.accion', 'CFDI enviado por correo');
        $this->actingAs($super)->delete("/emitidos/{$complemento->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($complemento);
    }

    public function test_datos_de_prueba_de_emitidos(): void
    {
        $this->seed(DatosPruebaSeeder::class);
        $this->assertSame(3, CfdiEmitido::distinct()->count('empresa_id'));
        $this->assertSame(39, CfdiEmitido::count());
        $this->assertSame(3, CfdiEmitido::where('estado', 'cancelado')->whereNotNull('folio_sustitucion')->count());
        $this->assertSame(3, CfdiEmitido::where('estado', 'en_proceso')->count());
        $super = $this->usuario('super@sifac.mx');
        $ppd = CfdiEmitido::where('empresa_id', $this->kemper->id)->where('metodo_pago', 'PPD')->orderBy('fecha')->firstOrFail();
        $this->assertSame('Cobro parcial', $this->actingAs($super)->getJson("/emitidos/{$ppd->id}")->json('cobro_estado'));
        $nc = CfdiEmitido::where('empresa_id', $this->kemper->id)->where('tipo', 'E')->firstOrFail();
        $this->assertSame(-1, $nc->signo());
        $this->actingAs($super)->get('/emitidos?periodo=2026-12')->assertOk();
        $this->seed(DatosPruebaSeeder::class);
        $this->assertSame(39, CfdiEmitido::count());
    }
}
