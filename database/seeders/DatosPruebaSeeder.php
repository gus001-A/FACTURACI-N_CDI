<?php

namespace Database\Seeders;

use App\Http\Controllers\CfdiEmitidoController;
use App\Models\Articulo;
use App\Models\CfdiEmitido;
use App\Models\CfdiRecibido;
use App\Models\Cliente;
use App\Models\CuentaBancaria;
use App\Models\Empresa;
use App\Models\Giro;
use App\Models\ImportacionBanco;
use App\Models\Marcador;
use App\Models\MovimientoBancario;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\Serie;
use App\Models\SysLog;
use App\Models\User;
use App\Support\CalculoCfdi;
use App\Support\LectorEstadoCuenta;
use App\Support\Sat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Datos de prueba para todos los módulos (clientes, artículos, notas de venta, prefacturas, conciliación bancaria y CFDI recibidos)
 * en las tres empresas de demostración. Usa nombres y RFC ficticios. Solo agrega lo que falta: se puede correr varias veces.
 *   php artisan db:seed --class=DatosPruebaSeeder
 */
class DatosPruebaSeeder extends Seeder
{
    private int $usuario;

    private ?int $admin;

    /** Artículos por giro: [código, descripción, tipo, clave SAT, unidad SAT, unidad, precio con IVA, IVA]. */
    private const ARTICULOS = [
        'Colegiaturas' => [
            ['COL-PRI', 'Colegiatura mensual primaria', 'servicio', '86121700', 'E48', 'Servicio', 3850, 'exento'],
            ['COL-SEC', 'Colegiatura mensual secundaria', 'servicio', '86121700', 'E48', 'Servicio', 4300, 'exento'],
            ['INS-ANU', 'Inscripción anual', 'servicio', '86121700', 'E48', 'Servicio', 5200, 'exento'],
            ['TAL-ROB', 'Taller de robótica (mensual)', 'servicio', '86101700', 'E48', 'Servicio', 950, '0.16'],
            ['EXA-ADM', 'Examen de admisión', 'servicio', '86121700', 'E48', 'Servicio', 650, 'exento'],
        ],
        'Cafetería' => [
            ['CAF-DES', 'Desayuno escolar', 'producto', '90101500', 'H87', 'Pieza', 65, '0.16'],
            ['CAF-COM', 'Comida del día', 'producto', '90101500', 'H87', 'Pieza', 95, '0.16'],
            ['CAF-AGU', 'Agua natural 600 ml', 'producto', '50202300', 'H87', 'Pieza', 18, '0.00'],
            ['CAF-FRU', 'Vaso de fruta', 'producto', '50300000', 'H87', 'Pieza', 35, '0.00'],
            ['CAF-PAQ', 'Paquete semanal de comidas', 'servicio', '90101500', 'E48', 'Servicio', 420, '0.16'],
        ],
        'Uniformes' => [
            ['UNI-PLD', 'Playera deportiva', 'producto', '53102700', 'H87', 'Pieza', 280, '0.16'],
            ['UNI-PNS', 'Pants deportivo', 'producto', '53102700', 'H87', 'Pieza', 520, '0.16'],
            ['UNI-CAM', 'Camisa de gala', 'producto', '53101600', 'H87', 'Pieza', 340, '0.16'],
            ['UNI-SUE', 'Suéter escolar', 'producto', '53101900', 'H87', 'Pieza', 610, '0.16'],
        ],
        'Refacciones' => [
            ['REF-BAL', 'Balero 6205 2RS', 'producto', '31171500', 'H87', 'Pieza', 185, '0.16'],
            ['REF-BAN', 'Banda en V A-48', 'producto', '26111800', 'H87', 'Pieza', 240, '0.16'],
            ['REF-MOT', 'Motor eléctrico 1 HP', 'producto', '26101100', 'H87', 'Pieza', 4950, '0.16'],
            ['REF-CON', 'Contactor 3 polos 25 A', 'producto', '39121500', 'H87', 'Pieza', 890, '0.16'],
            ['REF-ACE', 'Aceite hidráulico ISO 68 (cubeta 19 L)', 'producto', '15121500', 'H87', 'Pieza', 1650, '0.16'],
        ],
        'Servicio técnico' => [
            ['SER-MPR', 'Mantenimiento preventivo de maquinaria', 'servicio', '73152100', 'E48', 'Servicio', 3800, '0.16'],
            ['SER-DIA', 'Diagnóstico en sitio', 'servicio', '81141500', 'E48', 'Servicio', 950, '0.16'],
            ['SER-HRA', 'Hora de técnico especializado', 'servicio', '72154000', 'HUR', 'Hora', 620, '0.16'],
        ],
        'Luminarias' => [
            ['LUM-150', 'Luminaria LED industrial 150 W', 'producto', '39111500', 'H87', 'Pieza', 2890, '0.16'],
            ['LUM-PAN', 'Panel LED 60x60 40 W', 'producto', '39111500', 'H87', 'Pieza', 1050, '0.16'],
            ['LUM-REF', 'Reflector LED 200 W', 'producto', '39111600', 'H87', 'Pieza', 3480, '0.16'],
            ['LUM-TUB', 'Tubo LED T8 18 W', 'producto', '39101600', 'H87', 'Pieza', 125, '0.16'],
        ],
        'Instalaciones' => [
            ['INS-PTO', 'Instalación por punto de luz', 'servicio', '72151500', 'E48', 'Servicio', 480, '0.16'],
            ['INS-PRO', 'Proyecto de iluminación', 'servicio', '81101700', 'E48', 'Servicio', 6500, '0.16'],
            ['INS-MAN', 'Mantenimiento de alumbrado', 'servicio', '72151500', 'E48', 'Servicio', 2300, '0.16'],
        ],
    ];

