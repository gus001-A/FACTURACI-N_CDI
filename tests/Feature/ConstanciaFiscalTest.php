<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\ConstanciaFiscal;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/** Constancias de ejemplo con la estructura de la del SAT y RFC de prueba publicados por el SAT. */
class ConstanciaFiscalTest extends TestCase
{
    use RefreshDatabase;

    private function moral(): string
    {
        return <<<'HTML'
<p>CÉDULA DE IDENTIFICACIÓN FISCAL</p><p>CONSTANCIA DE SITUACIÓN FISCAL</p>
<p>idCIF: 12345678901</p><p>Lugar y Fecha de Emisión CUERNAVACA, MORELOS A 10 DE DICIEMBRE DE 2026</p>
<p>Datos de Identificación del Contribuyente:</p>
<p>RFC: URE180429TM6</p>
<p>Denominación/Razón Social: UNIVERSIDAD ROBOTICA ESPAÑOLA</p>
<p>Régimen Capital: SOCIEDAD CIVIL</p>
<p>Nombre Comercial:</p>
<p>Fecha inicio de operaciones: 29 DE ABRIL DE 2018</p>
<p>Estatus en el padrón: ACTIVO</p>
<p>Fecha de último cambio de estado: 29 DE ABRIL DE 2018</p>
<p>Datos del domicilio registrado</p>
<p>Código Postal:64000 Tipo de Vialidad: AVENIDA</p>
<p>Nombre de Vialidad: CONSTITUCION Número Exterior: 400</p>
<p>Número Interior: Nombre de la Colonia: MONTERREY CENTRO</p>
<p>Nombre de la Localidad: MONTERREY Nombre del Municipio o Demarcación Territorial: MONTERREY</p>
<p>Nombre de la Entidad Federativa: NUEVO LEON Entre Calle: ZARAGOZA</p>
<p>Y Calle: JUAREZ</p>
<p>Correo Electrónico: contacto@ure.example Tel. Fijo Lada: 81 Número: 83451234</p><p>Tel. Movil Lada: 81 Número: 18765432</p>
<p>Actividades Económicas:</p><p>Orden Actividad Económica Porcentaje Fecha Inicio Fecha Fin</p><p>1 Escuelas de educación superior 100 29/04/2018</p>
<p>Regímenes:</p><p>Régimen Fecha Inicio Fecha Fin</p><p>Régimen General de Ley Personas Morales 29/04/2018</p>
<p>Obligaciones:</p><p>Declaración anual de ISR 29/04/2018</p>
HTML;
    }

    private function fisica(): string
    {
        return <<<'HTML'
<p>CONSTANCIA DE SITUACIÓN FISCAL</p>
<p>RFC: FUNK671228PH6</p><p>CURP: FUNK671228MDFNLR00</p>
<p>Nombre (s): KARLA</p><p>Primer Apellido: FUENTE</p><p>Segundo Apellido: NOLASCO</p>
<p>Fecha inicio de operaciones: 01 DE ENERO DE 2010</p><p>Estatus en el padrón: ACTIVO</p>
<p>Código Postal:01160 Tipo de Vialidad: CALLE</p><p>Nombre de Vialidad: CEDROS Número Exterior: 12</p>
<p>Número Interior: 3 Nombre de la Colonia: BOSQUE</p>
<p>Nombre de la Localidad: CIUDAD DE MEXICO Nombre del Municipio o Demarcación Territorial: ALVARO OBREGON</p>
<p>Nombre de la Entidad Federativa: CIUDAD DE MEXICO Entre Calle:</p>
<p>Correo Electrónico: KARLA@CORREO.EXAMPLE</p>
<p>Regímenes:</p><p>Régimen Fecha Inicio Fecha Fin</p>
<p>Régimen de Incorporación Fiscal 01/01/2014 31/12/2021</p>
<p>Régimen de las Personas Físicas con Actividades Empresariales y Profesionales 01/01/2010</p>
<p>Régimen de Arrendamiento 01/06/2020</p>
<p>Obligaciones:</p>
HTML;
    }

