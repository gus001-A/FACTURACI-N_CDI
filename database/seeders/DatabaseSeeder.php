<?php

namespace Database\Seeders;

use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Marcador;
use App\Models\User;
use App\Support\Bancos;
use App\Support\Permisos;
use App\Support\Roles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

class DatabaseSeeder extends Seeder
{
    /** Contraseña de las cuentas de demostración (solo entorno local). */
    public const PASSWORD_DEMO = 'Factura2026';

    public function run(): void
    {
        $super = User::create(['name' => 'Súper Usuario', 'nombres' => 'Súper', 'apellido_paterno' => 'Usuario', 'fecha_nacimiento' => '1985-03-14', 'usuario' => 'super.usuario', 'municipio' => 'Cuernavaca', 'estado' => 'Morelos', 'email' => 'super@sifac.mx', 'password' => self::PASSWORD_DEMO, 'rol' => Roles::SUPER]);

        $empresas = collect([
            // RFC de prueba publicados por el SAT; domicilios de ejemplo con códigos postales reales de Morelos
            ['rfc' => 'EKU9003173C9', 'razon_social' => 'ESCUELA KEMPER URGATE', 'nombre_corto' => 'Kemper', 'color' => '#6d5dfc', 'regimen_fiscal' => '601',
                'calle' => 'Av. Morelos Sur', 'num_exterior' => '1200', 'colonia' => 'Cuernavaca Centro', 'codigo_postal' => '62000', 'municipio' => 'Cuernavaca', 'estado' => 'Morelos', 'telefono' => '7773100000', 'correo' => 'contacto@kemper.example',
                'prefijo' => 'EK', 'giros' => [['Colegiaturas', '#6d5dfc'], ['Cafetería', '#ea580c'], ['Uniformes', '#0d9488']], 'cuentas' => [['BBVA Bancomer', 'Operación', '012180'], ['BBVA Bancomer', 'Nómina', '012180']]],
            ['rfc' => 'XIA190128J61', 'razon_social' => 'XENON INDUSTRIAL ARTICLES', 'nombre_corto' => 'Xenon', 'color' => '#ec4899', 'regimen_fiscal' => '601',
                'calle' => 'Calle Zaragoza', 'num_exterior' => '45', 'colonia' => 'Centro Jiutepec', 'codigo_postal' => '62550', 'municipio' => 'Jiutepec', 'estado' => 'Morelos', 'telefono' => '7773200000',
                'prefijo' => 'XA', 'giros' => [['Refacciones', '#ec4899'], ['Servicio técnico', '#2563eb']], 'cuentas' => [['Banorte', 'Principal', '072540']]],
            ['rfc' => 'IIA040805DZ4', 'razon_social' => 'INDISTRIA ILUMINADORA DE ALMACENES', 'nombre_corto' => 'Iluminadora', 'color' => '#f59e0b', 'regimen_fiscal' => '626',
                'calle' => 'Carretera Federal', 'num_exterior' => 'km 3', 'colonia' => 'Temixco Centro', 'codigo_postal' => '62580', 'municipio' => 'Temixco', 'estado' => 'Morelos',
                'prefijo' => 'IL', 'giros' => [['Luminarias', '#f59e0b'], ['Instalaciones', '#16a34a']], 'cuentas' => [['Santander', 'Cobranza', '014540']]],
        ])->map(function ($e) use ($super) {
            $empresa = Empresa::create([...collect($e)->except('prefijo', 'giros', 'cuentas')->all(), 'created_by' => $super->id, 'updated_by' => $super->id]);
            foreach (['factura' => 'F', 'publico' => 'PG', 'prefactura' => 'PF', 'pago' => 'CP'] as $tipo => $letra) {
                $empresa->series()->create(['tipo' => $tipo, 'serie' => $e['prefijo'].$letra, 'folio_siguiente' => 1, 'digitos' => 6, 'predeterminada' => true]);
            }
            // Notas de venta: un giro por línea de negocio, cada uno con su serie (A, B, C…)
            foreach ($e['giros'] as $i => [$giro, $color]) {
                $empresa->giros()->create(['nombre' => $giro, 'serie' => chr(65 + $i), 'folio_siguiente' => 1, 'digitos' => 5, 'color' => $color, 'orden' => $i, 'created_by' => $super->id, 'updated_by' => $super->id]);
            }
            // Cuentas de ejemplo (CLABE ficticia con dígito verificador válido)
            foreach ($e['cuentas'] as $i => [$banco, $alias, $plaza]) {
                $clabe = Bancos::conVerificador($plaza.str_pad((string) (10000000 + $empresa->id * 1000 + $i), 11, '0', STR_PAD_LEFT));
                $empresa->cuentas()->create(['banco' => $banco, 'alias' => $alias, 'cuenta' => substr($clabe, 6, 11), 'clabe' => $clabe, 'orden' => $i]);
            }

            return $empresa;
        });

        // Clientes de ejemplo (RFC de prueba publicados por el SAT)
        $clientes = [
            ['rfc' => 'URE180429TM6', 'razon_social' => 'UNIVERSIDAD ROBOTICA ESPAÑOLA', 'nombre_comercial' => 'Universidad Robótica', 'regimen_fiscal' => '601', 'uso_cfdi' => 'G03',
                'codigo_postal' => '64000', 'estado' => 'Nuevo León', 'municipio' => 'Monterrey', 'localidad' => 'Monterrey', 'colonia' => 'Monterrey Centro', 'calle' => 'Av. Constitución', 'num_exterior' => '400',
                'correo' => 'compras@ure.example', 'telefono' => '8180000000'],
            ['rfc' => 'FUNK671228PH6', 'razon_social' => 'KARLA FUENTE NOLASCO', 'nombre_comercial' => 'Karla Fuente', 'regimen_fiscal' => '612', 'uso_cfdi' => 'G03',
                'codigo_postal' => '01160', 'estado' => 'Ciudad de México', 'municipio' => 'Álvaro Obregón', 'localidad' => 'Ciudad de México', 'colonia' => 'Bosque', 'calle' => 'Calle Cedros', 'num_exterior' => '12',
                'celular' => '5512345678', 'correo' => 'karla@correo.example'],
            ['rfc' => 'MISC491214B86', 'razon_social' => 'CECILIA MIRANDA SANCHEZ', 'nombre_comercial' => 'Cecilia Miranda', 'regimen_fiscal' => '605', 'uso_cfdi' => 'D10',
                'codigo_postal' => '44100', 'estado' => 'Jalisco', 'municipio' => 'Guadalajara', 'localidad' => 'Guadalajara', 'colonia' => 'Guadalajara Centro', 'correo' => 'cecilia@correo.example'],
            ['rfc' => 'XAXX010101000', 'razon_social' => 'PUBLICO EN GENERAL', 'nombre_comercial' => 'Público en general', 'regimen_fiscal' => '616', 'uso_cfdi' => 'S01'],
            ['rfc' => 'XEXX010101000', 'razon_social' => 'NORTHWIND TRADERS LLC', 'nombre_comercial' => 'Northwind', 'regimen_fiscal' => '616', 'uso_cfdi' => 'S01',
                'residencia_fiscal' => 'USA', 'num_reg_id_trib' => '123456789', 'pais' => 'USA', 'codigo_postal' => '78701', 'estado' => 'Texas', 'municipio' => 'Austin', 'correo' => 'billing@northwind.example'],
        ];
        foreach ($clientes as $c) {
            Cliente::create([...$c, 'created_by' => $super->id, 'updated_by' => $super->id]);
        }

        // Marcadores de conciliación bancaria
        foreach ([['Clip', '#ec4899'], ['Público en general', '#f59e0b'], ['Factura', '#6d5dfc'], ['Comisiones bancarias', '#dc2626']] as $i => [$nombre, $color]) {
            Marcador::create(['nombre' => $nombre, 'color' => $color, 'orden' => $i + 1, 'created_by' => $super->id, 'updated_by' => $super->id]);
        }

        $admin = User::create(['name' => 'Laura Méndez Ríos', 'nombres' => 'Laura', 'apellido_paterno' => 'Méndez', 'apellido_materno' => 'Ríos', 'fecha_nacimiento' => '1990-07-22', 'usuario' => 'laura.mendez', 'calle' => 'Av. Morelos', 'num_exterior' => '214', 'codigo_postal' => '62000', 'colonia' => 'Cuernavaca Centro', 'municipio' => 'Cuernavaca', 'estado' => 'Morelos', 'email' => 'admin@sifac.mx', 'password' => self::PASSWORD_DEMO, 'rol' => Roles::ADMIN, 'telefono' => '7771234567', 'created_by' => $super->id, 'updated_by' => $super->id]);
        $admin->empresas()->sync($empresas->mapWithKeys(fn ($e) => [$e->id => ['permisos' => Permisos::predeterminados(Roles::ADMIN)]]));

        $cap = User::create(['name' => 'Jorge Salgado Pérez', 'nombres' => 'Jorge', 'apellido_paterno' => 'Salgado', 'apellido_materno' => 'Pérez', 'fecha_nacimiento' => '1996-11-05', 'usuario' => 'jorge.salgado', 'calle' => 'Calle Hidalgo', 'num_exterior' => '18', 'num_interior' => 'B', 'codigo_postal' => '62550', 'colonia' => 'Centro Jiutepec', 'municipio' => 'Jiutepec', 'estado' => 'Morelos', 'email' => 'capturista@sifac.mx', 'password' => self::PASSWORD_DEMO, 'rol' => Roles::CAPTURISTA, 'created_by' => $admin->id, 'updated_by' => $admin->id]);
        $cap->empresas()->sync([$empresas[0]->id => ['permisos' => Permisos::predeterminados(Roles::CAPTURISTA)]]);

        $cap2 = User::create(['name' => 'Ana Torres Vega', 'nombres' => 'Ana', 'apellido_paterno' => 'Torres', 'apellido_materno' => 'Vega', 'fecha_nacimiento' => '1999-02-17', 'usuario' => 'ana.torres', 'municipio' => 'Temixco', 'estado' => 'Morelos', 'email' => 'ana.torres@sifac.mx', 'password' => self::PASSWORD_DEMO, 'rol' => Roles::CAPTURISTA, 'activo' => false, 'created_by' => $admin->id, 'updated_by' => $admin->id]);
        // Permisos distintos por empresa: en Xenon solo notas de venta
        $cap2->empresas()->sync([$empresas[1]->id => ['permisos' => ['notas']], $empresas[2]->id => ['permisos' => Permisos::predeterminados(Roles::CAPTURISTA)]]);

        // Catálogo de códigos postales de SEPOMEX (si ya se descargó al proyecto)
        $cp = storage_path('app/private/sepomex/CPdescarga.txt');
        if (is_readable($cp) && ! app()->runningUnitTests()) {
            Artisan::call('sepomex:importar', ['archivo' => $cp]);
        }
    }
}