    public function run(): void
    {
        $this->usuario = (int) User::where('rol', 'super')->value('id');
        $this->admin = User::where('rol', 'admin')->value('id');
        Model::unguarded(function () {
            $clientes = $this->clientes();
            foreach (Empresa::orderBy('id')->get() as $empresa) {
                $this->articulos($empresa);
                $notas = $this->notas($empresa, $clientes);
                $this->prefacturas($empresa, $clientes, $notas);
                $this->banco($empresa, $notas);
                $this->recibidos($empresa);
                $this->emitidos($empresa, $clientes);
            }
        });
    }

    private function info(string $t): void
    {
        $this->command?->info($t);
    }

    private static function rfc(string $base): string
    {
        $r = $base.'0';

        return substr($r, 0, -1).Sat::digitoVerificador($r);
    }

    // ===== Clientes (catálogo general) =====
    private function clientes(): array
    {
        $lista = [
            ['COL0503148K', 'COLEGIO MONTESSORI DEL VALLE', 'Montessori del Valle', '603', 'G03', '62290', 'Morelos', 'Cuernavaca', 'Lomas de la Selva', 'Av. Río Mayo', '1204', '7773184520', 'administracion@montessori-valle.example'],
            ['HRE1102157P', 'HOTEL RIVIERA DE MORELOS', 'Hotel Riviera', '601', 'G03', '62740', 'Morelos', 'Cuautla', 'Centro', 'Calle Galeana', '58', '7353521900', 'compras@hotelriviera.example'],
            ['CAI0809223L', 'CONSTRUCTORA ALTAMIRA INGENIERIA', 'Altamira Ingeniería', '601', 'G03', '62440', 'Morelos', 'Cuernavaca', 'Chipitlán', 'Calle Nardo', '310', '7773123366', 'facturas@altamira.example'],
            ['DIS1207306M', 'DISTRIBUIDORA INDUSTRIAL DEL SURESTE', 'DIS Sureste', '601', 'G01', '86000', 'Tabasco', 'Centro', 'Villahermosa Centro', 'Av. Madero', '715', '9933142200', 'pagos@dissureste.example'],
            ['ROGA8505127H', 'ANDREA RODRIGUEZ GARCIA', 'Andrea Rodríguez', '612', 'G03', '62000', 'Morelos', 'Cuernavaca', 'Cuernavaca Centro', 'Calle Hidalgo', '22', '7771002030', 'andrea.rodriguez@correo.example'],
            ['MELJ7903215T', 'JORGE MEDINA LOPEZ', 'Taller Medina', '626', 'G03', '62550', 'Morelos', 'Jiutepec', 'Centro Jiutepec', 'Calle Morelos', '9', '7773209911', 'tallermedina@correo.example'],
            ['SAHM9211084K', 'MARIANA SANCHEZ HERRERA', 'Mariana Sánchez', '605', 'D10', '62170', 'Morelos', 'Cuernavaca', 'Vista Hermosa', 'Calle Las Palmas', '41', '7771455620', 'mariana.sanchez@correo.example'],
            ['TOPL8807196R', 'LUIS TORRES PEÑA', 'Luis Torres', '605', 'D10', '62230', 'Morelos', 'Cuernavaca', 'Bellavista', 'Calle Jacarandas', '118', '7773390045', 'luis.torres@correo.example'],
        ];
        $n = 0;
        foreach ($lista as $c) {
            $rfc = self::rfc($c[0]);
            if (Cliente::withTrashed()->where('rfc', $rfc)->exists()) {
                continue;
            }
            $cli = Cliente::create(['rfc' => $rfc, 'razon_social' => $c[1], 'nombre_comercial' => $c[2], 'regimen_fiscal' => $c[3], 'uso_cfdi' => $c[4], 'pais' => 'MEX',
                'codigo_postal' => $c[5], 'estado' => $c[6], 'municipio' => $c[7], 'localidad' => $c[7], 'colonia' => $c[8], 'calle' => $c[9], 'num_exterior' => $c[10],
                'telefono' => $c[11], 'correo' => $c[12], 'activo' => true, 'created_by' => $this->usuario, 'updated_by' => $this->usuario]);
            SysLog::registrar('clientes', $cli, 'Alta de cliente', "{$cli->rfc} · {$cli->razon_social} (datos de prueba)", $this->usuario);
            $n++;
        }
        $this->info("Clientes: {$n} nuevo(s)");

        return Cliente::where('activo', true)->get()->keyBy('rfc')->all();
    }

