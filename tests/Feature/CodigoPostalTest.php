<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CodigoPostalTest extends TestCase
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

    public function test_importa_sepomex_y_autocompleta(): void
    {
        $u = User::where('email', 'capturista@sifac.mx')->firstOrFail();
        // Sin catálogo cargado
        $this->actingAs($u)->getJson('/cp/62000')->assertOk()->assertJson(['catalogo' => false, 'encontrado' => false]);

        // Archivo con el formato de SEPOMEX: nota, cabecera y filas separadas por «|», en ISO-8859-1
        $archivo = tempnam(sys_get_temp_dir(), 'cp');
        $lineas = [
            'El Catálogo Nacional de Códigos Postales, es elaborado por Correos de México.',
            'd_codigo|d_asenta|d_tipo_asenta|D_mnpio|d_estado|d_ciudad|d_CP|c_estado|c_oficina|c_CP|c_tipo_asenta|c_mnpio|id_asenta_cpcons|d_zona|c_cve_ciudad',
            '99001|Colonia Uno|Colonia|Municipio Prueba|Michoacán de Ocampo|Ciudad Prueba|99001|16|99001||09|001|0001|Urbano|01',
            '99001|Barrio Dos|Barrio|Municipio Prueba|Michoacán de Ocampo|Ciudad Prueba|99001|16|99001||02|001|0002|Urbano|01',
            '99002|Única|Colonia|Otro Municipio|México||99002|15|99002||09|002|0003|Rural|',
        ];
        file_put_contents($archivo, mb_convert_encoding(implode("\r\n", $lineas), 'ISO-8859-1', 'UTF-8'));
        $this->artisan('sepomex:importar', ['archivo' => $archivo])->assertSuccessful();
        unlink($archivo);

        $this->getJson('/cp/99001')->assertOk()->assertJson([
            'catalogo' => true, 'encontrado' => true, 'municipio' => 'Municipio Prueba', 'estado' => 'Michoacán',
            'colonias' => [['nombre' => 'Barrio Dos'], ['nombre' => 'Colonia Uno']],
        ]);
        $this->getJson('/cp/99002')->assertJson(['estado' => 'Estado de México', 'colonias' => [['nombre' => 'Única']]]);
        $this->getJson('/cp/99999')->assertJson(['catalogo' => true, 'encontrado' => false]);
        $this->get('/cp/12ab')->assertNotFound();
    }

    public function test_requiere_sesion(): void
    {
        $this->getJson('/cp/62000')->assertUnauthorized();
    }
}