    private function pdf(string $cuerpo): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'csf').'.pdf';
        file_put_contents($ruta, Pdf::loadHTML('<html><body style="font-family: DejaVu Sans">'.$cuerpo.'</body></html>')->output());

        return new UploadedFile($ruta, 'constancia.pdf', 'application/pdf', null, true);
    }

    public function test_lee_persona_moral_desde_pdf(): void
    {
        $d = ConstanciaFiscal::desdeArchivo($this->pdf($this->moral())->getRealPath());

        $this->assertSame('URE180429TM6', $d['rfc']);
        $this->assertSame('moral', $d['persona']);
        $this->assertSame('UNIVERSIDAD ROBOTICA ESPAÑOLA', $d['razon_social']);
        $this->assertNull($d['nombre_comercial']);
        $this->assertSame('601', $d['regimen_fiscal']);
        $this->assertSame('64000', $d['codigo_postal']);
        $this->assertSame('AVENIDA CONSTITUCION', $d['calle']);
        $this->assertSame('400', $d['num_exterior']);
        $this->assertNull($d['num_interior']);
        $this->assertSame('MONTERREY CENTRO', $d['colonia']);
        $this->assertSame('MONTERREY', $d['municipio']);
        $this->assertSame('Nuevo León', $d['estado']);
        $this->assertSame('Entre ZARAGOZA y JUAREZ', $d['referencia']);
        $this->assertSame('12345678901', $d['id_cif']);
        $this->assertSame('ACTIVO', $d['estatus']);
        $this->assertSame('contacto@ure.example', $d['correo']);
        $this->assertSame(['8183451234', '8118765432'], [$d['telefono'], $d['celular']]);
    }

    public function test_lee_persona_fisica_con_varios_regimenes(): void
    {
        $d = ConstanciaFiscal::desdeArchivo($this->pdf($this->fisica())->getRealPath());

        $this->assertSame('KARLA FUENTE NOLASCO', $d['razon_social']);
        // El de Incorporación Fiscal ya terminó (tiene fecha de fin): no se ofrece
        $this->assertSame(['612', '606'], $d['regimenes']);
        $this->assertSame('612', $d['regimen_fiscal']);
        $this->assertSame('CEDROS', $d['calle']);
        $this->assertSame('3', $d['num_interior']);
        $this->assertSame('Ciudad de México', $d['estado']);
        $this->assertSame('karla@correo.example', $d['correo']);
        $this->assertNull($d['referencia']);
    }

    public function test_estados_con_nombre_largo(): void
    {
        $this->assertSame('Veracruz', ConstanciaFiscal::estado('VERACRUZ DE IGNACIO DE LA LLAVE'));
        $this->assertSame('Michoacán', ConstanciaFiscal::estado('MICHOACAN DE OCAMPO'));
        $this->assertSame('Estado de México', ConstanciaFiscal::estado('MEXICO'));
        $this->assertSame('Coahuila', ConstanciaFiscal::estado('COAHUILA DE ZARAGOZA'));
    }

    public function test_rechaza_documentos_que_no_son_constancia(): void
    {
        $this->expectException(RuntimeException::class);
        ConstanciaFiscal::desdeTexto(str_repeat('Factura de compra de material de oficina. ', 5));
    }

    public function test_endpoint_devuelve_datos_y_valida_el_archivo(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        $this->seed(DatabaseSeeder::class);
        $super = User::where('email', 'super@sifac.mx')->first();

        $this->actingAs($super)->postJson('/clientes/constancia', ['archivo' => $this->pdf($this->moral())])
            ->assertOk()->assertJsonPath('rfc', 'URE180429TM6')->assertJsonPath('regimen_fiscal', '601');
        $this->actingAs($super)->postJson('/clientes/constancia', ['archivo' => UploadedFile::fake()->image('foto.png')])
            ->assertUnprocessable()->assertJsonValidationErrors('archivo');
        $this->actingAs($super)->postJson('/clientes/constancia', ['archivo' => $this->pdf('<p>Hola, esto es una carta cualquiera sin datos fiscales de ningún tipo para probar el lector.</p>')])
            ->assertUnprocessable()->assertJsonValidationErrors('archivo');
    }
}