    // ===== Catálogo de artículos por giro =====
    private function articulos(Empresa $empresa): void
    {
        $n = 0;
        foreach (Giro::where('empresa_id', $empresa->id)->get() as $giro) {
            foreach (self::ARTICULOS[$giro->nombre] ?? [] as [$codigo, $desc, $tipo, $clave, $unidadSat, $unidad, $precioFinal, $iva]) {
                if (Articulo::withTrashed()->where('empresa_id', $empresa->id)->where('codigo', $codigo)->exists()) {
                    continue;
                }
                $precio = round(CalculoCfdi::valorDesdePrecioFinal($precioFinal, ['objeto_imp' => '02', 'iva' => $iva]), 4);
                $a = Articulo::create(['empresa_id' => $empresa->id, 'giro_id' => $giro->id, 'codigo' => $codigo, 'descripcion' => $desc, 'tipo' => $tipo, 'clave_prod_serv' => $clave,
                    'clave_unidad' => $unidadSat, 'unidad' => $unidad, 'precio' => $precio, 'objeto_imp' => '02', 'iva' => $iva, 'activo' => true,
                    'created_by' => $this->usuario, 'updated_by' => $this->usuario]);
                SysLog::registrar('articulos', $a, 'Alta de artículo', "{$codigo} · {$desc} (datos de prueba)", $this->usuario);
                $n++;
            }
        }
        $this->info("{$empresa->nombre_corto} · artículos: {$n} nuevo(s)");
    }

    /** Precio final (con IVA) de un artículo, como se cobra en la nota. */
    private static function precioFinal(Articulo $a): float
    {
        return round((float) $a->precio * (1 + (is_numeric($a->iva) ? (float) $a->iva : 0)), 2);
    }

    // ===== Notas de venta por giro =====
    /** @return array<int, NotaVenta> notas vigentes de la empresa */
    private function notas(Empresa $empresa, array $clientes): array
    {
        if (NotaVenta::where('empresa_id', $empresa->id)->exists()) {
            $this->info("{$empresa->nombre_corto} · notas: ya tenía, no se agregan");

            return NotaVenta::where('empresa_id', $empresa->id)->where('estado', 'vigente')->with('conceptos')->get()->all();
        }
        $rfcs = array_keys($clientes);
        $personas = array_values(array_filter($rfcs, fn ($r) => ! in_array($r, [Sat::RFC_PUBLICO, Sat::RFC_EXTRANJERO], true)));
        $n = 0;
        foreach (Giro::where('empresa_id', $empresa->id)->orderBy('orden')->orderBy('id')->get() as $gi => $giro) {
            $arts = Articulo::where('empresa_id', $empresa->id)->where('giro_id', $giro->id)->where('activo', true)->get()->values();
            if ($arts->isEmpty()) {
                continue;
            }
            // Ocho notas por giro entre octubre y diciembre de 2026: de contado, a crédito con anticipo, a público en general y una cancelada
            for ($i = 0; $i < 8; $i++) {
                $fecha = Carbon::create(2026, 10, 3)->addDays($i * 9 + $gi * 2)->setTime(9 + $i % 8, 15 * ($i % 4));
                if ($fecha->isAfter(Carbon::create(2026, 12, 10))) {
                    $fecha = Carbon::create(2026, 12, 10 - $i % 5, 11, 30);
                }
                $publico = $i % 4 === 3;
                $cliente = $publico ? null : $clientes[$personas[($i + $gi * 3 + $empresa->id) % count($personas)]];
                $credito = ! $publico && $i % 3 === 1;
                $conceptos = [];
                foreach ($arts->slice($i % $arts->count(), 1 + $i % 3)->merge($i % 3 === 2 ? $arts->take(1) : [])->unique('id')->values() as $k => $a) {
                    $cant = $a->tipo === 'servicio' ? 1 + ($i + $k) % 2 : 1 + ($i * 3 + $k) % 6;
                    $conceptos[] = ['articulo_id' => $a->id, 'cantidad' => $cant, 'descripcion' => $a->descripcion, 'precio' => self::precioFinal($a)];
                }
                $total = round(collect($conceptos)->sum(fn ($c) => round($c['cantidad'] * $c['precio'], 2)), 2);
                $numero = $giro->folio_siguiente;
                $giro->update(['folio_siguiente' => $numero + 1]);
                $nota = NotaVenta::create([
                    'empresa_id' => $empresa->id, 'giro_id' => $giro->id, 'serie' => $giro->serie, 'numero' => $numero, 'folio' => $giro->folio($numero),
                    'fecha' => $fecha->toDateString(), 'fecha_factura' => $i % 5 === 0 ? $fecha->copy()->addDays(2)->toDateString() : null,
                    'cliente_id' => $cliente?->id, 'cliente_nombre' => $cliente?->razon_social ?? NotaVenta::PUBLICO, 'cliente_rfc' => $cliente?->rfc,
                    'forma_pago' => ['01', '03', '04', '28'][$i % 4], 'condiciones' => $credito ? 'credito' : 'contado',
                    'vencimiento' => $credito ? $fecha->copy()->addDays(30)->toDateString() : null,
                    'total' => $total, 'pago_recibido' => $credito ? round($total * ($i % 2 ? 0.5 : 0.3), 2) : $total,
                    'observaciones' => $i === 2 ? 'Entregar en recepción.' : null,
                    'observaciones_cliente' => $credito ? 'Saldo pendiente a pagar antes del vencimiento.' : null,
                    'formato' => $giro->datosFormato(), 'estado' => 'vigente', 'created_by' => $i % 2 && $this->admin ? $this->admin : $this->usuario, 'updated_by' => $this->usuario,
                    'created_at' => $fecha, 'updated_at' => $fecha,
                ]);
                foreach ($conceptos as $k => $c) {
                    $nota->conceptos()->create([...$c, 'orden' => $k + 1, 'importe' => round($c['cantidad'] * $c['precio'], 2)]);
                }
                SysLog::registrar('notas', $nota, 'Alta de nota de venta', "{$nota->folio} · {$nota->cliente_nombre} · $".number_format($total, 2).' (datos de prueba)', $this->usuario);
                if ($i === 6) {
                    $nota->update(['estado' => 'cancelada', 'motivo_cancelacion' => 'El cliente pidió corregir las cantidades; se emitió otra nota.',
                        'cancelada_por' => $this->usuario, 'cancelada_at' => $fecha->copy()->addHours(3)]);
                    SysLog::registrar('notas', $nota, 'Nota cancelada', "{$nota->folio} (datos de prueba)", $this->usuario);
                }
                $n++;
            }
        }
        $this->info("{$empresa->nombre_corto} · notas de venta: {$n} nueva(s)");

        return NotaVenta::where('empresa_id', $empresa->id)->where('estado', 'vigente')->with('conceptos')->orderBy('fecha')->get()->all();
    }

