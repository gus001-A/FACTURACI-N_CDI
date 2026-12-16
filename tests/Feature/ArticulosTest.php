<?php

namespace Tests\Feature;

use App\Models\Articulo;
use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Models\User;
use App\Support\ImportadorArticulos;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ArticulosTest extends TestCase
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

    private function usuario(string $email, ?Empresa $empresa = null): User
    {
        $u = User::where('email', $email)->firstOrFail();
        $u->forceFill(['empresa_activa_id' => ($empresa ?? $this->kemper)->id])->save();

        return $u->fresh();
    }

    private function datos(array $extra = []): array
    {
        return [
            'tipo' => 'servicio', 'codigo' => '', 'descripcion' => 'Consulta  de medicina general', 'clave_prod_serv' => '85121502', 'clave_unidad' => 'E48',
            'unidad' => 'Consulta', 'precio' => 580, 'precio_con_iva' => true, 'objeto_imp' => '02', 'iva' => '0.16', 'giro_id' => null, ...$extra,
        ];
    }

    public function test_alta_con_precio_con_iva_codigo_consecutivo_y_edicion(): void
    {
        $admin = $this->usuario('admin@sifac.mx');
        $this->actingAs($admin)->post('/articulos', $this->datos())->assertSessionHas('success');
        $this->actingAs($admin)->post('/articulos', $this->datos(['descripcion' => 'Paracetamol 500 mg', 'tipo' => 'producto', 'clave_unidad' => 'XBX', 'precio' => 65,
            'precio_con_iva' => false, 'iva' => '0.00', 'lote' => 'L2301', 'caducidad' => '2027-06-30', 'detalle' => 'Analgésico']))->assertSessionHas('success');

        [$consulta, $para] = Articulo::orderBy('id')->get()->all();
        $this->assertSame(['ART-0001', 'ART-0002'], [$consulta->codigo, $para->codigo]);
        $this->assertSame('Consulta de medicina general', $consulta->descripcion);
        $this->assertSame(500.0, $consulta->precio); // 580 con IVA → 500 sin IVA
        $this->assertSame(580.0, $consulta->precioConIva());
        $this->assertSame(['L2301', '2027-06-30', 'Analgésico'], [$para->lote, $para->caducidad->toDateString(), $para->detalle]);

        // Código repetido, clave SAT mal formada y unidad que no existe
        $this->actingAs($admin)->post('/articulos', $this->datos(['codigo' => 'art-0001', 'clave_prod_serv' => '123', 'clave_unidad' => 'ZZZ']))
            ->assertSessionHasErrors(['codigo', 'clave_prod_serv', 'clave_unidad']);
        // No objeto de impuesto: se guarda sin IVA
        $this->actingAs($admin)->put("/articulos/{$consulta->id}", $this->datos(['objeto_imp' => '01', 'precio' => 450]))->assertSessionHas('success');
        $this->assertSame(['exento', 450.0, 450.0], [$consulta->fresh()->iva, $consulta->fresh()->precio, $consulta->fresh()->precioConIva()]);

        $this->actingAs($admin)->get('/articulos')->assertOk()->assertInertia(fn ($p) => $p->component('Articulos/Index')->has('articulos', 2)
            ->where('siguienteCodigo', 'ART-0003')->where('articulos.0.producto_sat', 'Servicios de consulta de médicos de atención primaria'));
        $this->assertSame(1, count($this->actingAs($admin)->getJson('/articulos/sat/productos?q=laboratorios')->json('resultados')));
        $this->assertSame('85121800', $this->actingAs($admin)->getJson('/articulos/sat/productos?q=851218')->json('resultados.0.clave'));
    }

    public function test_desactivar_eliminar_permisos_y_uso_en_notas(): void
    {
        $admin = $this->usuario('admin@sifac.mx');
        $this->actingAs($admin)->post('/articulos', $this->datos());
        $art = Articulo::sole();

        // En notas de venta se ofrece con su precio al cliente y el concepto queda ligado al artículo
        $this->actingAs($admin)->get('/notas')->assertInertia(fn ($p) => $p->where('articulos.0.precio', 580)->where('puedeArticulos', true));
        $this->actingAs($admin)->post('/notas', ['giro_id' => $this->kemper->giros()->first()->id, 'fecha' => now()->toDateString(), 'forma_pago' => '01',
            'conceptos' => [['articulo_id' => $art->id, 'cantidad' => 1, 'descripcion' => $art->descripcion, 'precio' => 580]]])->assertSessionHas('success');
        $this->assertSame($art->id, NotaVenta::sole()->conceptos->first()->articulo_id);
        $this->actingAs($admin)->get('/articulos')->assertInertia(fn ($p) => $p->where('articulos.0.usos', 1));

        // Inactivo: ya no se ofrece en las notas
        $this->actingAs($admin)->put("/articulos/{$art->id}/estado")->assertSessionHas('success');
        $this->actingAs($admin)->get('/notas')->assertInertia(fn ($p) => $p->has('articulos', 0));

        // El capturista da de alta pero no elimina; en una empresa sin permiso no entra
        $cap = User::where('email', 'capturista@sifac.mx')->firstOrFail();
        $suya = $cap->empresas()->first();
        $cap = $this->usuario('capturista@sifac.mx', $suya);
        $this->actingAs($cap)->post('/articulos', $this->datos())->assertSessionHas('success');
        $this->actingAs($cap)->delete('/articulos/'.Articulo::where('created_by', $cap->id)->sole()->id)->assertForbidden();
        if ($suya->id !== $this->kemper->id) {
            $this->actingAs($cap)->put("/articulos/{$art->id}", $this->datos())->assertForbidden();
        }

        $this->actingAs($admin)->delete("/articulos/{$art->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($art);
        $this->assertNotNull(NotaVenta::sole()->conceptos->first()->articulo_id); // la nota conserva su concepto
    }

    public function test_carga_masiva_desde_excel(): void
    {
        $super = $this->usuario('super@sifac.mx');
        // Plantilla
        $pl = $this->actingAs($super)->get('/articulos/plantilla')->assertOk();
        $this->assertStringContainsString('plantilla-articulos', $pl->headers->get('Content-Disposition'));

        // Un artículo que ya existe por código se actualiza
        $this->actingAs($super)->post('/articulos', $this->datos(['codigo' => 'LAB-01', 'descripcion' => 'Biometría', 'precio' => 100]));

        $libro = ImportadorArticulos::plantilla();
        $h = $libro->getSheet(0);
        $h->fromArray([
            ['Paracetamol 500 mg caja', 'Bienes', 'caja', 65, '0%', 'L2301', '30/06/2027', 'Analgésico', '', '', ''],
            ['Biometría hemática', 'Servicio', 'estudio', 180, '0%', '', '', '', 'LAB-01', '85121800', 'E48'],
            ['Amoxicilina 500 mg', '', 'pieza', '1,160.00', '16%', '', '', 'Antibiótico', '', '', ''],
            ['Sin precio', 'Bienes', 'caja', '', '', '', '', '', '', '', ''],
            ['Caducidad mala', 'Bienes', 'caja', 10, '0%', '', '31/02/2027', '', '', '', ''],
            ['Paracetamol 500 mg caja', 'Bienes', 'caja', 70, '0%', '', '', '', '', '', ''],
            ['', '', '', '', '', '', '', '', '', '', ''],
        ], null, 'A2', true);
        $ruta = tempnam(sys_get_temp_dir(), 'art').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        $prev = $this->actingAs($super)->post('/articulos/importar/previsualizar', ['empresa_id' => $this->kemper->id,
            'archivo' => new UploadedFile($ruta, 'articulos.xlsx', null, null, true)])->assertOk()->json();
        $this->assertSame(['leidos' => 6, 'nuevos' => 2, 'actualiza' => 1, 'errores' => 3, 'avisos' => 5], $prev['resumen']);
        $f = collect($prev['filas'])->keyBy('fila');
        $this->assertEquals(['XBX', '01010101', 65.0, '0.00', '2027-06-30'], [$f[2]['clave_unidad'], $f[2]['clave_prod_serv'], $f[2]['precio_iva'], $f[2]['iva'], $f[2]['caducidad']]);
        $this->assertSame(['actualiza', 'E48'], [$f[3]['situacion'], $f[3]['clave_unidad']]);
        $this->assertEquals(['producto', 'H87', 1000], [$f[4]['tipo'], $f[4]['clave_unidad'], $f[4]['precio']]); // 1,160 con IVA → 1,000
        $this->assertSame('Precio no válido', $f[5]['errores'][0]);
        $this->assertStringContainsString('Caducidad', $f[6]['errores'][0]);
        $this->assertStringContainsString('Repetido', $f[7]['errores'][0]);

        $this->actingAs($super)->post('/articulos/importar', ['token' => $prev['token'], 'empresa_id' => $this->kemper->id])->assertSessionHas('success');
        $this->assertSame(3, Articulo::where('empresa_id', $this->kemper->id)->count());
        $lab = Articulo::where('codigo', 'LAB-01')->sole();
        $this->assertSame(['Biometría hemática', 180.0, '85121800', '0.00'], [$lab->descripcion, $lab->precio, $lab->clave_prod_serv, $lab->iva]);
        $this->assertSame('Analgésico', Articulo::where('descripcion', 'Paracetamol 500 mg caja')->sole()->detalle);
        // El token es de un solo uso
        $this->actingAs($super)->post('/articulos/importar', ['token' => $prev['token'], 'empresa_id' => $this->kemper->id])->assertStatus(422);

        // Segunda carga eligiendo omitir los que ya existen: no cambia nada
        Articulo::where('codigo', 'LAB-01')->update(['precio' => 999]);
        $prev2 = $this->actingAs($super)->post('/articulos/importar/previsualizar', ['empresa_id' => $this->kemper->id,
            'archivo' => new UploadedFile($ruta, 'articulos.xlsx', null, null, true)])->json();
        unlink($ruta);
        $this->assertSame(['nuevos' => 0, 'actualiza' => 3], ['nuevos' => $prev2['resumen']['nuevos'], 'actualiza' => $prev2['resumen']['actualiza']]);
        $this->actingAs($super)->post('/articulos/importar', ['token' => $prev2['token'], 'empresa_id' => $this->kemper->id, 'existentes' => 'omitir'])->assertSessionHas('success');
        $this->assertEquals(999, Articulo::where('codigo', 'LAB-01')->sole()->precio);

        // Bitácora: usuario, fecha y hora de cada carga
        $bit = $this->actingAs($super)->getJson('/articulos/importaciones')->assertOk()->json('importaciones');
        $this->assertCount(2, $bit);
        $this->assertSame(['omitir', 3, 0, 3, 'Súper'], [$bit[0]['existentes'], $bit[0]['omitidos'], $bit[0]['nuevos'], $bit[0]['errores'], mb_substr($bit[0]['usuario'], 0, 5)]);
        $this->assertSame(['actualizar', 2, 1, 'articulos.xlsx'], [$bit[1]['existentes'], $bit[1]['nuevos'], $bit[1]['actualizados'], $bit[1]['archivo']]);

        // Archivo sin los encabezados de la plantilla
        $otro = tempnam(sys_get_temp_dir(), 'art').'.csv';
        file_put_contents($otro, "Nombre;Cantidad\nX;1\n");
        $this->actingAs($super)->post('/articulos/importar/previsualizar', ['empresa_id' => $this->kemper->id, 'archivo' => new UploadedFile($otro, 'otro.csv', null, null, true)])
            ->assertSessionHasErrors('archivo');
        unlink($otro);
        $this->assertNotNull(IOFactory::class);
    }
}
