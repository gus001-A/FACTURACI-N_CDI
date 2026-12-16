<?php

namespace Tests\Feature;

use App\Models\CuentaBancaria;
use App\Models\DiferenciaMovimiento;
use App\Models\Empresa;
use App\Models\ImportacionBanco;
use App\Models\Marcador;
use App\Models\MovimientoBancario;
use App\Models\User;
use App\Support\LectorEstadoCuenta;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ConciliacionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
    }

    private function usuario(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function cuenta(string $empresa, string $banco): CuentaBancaria
    {
        return Empresa::where('nombre_corto', $empresa)->firstOrFail()->cuentas()->where('banco', $banco)->firstOrFail();
    }

    /** Excel como lo descarga BBVA: renglones con datos de la cuenta antes de los encabezados y fechas como número de Excel. */
    public static function excelBbva(array $movs): string
    {
        $libro = new Spreadsheet;
        $h = $libro->getActiveSheet();
        $h->fromArray([['BBVA'], ['Consulta de movimientos'], ['Cuenta', '0123456789'], ['Periodo', 'Septiembre 2026'], []], null, 'A1');
        $h->fromArray(['Día', 'Concepto / Referencia', 'cargo', 'Abono', 'Saldo'], null, 'A6');
        $fila = 7;
        foreach ($movs as [$fecha, $concepto, $cargo, $abono, $saldo]) {
            $h->fromArray([FechaExcel::PHPToExcel(new \DateTime($fecha)), $concepto, $cargo ? -$cargo : null, $abono, $saldo], null, "A$fila");
            $fila++;
        }
        $ruta = tempnam(sys_get_temp_dir(), 'bbva').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    /** CSV de Banorte (Windows-1252, importes con $ y comas). */
    public static function csvBanorte(array $movs): string
    {
        $l = ['"CUENTA","FECHA DE OPERACIÓN","FECHA","REFERENCIA","DESCRIPCIÓN","COD. TRANSAC","SUCURSAL","DEPÓSITOS","RETIROS","SALDO","MOVIMIENTO","DESCRIPCIÓN DETALLADA"'];
        foreach ($movs as [$fecha, $mov, $desc, $dep, $ret, $saldo]) {
            $f = date('d/m/Y', strtotime($fecha));
            $dinero = fn ($n) => $n ? '$'.number_format($n, 2) : '$0.00';
            $l[] = "\"0123456789\",\"$f\",\"$f\",\"0109268\",\"SPEI\",\"6011\",\"0123\",\"{$dinero($dep)}\",\"{$dinero($ret)}\",\"{$dinero($saldo)}\",\"$mov\",\"$desc\"";
        }
        $ruta = tempnam(sys_get_temp_dir(), 'banorte').'.csv';
        file_put_contents($ruta, mb_convert_encoding(implode("\r\n", $l), 'Windows-1252', 'UTF-8'));

        return $ruta;
    }

    private function subir(string $ruta, string $nombre): UploadedFile
    {
        return new UploadedFile($ruta, $nombre, null, null, true);
    }

    public function test_lee_excel_de_bbva_con_renglones_previos_y_valida_saldos(): void
    {
        $ruta = self::excelBbva([
            ['2026-09-03', 'SPEI RECIBIDO PAYCLIP GANANCIAS CLIP', 0, 337.30, 10337.30],
            ['2026-09-01', 'SPEI RECIBIDO SANATORIO HENRI DUNA FACT 1543', 0, 80094.57, 10000.00],
        ]);
        $r = LectorEstadoCuenta::leer($ruta, 'xlsx');

        // Cada dato se reconoció por su encabezado, sin configurar nada
        $this->assertSame(['Día', 'Concepto / Referencia', 'Abono', 'cargo', 'Saldo'], [$r['mapeo']['fecha'], $r['mapeo']['concepto'], $r['mapeo']['deposito'], $r['mapeo']['retiro'], $r['mapeo']['saldo']]);
        $this->assertSame(6, $r['fila_encabezado']);
        $this->assertCount(2, $r['movimientos']);
        $this->assertSame('2026-09-03', $r['movimientos'][0]['fecha']);
        $this->assertSame(337.30, $r['movimientos'][0]['deposito']);
        $this->assertSame([], $r['avisos']); // los saldos cuadran (orden descendente)
    }

    public function test_lee_csv_de_banorte_en_windows_1252(): void
    {
        $ruta = self::csvBanorte([
            ['2026-09-01', '10395', 'SPEI RECIBIDO DEL CLIENTE SANATORIO', 80094.57, 0, 90094.57],
            ['2026-09-02', '10396', 'COMISIÓN POR MANEJO DE CUENTA', 0, 1250.50, 88844.07],
        ]);
        $r = LectorEstadoCuenta::leer($ruta, 'csv', 'banorte-septiembre.csv');

        $this->assertSame('Banorte', $r['banco']); // reconocido por el nombre del archivo
        $this->assertSame('COMISIÓN POR MANEJO DE CUENTA', $r['movimientos'][1]['concepto']); // descripción detallada, acentos correctos
        $this->assertSame('10396', $r['movimientos'][1]['movimiento']);
        $this->assertSame(1250.50, $r['movimientos'][1]['retiro']);
        $this->assertSame([], $r['avisos']);
    }

    public function test_importacion_generica_con_importe_con_signo_y_fechas_de_texto(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'otro').'.csv';
        file_put_contents($ruta, "Estado de cuenta Santander\n\nFecha;Descripción;Importe;Saldo\n05-sep-2026;Depósito en efectivo;1.500,00;1.500,00\n06/09/2026;Pago tarjeta;-250,75;1.249,25\n31/02/2026;Renglón con fecha imposible;10,00;1.259,25\n;Saldo final;;1.259,25\n");
        $r = LectorEstadoCuenta::leer($ruta, 'csv');

        $this->assertSame('Santander', $r['banco']); // reconocido en los renglones de arriba de los encabezados
        $this->assertCount(3, $r['movimientos']); // el renglón de saldo final se omite
        $this->assertSame(['2026-09-05', 1500.0, 0.0], [$r['movimientos'][0]['fecha'], $r['movimientos'][0]['deposito'], $r['movimientos'][0]['retiro']]);
        $this->assertSame(250.75, $r['movimientos'][1]['retiro']);
        $this->assertStringContainsString('Fecha no válida', $r['movimientos'][2]['error']);
    }

    public function test_fechas_mes_dia_de_bancos_extranjeros(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'usd').'.csv';
        file_put_contents($ruta, "Date,Description,Debit,Credit,Balance\n09/02/2026,WIRE IN,,500.00,1500.00\n09/15/2026,FEE,25.00,,1475.00\n");
        $r = LectorEstadoCuenta::leer($ruta, 'csv');

        $this->assertSame(['2026-09-02', '2026-09-15'], array_column($r['movimientos'], 'fecha')); // el 15 delata que es mes/día
        $this->assertSame([500.0, 25.0], [$r['movimientos'][0]['deposito'], $r['movimientos'][1]['retiro']]);
    }

    public function test_vista_previa_importacion_y_reimportacion_sin_duplicar_ni_perder_avance(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $cuenta = $this->cuenta('Xenon', 'Banorte');
        $primero = self::csvBanorte([
            ['2026-09-01', '1', 'SPEI CLIENTE A', 1000, 0, 1000],
            ['2026-09-02', '2', 'COMISION', 0, 50, 950],
        ]);

        $prev = $this->actingAs($super)->post('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => $this->subir($primero, 'banorte-sep.csv')])
            ->assertOk()->assertJsonPath('banco', 'Banorte')->assertJsonPath('resumen.nuevos', 2)->json();
        $this->actingAs($super)->post('/conciliacion/importar', ['cuenta_id' => $cuenta->id, 'token' => $prev['token'], 'nombre' => 'banorte-sep.csv'])
            ->assertRedirect("/conciliacion?empresa={$cuenta->empresa_id}&cuenta={$cuenta->id}")->assertSessionHas('success');
        $this->assertSame(2, MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->count());
        Storage::disk('local')->assertExists("estados/{$cuenta->empresa_id}/{$prev['token']}"); // se conserva el original

        // Se concilia un movimiento
        $mov = MovimientoBancario::where('concepto', 'SPEI CLIENTE A')->first();
        $clip = Marcador::where('nombre', 'Clip')->first();
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$mov->id}", ['marcador_id' => $clip->id, 'factura' => ' A-564 ', 'observacion' => ''])
            ->assertOk()->assertJsonPath('estado', 'proceso')->assertJsonPath('factura', 'A-564')->assertJsonPath('observacion', null);

        // Segundo archivo que se traslapa: un movimiento repetido y uno nuevo
        $segundo = self::csvBanorte([
            ['2026-09-02', '2', 'COMISION', 0, 50, 950],
            ['2026-09-01', '1', 'SPEI CLIENTE A', 1000, 0, 1000],
            ['2026-09-03', '3', 'SPEI CLIENTE B', 500, 0, 1450],
        ]);
        $prev = $this->actingAs($super)->post('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => $this->subir($segundo, 'banorte-sep-2.csv')])
            ->assertJsonPath('resumen.nuevos', 1)->assertJsonPath('resumen.repetidos', 2)->json();
        $this->actingAs($super)->post('/conciliacion/importar', ['cuenta_id' => $cuenta->id, 'token' => $prev['token'], 'nombre' => 'banorte-sep-2.csv']);

        $this->assertSame(3, MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->count());
        $mov->refresh();
        $this->assertSame([$clip->id, 'A-564'], [$mov->marcador_id, $mov->factura]); // el avance se conserva

        // Con movimientos conciliados la primera importación no se puede deshacer; la segunda sí
        $imps = ImportacionBanco::orderBy('id')->get();
        $this->actingAs($super)->delete("/conciliacion/importaciones/{$imps[0]->id}")->assertSessionHas('error');
        $this->actingAs($super)->delete("/conciliacion/importaciones/{$imps[1]->id}")->assertSessionHas('success');
        $this->assertSame(2, MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->count());

        // Pantalla, CSV y resumen
        $this->actingAs($super)->get("/conciliacion?empresa={$cuenta->empresa_id}&cuenta={$cuenta->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Conciliacion/Index')->has('movimientos', 2)->where('seleccion.cuenta', $cuenta->id));
        $xlsx = $this->actingAs($super)->get("/conciliacion/exportar?cuenta={$cuenta->id}")->assertOk()->streamedContent();
        $ruta = tempnam(sys_get_temp_dir(), 'xl');
        file_put_contents($ruta, $xlsx);
        $filas = IOFactory::load($ruta)->getActiveSheet()->toArray(null, true, false);
        unlink($ruta);
        $this->assertSame('Fecha', $filas[3][0]);
        $this->assertSame(['1', 'SPEI CLIENTE A', '0109268', 1000.0, null, 1000.0, null, 'A-564', 'Clip', null, 'En proceso'], array_slice($filas[4], 1, 11));
        // Con filtros de la barra: el estado «Autorizado» no trae ninguno
        $vacio = $this->actingAs($super)->get("/conciliacion/exportar?cuenta={$cuenta->id}&estado=autorizado&periodo=2026-09")->assertOk()->streamedContent();
        $ruta = tempnam(sys_get_temp_dir(), 'xl');
        file_put_contents($ruta, $vacio);
        $this->assertNull(IOFactory::load($ruta)->getActiveSheet()->getCell('C5')->getValue());
        unlink($ruta);
        $pdf = $this->actingAs($super)->get("/conciliacion/resumen?cuenta={$cuenta->id}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString('attachment', $this->actingAs($super)->get("/conciliacion/resumen?cuenta={$cuenta->id}&descargar=1")->headers->get('Content-Disposition'));
    }

    /** Ejemplo de la especificación: se importa del 1 al 15 y luego del 1 al 25. */
    public function test_importacion_acumulativa_respeta_lo_capturado_y_alerta_diferencias(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $cuenta = $this->cuenta('Kemper', 'BBVA Bancomer');
        $importar = function (array $movs, string $nombre) use ($super, $cuenta) {
            $prev = $this->actingAs($super)->post('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => $this->subir(self::excelBbva($movs), $nombre)])->assertOk()->json();
            $this->actingAs($super)->post('/conciliacion/importar', ['cuenta_id' => $cuenta->id, 'token' => $prev['token'], 'nombre' => $nombre]);

            return $prev['resumen'];
        };

        // Del 1 al 15 (dos abonos iguales el mismo día: se distinguen por su concepto)
        $quincena = [
            ['2026-09-15', 'PAGO PROVEEDOR', 300, 0, 1900],
            ['2026-09-10', 'SPEI CLIENTE B', 0, 500, 2200],
            ['2026-09-10', 'SPEI CLIENTE A', 0, 500, 1700],
            ['2026-09-01', 'DEPOSITO INICIAL', 0, 1200, 1200],
        ];
        $this->assertSame(4, $importar($quincena, 'del-1-al-15.xlsx')['nuevos']);

        // Se concilia y autoriza un movimiento
        $a = MovimientoBancario::where('concepto', 'SPEI CLIENTE A')->first();
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$a->id}", ['folio' => 'a-15', 'marcador_id' => Marcador::first()->id])->assertJsonPath('folio', 'A-00015'); // se normaliza al folio de la nota del giro
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$a->id}", ['estado' => 'autorizado'])->assertJsonPath('estado', 'autorizado')->assertJsonPath('autorizado_por', $super->name);
        // Autorizado: no se edita hasta regresarlo a «En proceso»
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$a->id}", ['factura' => 'X-1'])->assertStatus(422)->assertJsonValidationErrors('estado');

        // Del 1 al 25, en orden ascendente; el concepto del 15 cambió en el banco y ya no viene el depósito inicial
        $mes = [
            ['2026-09-10', 'SPEI CLIENTE A', 0, 500, 1700],
            ['2026-09-10', 'SPEI CLIENTE B', 0, 500, 2200],
            ['2026-09-15', 'PAGO PROVEEDOR FACT 88', 300, 0, 1900],
            ['2026-09-20', 'SPEI CLIENTE C', 0, 800, 2700],
            ['2026-09-25', 'COMISION', 50, 0, 2650],
        ];
        $r = $importar($mes, 'del-1-al-25.xlsx');
        $this->assertSame([2, 2, 1], [$r['nuevos'], $r['repetidos'], $r['diferencias']]);

        $this->assertSame(6, MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->count()); // 4 + 2 nuevos: el depósito inicial no se borró
        $a->refresh();
        $this->assertSame(['A-00015', 'autorizado', $super->id], [$a->folio, $a->estado, $a->autorizado_por]); // se respetó lo capturado
        $pago = MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->whereDate('fecha', '2026-09-15')->first();
        $this->assertSame('PAGO PROVEEDOR', $pago->concepto); // no se sobrescribió
        $dif = DiferenciaMovimiento::where('movimiento_bancario_id', $pago->id)->sole();
        $this->assertSame(['concepto'], $dif->campos);

        // La misma diferencia no se vuelve a reportar si se sube otra vez el archivo
        $this->assertSame(0, $importar($mes, 'del-1-al-25-otra-vez.xlsx')['diferencias']);

        // Revisión manual: se aplican los datos del archivo y la conciliación se conserva
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$pago->id}", ['observacion' => 'Revisar con proveedor']);
        $this->actingAs($super)->put("/conciliacion/diferencias/{$dif->id}", ['accion' => 'aplicar'])->assertSessionHas('success');
        $pago->refresh();
        $this->assertSame(['PAGO PROVEEDOR FACT 88', 'Revisar con proveedor'], [$pago->concepto, $pago->observacion]);
        $this->assertSame('aplicado', $dif->fresh()->estado);
        $this->assertSame(0, $importar($mes, 'del-1-al-25-tercera.xlsx')['diferencias']); // ya coincide

        // Historial del movimiento con usuario, fecha y hora
        $h = $this->actingAs($super)->getJson("/conciliacion/movimientos/{$a->id}")->assertOk()->json('historial');
        $this->assertSame('Autorización', $h[0]['accion']);
        $this->assertStringContainsString('Estado: En proceso → Autorizado', $h[0]['detalle']);
        $this->assertSame($super->name, $h[0]['usuario']);
    }

    /** Punto 9: tres estados, «En proceso» al registrar una observación, autorizar con documentación y registro de quién y cuándo. */
    public function test_estados_de_los_movimientos(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $cuenta = $this->cuenta('Kemper', 'BBVA Bancomer');
        $prev = $this->actingAs($super)->post('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => $this->subir(self::excelBbva([
            ['2026-09-02', 'COMISION', 50, 0, 950], ['2026-09-01', 'DEPOSITO', 0, 1000, 1000],
        ]), 'sep.xlsx')])->json();
        $this->actingAs($super)->post('/conciliacion/importar', ['cuenta_id' => $cuenta->id, 'token' => $prev['token'], 'nombre' => 'sep.xlsx']);
        [$dep, $com] = MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->orderBy('fecha')->get()->all();
        $this->assertSame(['pendiente', 'pendiente'], [$dep->estado, $com->estado]); // al importar

        // Sin documentación no se autoriza
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$com->id}", ['estado' => 'autorizado'])->assertStatus(422)->assertJsonValidationErrors('estado');
        // Al registrar una observación empieza su revisión
        $this->actingAs($super)->putJson("/conciliacion/movimientos/{$com->id}", ['observacion' => 'Comisión mensual del banco'])->assertJsonPath('estado', 'proceso');
        $r = $this->actingAs($super)->putJson("/conciliacion/movimientos/{$com->id}", ['estado' => 'autorizado'])->assertOk();
        $this->assertSame($super->name, $r->json('autorizado_por'));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $r->json('autorizado')); // fecha y hora

        // Una nueva importación no le cambia el estado
        $prev = $this->actingAs($super)->post('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => $this->subir(self::excelBbva([
            ['2026-09-03', 'SPEI', 0, 200, 1150], ['2026-09-02', 'COMISION', 50, 0, 950], ['2026-09-01', 'DEPOSITO', 0, 1000, 1000],
        ]), 'sep-2.xlsx')])->json();
        $this->actingAs($super)->post('/conciliacion/importar', ['cuenta_id' => $cuenta->id, 'token' => $prev['token'], 'nombre' => 'sep-2.xlsx']);
        $this->assertSame(['pendiente', 'autorizado'], [$dep->fresh()->estado, $com->fresh()->estado]);
    }

    public function test_resumen_contable_con_saldos_estados_y_cuentas(): void
    {
        $super = $this->usuario('super@sifac.mx');
        $cuenta = $this->cuenta('Kemper', 'BBVA Bancomer');
        // Archivo en orden descendente, como lo entrega BBVA: saldo inicial 500, final 1,450
        $prev = $this->actingAs($super)->post('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => $this->subir(self::excelBbva([
            ['2026-09-20', 'COMISION', 50, 0, 1450], ['2026-09-10', 'SPEI CLIENTE', 0, 400, 1500], ['2026-09-01', 'DEPOSITO', 0, 600, 1100], ['2026-08-28', 'AGOSTO', 0, 100, 500],
        ]), 'sep.xlsx')])->json();
        $this->actingAs($super)->post('/conciliacion/importar', ['cuenta_id' => $cuenta->id, 'token' => $prev['token'], 'nombre' => 'sep.xlsx']);

        $resumen = fn (array $q) => (new Parser)->parseContent(
            $this->actingAs($super)->get('/conciliacion/resumen?'.http_build_query(['cuenta' => $cuenta->id, ...$q]))->assertOk()->getContent()
        )->getText();

        $t = preg_replace('/\s+/', ' ', $resumen(['desde' => '2026-09-01', 'hasta' => '2026-09-30']));
        $this->assertStringContainsString('Resumen contable', $t);
        $this->assertStringContainsString('$500.00', $t);    // saldo inicial de septiembre (antes del depósito de 600)
        $this->assertStringContainsString('$1,450.00', $t);  // saldo final bancario
        $this->assertStringContainsString('$1,000.00', $t);  // abonos del periodo (600 + 400); el de agosto queda fuera
        $this->assertStringContainsString('Totales por cuenta bancaria', $t);
        $this->assertStringContainsString('Pendiente', $t);

        $todas = preg_replace('/\s+/', ' ', $resumen(['alcance' => 'empresa']));
        $this->assertStringContainsString('Todas las cuentas', $todas);
        $this->assertSame(2, substr_count($todas, 'BBVA Bancomer ·')); // las dos cuentas de Kemper
    }

    public function test_archivo_sin_encabezados_reconocibles(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'x').'.csv';
        file_put_contents($ruta, "nombre,edad\nAna,30\n");
        $cuenta = $this->cuenta('Kemper', 'BBVA Bancomer');
        $this->actingAs($this->usuario('super@sifac.mx'))->postJson('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => $this->subir($ruta, 'lista.csv')])
            ->assertStatus(422)->assertJsonValidationErrors('archivo');
        $this->actingAs($this->usuario('super@sifac.mx'))->postJson('/conciliacion/previsualizar', ['cuenta_id' => $cuenta->id, 'archivo' => UploadedFile::fake()->create('estado.pdf', 10)])
            ->assertStatus(422)->assertJsonValidationErrors('archivo');
    }

    public function test_permisos(): void
    {
        $cuenta = $this->cuenta('Kemper', 'BBVA Bancomer');
        // El capturista no concilia
        $jorge = $this->usuario('capturista@sifac.mx');
        $this->actingAs($jorge)->get('/conciliacion')->assertForbidden();
        $this->actingAs($jorge)->get("/conciliacion/exportar?cuenta={$cuenta->id}")->assertForbidden();

        // El administrador concilia; ya no hay formatos de banco que configurar
        $admin = $this->usuario('admin@sifac.mx');
        $this->actingAs($admin)->get('/conciliacion')->assertOk()->assertInertia(fn ($p) => $p->missing('formatos'));
        $this->actingAs($admin)->post('/conciliacion/formatos', ['nombre' => 'X'])->assertNotFound();
    }
}