    // ===== Prefacturas =====
    private function prefacturas(Empresa $empresa, array $clientes, array $notas): void
    {
        $serie = Serie::where('empresa_id', $empresa->id)->where('tipo', 'prefactura')->where('activo', true)->first();
        if (! $serie || Prefactura::where('empresa_id', $empresa->id)->exists()) {
            $this->info("{$empresa->nombre_corto} · prefacturas: ".($serie ? 'ya tenía, no se agregan' : 'sin serie de prefacturas'));

            return;
        }
        $arts = Articulo::where('empresa_id', $empresa->id)->where('activo', true)->get()->values();
        $concepto = fn (Articulo $a, float $cant, array $extra = []) => CalculoCfdi::concepto([
            'articulo_id' => $a->id, 'nota_venta_id' => null, 'clave_prod_serv' => $a->clave_prod_serv, 'no_identificacion' => $a->codigo, 'cantidad' => $cant,
            'clave_unidad' => $a->clave_unidad, 'unidad' => $a->unidad, 'descripcion' => $a->descripcion, 'valor_unitario' => (float) $a->precio, 'descuento' => 0,
            'objeto_imp' => $a->objeto_imp, 'iva' => $a->iva, 'ret_isr_tasa' => null, 'ret_iva_tasa' => null, ...$extra,
        ]);
        // Conceptos a partir de notas de venta (el precio de la nota ya trae IVA)
        $deNotas = function (array $lista) use ($arts) {
            $r = [];
            foreach ($lista as $nota) {
                foreach ($nota->conceptos as $c) {
                    $a = $arts->firstWhere('id', $c->articulo_id);
                    $iva = $a?->iva ?? '0.16';
                    $r[] = CalculoCfdi::concepto(['articulo_id' => $a?->id, 'nota_venta_id' => $nota->id, 'clave_prod_serv' => $a?->clave_prod_serv ?? '01010101',
                        'no_identificacion' => $nota->folio, 'cantidad' => (float) $c->cantidad, 'clave_unidad' => $a?->clave_unidad ?? 'H87', 'unidad' => $a?->unidad,
                        'descripcion' => "{$c->descripcion} (nota {$nota->folio})", 'valor_unitario' => CalculoCfdi::valorDesdePrecioFinal((float) $c->precio, ['objeto_imp' => '02', 'iva' => $iva]),
                        'descuento' => 0, 'objeto_imp' => '02', 'iva' => $iva, 'ret_isr_tasa' => null, 'ret_iva_tasa' => null]);
                }
            }

            return $r;
        };
        $conCliente = array_values(array_filter($notas, fn ($n) => $n->cliente_rfc && $n->condiciones === 'contado'));
        $deEseCliente = $conCliente ? array_values(array_filter($conCliente, fn ($n) => $n->cliente_rfc === $conCliente[0]->cliente_rfc)) : [];
        $publicas = array_values(array_filter($notas, fn ($n) => ! $n->cliente_rfc && Carbon::parse($n->fecha)->month === 11));
        $moral = $clientes[self::rfc('CAI0809223L')] ?? array_values($clientes)[0];
        $fisica = $clientes[self::rfc('ROGA8505127H')] ?? array_values($clientes)[0];
        $plan = [];
        if ($deEseCliente) {
            $c = $clientes[$deEseCliente[0]->cliente_rfc];
            $plan[] = ['cliente' => $c, 'fecha' => '2026-12-02', 'uso' => $c->uso_cfdi, 'metodo' => 'PUE', 'forma' => '03', 'conceptos' => $deNotas(array_slice($deEseCliente, 0, 2)), 'estado' => 'lista',
                'obs' => 'Factura de las notas de venta del cliente.'];
        }
        if ($publicas) {
            $plan[] = ['cliente' => null, 'fecha' => '2026-12-01', 'uso' => 'S01', 'metodo' => 'PUE', 'forma' => '01', 'conceptos' => $deNotas($publicas), 'estado' => 'borrador',
                'global' => ['periodicidad' => '04', 'meses' => '11', 'anio' => 2026], 'obs' => 'Factura global de noviembre (notas a público en general).'];
        }
        $plan[] = ['cliente' => $moral, 'fecha' => '2026-12-05', 'uso' => 'G03', 'metodo' => 'PPD', 'forma' => '99', 'condiciones' => 'Crédito a 30 días',
            'conceptos' => $arts->take(3)->map(fn ($a, $k) => $concepto($a, 2 + $k * 3))->all(), 'estado' => 'borrador'];
        $plan[] = ['cliente' => $fisica, 'fecha' => '2026-11-18', 'uso' => 'G03', 'metodo' => 'PUE', 'forma' => '03',
            'conceptos' => [$concepto($arts->last(), 1, ['descuento' => round((float) $arts->last()->precio * 0.1, 2)])], 'estado' => 'descartada',
            'motivo' => 'El cliente pidió facturar a nombre de su empresa.'];
        $plan[] = ['cliente' => $moral, 'fecha' => '2026-12-09', 'uso' => 'G03', 'metodo' => 'PUE', 'forma' => '03',
            'conceptos' => $arts->slice(1, 2)->map(fn ($a) => $concepto($a, 4))->all(), 'estado' => 'lista'];

        $n = 0;
        foreach ($plan as $p) {
            if (! $p['conceptos']) {
                continue;
            }
            $c = $p['cliente'];
            $receptor = $c
                ? ['receptor_rfc' => $c->rfc, 'receptor_nombre' => $c->razon_social, 'receptor_cp' => $c->codigo_postal, 'receptor_regimen' => $c->regimen_fiscal]
                : ['receptor_rfc' => Sat::RFC_PUBLICO, 'receptor_nombre' => 'PUBLICO EN GENERAL', 'receptor_cp' => $empresa->codigo_postal, 'receptor_regimen' => '616'];
            $numero = $serie->folio_siguiente;
            $serie->update(['folio_siguiente' => $numero + 1]);
            $fecha = Carbon::parse($p['fecha'])->setTime(10, 0);
            $pf = Prefactura::create([...$receptor, ...CalculoCfdi::totales($p['conceptos']),
                'empresa_id' => $empresa->id, 'serie_id' => $serie->id, 'serie' => $serie->serie, 'numero' => $numero, 'folio' => $serie->serie.'-'.str_pad((string) $numero, $serie->digitos, '0', STR_PAD_LEFT),
                'fecha' => $p['fecha'], 'cliente_id' => $c?->id, 'uso_cfdi' => $p['uso'], 'periodicidad' => $p['global']['periodicidad'] ?? null, 'meses' => $p['global']['meses'] ?? null,
                'anio' => $p['global']['anio'] ?? null, 'metodo_pago' => $p['metodo'], 'forma_pago' => $p['forma'], 'moneda' => 'MXN', 'condiciones' => $p['condiciones'] ?? null,
                'observaciones' => $p['obs'] ?? null, 'estado' => 'borrador', 'created_by' => $this->usuario, 'updated_by' => $this->usuario, 'created_at' => $fecha, 'updated_at' => $fecha]);
            foreach (array_values($p['conceptos']) as $k => $con) {
                $pf->conceptos()->create([...$con, 'orden' => $k + 1]);
            }
            SysLog::registrar('prefacturas', $pf, 'Alta de prefactura', "{$pf->folio} · {$pf->receptor_nombre} (datos de prueba)", $this->usuario);
            if ($p['estado'] === 'lista') {
                $pf->update(['estado' => 'lista', 'revisada_por' => $this->admin ?? $this->usuario, 'revisada_at' => $fecha->copy()->addDay()]);
            } elseif ($p['estado'] === 'descartada') {
                $pf->update(['estado' => 'descartada', 'motivo_descarte' => $p['motivo'], 'descartada_por' => $this->usuario, 'descartada_at' => $fecha->copy()->addDay()]);
            }
            $n++;
        }
        $this->info("{$empresa->nombre_corto} · prefacturas: {$n} nueva(s)");
    }

    // ===== Conciliación bancaria: un estado de cuenta por cuenta sin movimientos =====
    private function banco(Empresa $empresa, array $notas): void
    {
        $marcadores = Marcador::pluck('id', 'nombre');
        if (MovimientoBancario::where('empresa_id', $empresa->id)->exists()) {
            $this->info("{$empresa->nombre_corto} · conciliación: ya tenía movimientos, no se agregan");

            return;
        }
        $ilu = $empresa->rfc === 'IIA040805DZ4'; // sus retiros pagan los CFDI recibidos de prueba
        foreach (CuentaBancaria::where('empresa_id', $empresa->id)->orderBy('orden')->orderBy('id')->take(1)->get() as $cuenta) {
            $saldo = 85000 + 15000 * $empresa->id;
            $movs = [];
            $agrega = function (string $fecha, string $concepto, float $dep, float $ret, ?string $ref = null, array $conc = []) use (&$movs, &$saldo) {
                $saldo = round($saldo + $dep - $ret, 2);
                $movs[] = ['fecha' => $fecha, 'movimiento' => null, 'concepto' => $concepto, 'referencia' => $ref, 'deposito' => $dep, 'retiro' => $ret, 'saldo' => $saldo, 'error' => null, 'conc' => $conc];
            };
            $agrega('2026-10-01', 'SALDO INICIAL DEL PERIODO / TRASPASO ENTRE CUENTAS', 5000, 0, 'TRASPASO');
            // Depósitos de las notas de venta cobradas (algunas ya conciliadas con su folio)
            foreach (array_slice($notas, 0, 12) as $k => $nota) {
                $monto = (float) $nota->pago_recibido;
                if ($monto <= 0) {
                    continue;
                }
                $forma = ['01' => 'DEPOSITO EN EFECTIVO', '03' => 'SPEI RECIBIDO', '04' => 'ABONO TPV TARJETA', '28' => 'ABONO TPV TARJETA DEBITO'][$nota->forma_pago] ?? 'DEPOSITO';
                $quien = $nota->cliente_rfc ? mb_substr($nota->cliente_nombre, 0, 28) : 'VENTAS MOSTRADOR';
                $agrega(Carbon::parse($nota->fecha)->addDays($k % 3)->toDateString(), "{$forma} {$quien}", $monto, 0, 'REF'.str_pad((string) ($nota->id * 7), 7, '0', STR_PAD_LEFT),
                    $k % 3 !== 2 ? ['folio' => $nota->folio, 'estado' => $k % 2 ? 'autorizado' : 'proceso', 'marcador' => $nota->cliente_rfc ? 'Factura' : 'Público en general'] : []);
            }
            // Retiros: proveedores, comisiones y nómina
            foreach ([['2026-10-05', 'PAGO SPEI ARRENDAMIENTO BODEGA', 17159.99, 'Transferencias', '312'], ['2026-10-31', 'COMISION MANEJO DE CUENTA', 406, 'Comisiones bancarias', null],
                ['2026-11-05', 'PAGO SPEI ARRENDAMIENTO BODEGA', 17159.99, 'Transferencias', '318'], ['2026-11-20', 'PAGO SPEI PROVEEDOR CABLES', 30000, null, 'F-1188'],
                ['2026-11-30', 'COMISION MANEJO DE CUENTA', 406, 'Comisiones bancarias', null], ['2026-12-05', 'PAGO SPEI ARRENDAMIENTO BODEGA', 17159.99, null, '325'],
                ['2026-12-10', 'PAGO SPEI PROVEEDOR CABLES', 27837.60, null, 'F-1188'], ['2026-12-10', 'COMPRA TPV PAPELERIA', 2033, null, null]] as $k => [$f, $c, $m, $marca, $factura]) {
                $conc = array_filter(['marcador' => $marca, 'estado' => $marca ? ($k < 3 ? 'autorizado' : 'proceso') : null, 'obs' => $k === 0 ? 'Renta de octubre' : null,
                    'factura' => $ilu ? $factura : null]);
                $agrega($f, $c, 0, $m, 'OP'.(4400 + $k), $conc);
            }
            usort($movs, fn ($a, $b) => $a['fecha'] <=> $b['fecha']);
            $saldo = 85000 + 15000 * $empresa->id;
            foreach ($movs as &$m) {
                $saldo = round($saldo + $m['deposito'] - $m['retiro'], 2);
                $m['saldo'] = $saldo;
            }
            unset($m);
            $movs = LectorEstadoCuenta::identificar($movs);

            DB::transaction(function () use ($empresa, $cuenta, $movs, $marcadores) {
                $imp = ImportacionBanco::create(['empresa_id' => $empresa->id, 'cuenta_bancaria_id' => $cuenta->id, 'archivo' => 'estado_cuenta_oct_dic_2026.xlsx', 'ruta' => '',
                    'desde' => $movs[0]['fecha'], 'hasta' => end($movs)['fecha'], 'leidos' => count($movs), 'nuevos' => count($movs), 'repetidos' => 0, 'diferencias' => 0, 'created_by' => $this->usuario]);
                foreach ($movs as $m) {
                    $c = $m['conc'];
                    MovimientoBancario::create(['empresa_id' => $empresa->id, 'cuenta_bancaria_id' => $cuenta->id, 'importacion_banco_id' => $imp->id,
                        ...collect($m)->only(['fecha', 'movimiento', 'concepto', 'referencia', 'deposito', 'retiro', 'saldo', 'llave', 'huella'])->all(),
                        'folio' => $c['folio'] ?? null, 'factura' => $c['factura'] ?? null, 'marcador_id' => isset($c['marcador']) ? ($marcadores[$c['marcador']] ?? null) : null, 'observacion' => $c['obs'] ?? null,
                        'estado' => $c['estado'] ?? 'pendiente', 'autorizado_por' => ($c['estado'] ?? '') === 'autorizado' ? $this->usuario : null,
                        'autorizado_at' => ($c['estado'] ?? '') === 'autorizado' ? Carbon::parse($m['fecha'])->addDays(2) : null, 'updated_by' => $c ? $this->usuario : null]);
                }
                SysLog::registrar('conciliacion', $imp, 'Importación de estado de cuenta', "{$cuenta->banco} {$cuenta->alias}: ".count($movs).' movimiento(s) (datos de prueba)', $this->usuario);
            });
            $this->info("{$empresa->nombre_corto} · {$cuenta->alias}: ".count($movs).' movimiento(s)');
        }
    }

    // ===== CFDI recibidos =====
    private function recibidos(Empresa $empresa): void
    {
        if (CfdiRecibido::withTrashed()->where('empresa_id', $empresa->id)->exists()) {
            $this->info("{$empresa->nombre_corto} · CFDI recibidos: ya tenía, no se agregan");

            return;
        }
        $cargador = new RecibidosIluminadoraSeeder;
        if ($this->command) {
            $cargador->setCommand($this->command);
        }
        if ($empresa->rfc === 'IIA040805DZ4') {
            $cargador->run();

            return;
        }
        $kemper = $empresa->nombre_corto === 'Kemper';
        $lista = $kemper ? [
            ['01', 'papel', 'I', 'PO-9877', '2026-10-06 10:00', 'PUE', '03', 'MXN', [['Paquete de libretas profesionales', '14111500', 120, 'H87', 38, .16], ['Plumones para pizarrón', '44121700', 60, 'H87', 22.5, .16]]],
            ['02', 'renta', 'I', '410', '2026-10-01 08:00', 'PUE', '03', 'MXN', [['Arrendamiento de cancha deportiva octubre', '80131500', 1, 'E48', 9500, .16, .10, .106667]]],
            ['03', 'net', 'I', 'TI-55100', '2026-11-01 07:00', 'PUE', '03', 'MXN', [['Internet escolar dedicado noviembre', '81161700', 1, 'E48', 3448.28, .16]]],
            ['04', 'conta', 'I', 'H-81', '2026-11-30 18:00', 'PUE', '03', 'MXN', [['Honorarios contables noviembre', '84111500', 1, 'E48', 7200, .16, .10, .106667]]],
            ['05', 'flete', 'I', 'T-3101', '2026-12-03 09:00', 'PPD', '99', 'MXN', [['Transporte escolar excursión', '78111800', 1, 'E48', 12500, .16, 0, .04]]],
            ['06', 'banco', 'I', 'CB-122026', '2026-12-01 23:00', 'PUE', '03', 'MXN', [['Comisión por terminal punto de venta', '84121500', 1, 'E48', 890, .16]]],
        ] : [
            ['01', 'cable', 'I', 'F-1201', '2026-10-09 11:00', 'PUE', '03', 'MXN', [['Cable uso rudo 3x12 (rollo)', '26121600', 8, 'XRO', 2150, .16]]],
            ['02', 'import', 'I', 'INV-2026-702', '2026-10-21 02:00', 'PUE', '03', 'USD', [['Bearing kit SKF', '31171500', 50, 'H87', 18.4, null]], ['tc' => 18.1]],
            ['03', 'flete', 'I', 'T-3077', '2026-11-08 08:00', 'PUE', '03', 'MXN', [['Flete Cuernavaca–Puebla', '78101800', 1, 'E48', 5400, .16, 0, .04]]],
            ['04', 'luz', 'I', 'A-4702', '2026-11-19 12:00', 'PPD', '99', 'MXN', [['Lámpara LED para taller 100 W', '39111500', 16, 'H87', 1290, .16]]],
            ['05', 'net', 'I', 'TI-58900', '2026-12-01 07:00', 'PUE', '03', 'MXN', [['Servicio de internet empresarial diciembre', '81161700', 1, 'E48', 1724.14, .16]]],
            ['06', 'conta', 'I', 'H-90', '2026-12-08 18:00', 'PUE', '03', 'MXN', [['Honorarios contables noviembre', '84111500', 1, 'E48', 6500, .16, .10, .106667]]],
        ];
        $cargador->cargar($empresa, [['descarga_sat_oct_dic_2026.zip', $lista]]);
    }

    // ===== Registro de CFDI emitidos (XML de prueba timbrados a nombre de la empresa) =====
    private function emitidos(Empresa $empresa, array $clientes): void
    {
        if (CfdiEmitido::withTrashed()->where('empresa_id', $empresa->id)->exists()) {
            $this->info("{$empresa->nombre_corto} · CFDI emitidos: ya tenía, no se agregan");

            return;
        }
        $gen = (new RecibidosIluminadoraSeeder)->paraEmpresa($empresa);
        $gen->prefijo = '22222222';
        $serie = Serie::where('empresa_id', $empresa->id)->where('tipo', 'factura')->value('serie') ?? 'F';
        $seriePg = Serie::where('empresa_id', $empresa->id)->where('tipo', 'publico')->value('serie') ?? $serie;
        $arts = Articulo::where('empresa_id', $empresa->id)->where('activo', true)->orderBy('id')->get()->values();
        if ($arts->isEmpty()) {
            return;
        }
        $rec = fn (Cliente $c) => [$c->rfc, $c->razon_social, $c->codigo_postal, $c->regimen_fiscal, $c->uso_cfdi ?: 'G03'];
        $cli = fn (string $base) => $clientes[self::rfc($base)] ?? null;
        $morales = array_values(array_filter([$cli('CAI0809223L'), $cli('HRE1102157P'), $cli('COL0503148K'), $cli('DIS1207306M')]));
        $fisicas = array_values(array_filter([$cli('ROGA8505127H'), $cli('MELJ7903215T'), $cli('SAHM9211084K'), $cli('TOPL8807196R')]));
        if (! $morales || ! $fisicas) {
            return;
        }
        // Concepto del XML: [descripción, clave SAT, cantidad, unidad, precio sin IVA, tasa IVA o null si no es objeto]
        $conc = fn (int $k, float $cant) => [$arts[$k % $arts->count()]->descripcion, $arts[$k % $arts->count()]->clave_prod_serv, $cant, $arts[$k % $arts->count()]->clave_unidad,
            (float) $arts[$k % $arts->count()]->precio, is_numeric($arts[$k % $arts->count()]->iva) ? (float) $arts[$k % $arts->count()]->iva : null];
        $total = fn (array $cs) => round(collect($cs)->sum(fn ($c) => round($c[2] * $c[4], 2) * (1 + ($c[5] ?? 0))), 2);
        $emisor = ['emisor' => [$empresa->rfc, $empresa->razon_social, $empresa->regimen_fiscal]];
        $publico = [Sat::RFC_PUBLICO, 'PUBLICO EN GENERAL', $empresa->codigo_postal, '616', 'S01'];

        $ppd = [$conc(0, 6), $conc(1, 4)];
        $lista = [ // [clave, tipo, folio, fecha, método, forma, conceptos, extra]
            ['01', 'I', "{$serie}-1001", '2026-10-06 10:15', 'PUE', '03', [$conc(0, 2), $conc(2, 1)], ['receptor' => $rec($morales[0])]],
            ['02', 'I', "{$serie}-1002", '2026-10-14 12:40', 'PUE', '04', [$conc(1, 3)], ['receptor' => $rec($fisicas[0])]],
            ['03', 'I', "{$serie}-1003", '2026-10-27 09:05', 'PUE', '03', [$conc(3, 1), $conc(4, 2)], ['receptor' => $rec($morales[1 % count($morales)])]],
            ['04', 'I', "{$serie}-1004", '2026-11-04 16:20', 'PPD', '99', $ppd, ['receptor' => $rec($morales[0])]],
            ['05', 'I', "{$serie}-1005", '2026-11-12 11:00', 'PUE', '01', [$conc(2, 2)], ['receptor' => $rec($fisicas[1 % count($fisicas)])]],
            ['06', 'E', "{$serie}-1006", '2026-11-15 13:30', 'PUE', '03', [['Bonificación por pronto pago', '84111506', 1, 'ACT', round(($arts[0]->precio * 2) * 0.1, 2), is_numeric($arts[0]->iva) ? (float) $arts[0]->iva : null]],
                ['receptor' => $rec($morales[0]), 'rel' => ['01', '01']]],
            ['07', 'I', "{$seriePg}-1001", '2026-11-30 20:00', 'PUE', '01', [$conc(0, 5), $conc(1, 8)], ['receptor' => $publico]],
            ['08', 'I', "{$serie}-1007", '2026-12-01 10:10', 'PPD', '99', [$conc(4, 3)], ['receptor' => $rec($morales[1 % count($morales)])]],
            ['09', 'P', "{$serie}-1008", '2026-12-04 17:45', null, null, [], ['receptor' => $rec($morales[0]),
                'pagos' => [['04', 1, 'pago' => round($total($ppd) / 2, 2), 'tot' => $total($ppd), 'serie' => $serie, 'folio' => '1004']]]],
            ['10', 'I', "{$serie}-1009", '2026-12-03 09:30', 'PUE', '03', [$conc(3, 2)], ['receptor' => $rec($fisicas[2 % count($fisicas)])]],
            ['11', 'I', "{$serie}-1010", '2026-12-03 18:05', 'PUE', '03', [$conc(3, 2)], ['receptor' => $rec($fisicas[2 % count($fisicas)]), 'rel' => ['04', '10']]],
            ['12', 'I', "{$serie}-1011", '2026-12-08 12:00', 'PUE', '28', [$conc(1, 1), $conc(2, 1)], ['receptor' => $rec($morales[2 % count($morales)])]],
            ['13', 'I', "{$serie}-1012", '2026-12-10 10:45', 'PUE', '03', [$conc(0, 1)], ['receptor' => $rec($fisicas[3 % count($fisicas)])]],
        ];
        $carga = DB::table('cargas_emitidos')->insertGetId(['empresa_id' => $empresa->id, 'user_id' => $this->usuario, 'archivos' => 'emitidos_oct_dic_2026.zip', 'created_at' => now()]);
        $r = ['carga' => $carga, 'nuevos' => 0, 'restaurados' => 0, 'duplicados' => 0, 'periodos' => []];
        $ctrl = new CfdiEmitidoController;
        foreach ($lista as [$clave, $tipo, $folio, $fecha, $metodo, $forma, $conceptos, $extra]) {
            $r = $ctrl->registrar((int) $empresa->id, $gen->xml($empresa, $clave, '', $tipo, $folio, $fecha, $metodo, $forma, 'MXN', $conceptos, [...$emisor, ...$extra]), $r, $this->usuario);
        }
        krsort($r['periodos']);
        DB::table('cargas_emitidos')->where('id', $carga)->update(['leidos' => $r['nuevos'], 'nuevos' => $r['nuevos'], 'periodos' => implode(',', array_keys($r['periodos']))]);
        SysLog::registrar('emitidos', $empresa, 'Carga de CFDI emitidos', "{$empresa->nombre_corto} · {$r['nuevos']} nuevo(s) · emitidos_oct_dic_2026.zip (datos de prueba)", $this->usuario);

        // Estados: uno cancelado y sustituido (motivo 01), uno en proceso de cancelación y los de octubre y noviembre ya enviados al cliente
        $por = fn (string $clave) => CfdiEmitido::where('empresa_id', $empresa->id)->where('uuid', $gen->uuid($clave))->first();
        $por('10')?->update(['estado' => 'cancelado', 'motivo_cancelacion' => '01', 'folio_sustitucion' => $gen->uuid('11'), 'cancelacion_por' => $this->usuario,
            'cancelacion_solicitada_at' => '2026-12-03 18:20:00', 'cancelado_at' => '2026-12-03 18:20:00', 'cancelacion_nota' => 'Se capturó mal la cantidad; se reexpidió.']);
        $por('12')?->update(['estado' => 'en_proceso', 'motivo_cancelacion' => '03', 'cancelacion_por' => $this->usuario, 'cancelacion_solicitada_at' => '2026-12-09 09:00:00',
            'cancelacion_nota' => 'El cliente desistió de la compra.']);
        foreach (CfdiEmitido::where('empresa_id', $empresa->id)->where('fecha', '<', '2026-12-01')->where('receptor_rfc', '!=', Sat::RFC_PUBLICO)->with('cliente')->get() as $c) {
            if ($c->cliente?->correo) {
                $c->update(['enviado_at' => $c->fecha->copy()->addHour(), 'enviado_a' => $c->cliente->correo]);
            }
        }
        $this->info("{$empresa->nombre_corto} · CFDI emitidos: {$r['nuevos']} nuevo(s)");
    }
}
