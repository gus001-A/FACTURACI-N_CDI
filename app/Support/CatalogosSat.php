<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Catálogos del SAT (Anexo 20, CFDI 4.0) que usa el catálogo de artículos.
 * PRODUCTOS y UNIDADES son las claves de uso común que se precargan; el catálogo completo
 * (c_ClaveProdServ y c_ClaveUnidad del archivo catCFDI.xls del SAT) se carga con `php artisan sat:catalogos`.
 */
class CatalogosSat
{
    /** c_ObjetoImp */
    public const OBJETOS_IMPUESTO = [
        '01' => 'No objeto de impuesto',
        '02' => 'Sí objeto de impuesto',
        '03' => 'Sí objeto del impuesto y no obligado al desglose',
        '04' => 'Sí objeto del impuesto y no causa impuesto',
    ];

    /** Tratamiento del IVA trasladado. */
    public const IVA = [
        '0.16' => 'IVA 16 %',
        '0.08' => 'IVA 8 % (región fronteriza)',
        '0.00' => 'IVA tasa 0 %',
        'exento' => 'Exento de IVA',
    ];

    /** c_ClaveProdServ de uso común. */
    public const PRODUCTOS = [
        '01010101' => 'No existe en el catálogo',
        '84111506' => 'Servicios de facturación',
        '80101500' => 'Servicios de consultoría de negocios y administración corporativa',
        '80111600' => 'Servicios de personal temporal',
        '80131500' => 'Alquiler y arrendamiento de propiedad o edificación',
        '81112100' => 'Servicios de internet',
        '43211500' => 'Computadores',
        '43211503' => 'Computadores notebook',
        '44121600' => 'Suministros de escritorio',
        '44121700' => 'Instrumentos de escritura',
        '50202300' => 'Bebidas no alcohólicas',
        '50181900' => 'Pan y galletas y pastelitos dulces',
        '90101500' => 'Establecimientos para comer y beber',
        '90101501' => 'Restaurantes',
        '78101800' => 'Transporte de carga por carretera',
        '72101500' => 'Servicios de apoyo para la construcción',
        '85121500' => 'Servicios de médicos de atención primaria',
        '85121502' => 'Servicios de consulta de médicos de atención primaria',
        '85121800' => 'Laboratorios médicos',
        '86121700' => 'Universidades y politécnicos',
        '15101505' => 'Combustible diésel',
        '15101514' => 'Gasolina regular menor a 91 octanos',
        '15101515' => 'Gasolina premium mayor o igual a 91 octanos',
    ];

    /** c_ClaveUnidad de uso común: clave => [nombre, símbolo]. */
    public const UNIDADES = [
        'H87' => ['Pieza', 'pza'],
        'E48' => ['Unidad de servicio', null],
        'ACT' => ['Actividad', null],
        'XUN' => ['Unidad', null],
        'C62' => ['Uno', null],
        'EA' => ['Elemento', null],
        'KGM' => ['Kilogramo', 'kg'],
        'GRM' => ['Gramo', 'g'],
        'TNE' => ['Tonelada (tonelada métrica)', 't'],
        'LTR' => ['Litro', 'l'],
        'MLT' => ['Mililitro', 'ml'],
        'MTR' => ['Metro', 'm'],
        'MTK' => ['Metro cuadrado', 'm²'],
        'XBX' => ['Caja', null],
        'XPK' => ['Paquete', null],
        'KT' => ['Kit', null],
        'SET' => ['Conjunto', null],
        'LO' => ['Lote [unidad de adquisición]', null],
        'HUR' => ['Hora', 'h'],
        'DAY' => ['Día', 'd'],
        'MON' => ['Mes', null],
        'ANN' => ['Año', 'a'],
        'A9' => ['Tarifa', null],
        'E51' => ['Trabajo', null],
    ];

    /** c_MetodoPago */
    public const METODOS_PAGO = [
        'PUE' => 'Pago en una sola exhibición',
        'PPD' => 'Pago en parcialidades o diferido',
    ];

    /** c_Periodicidad (información global, público en general). */
    public const PERIODICIDADES = ['01' => 'Diario', '02' => 'Semanal', '03' => 'Quincenal', '04' => 'Mensual', '05' => 'Bimestral'];

    /** c_Meses: 01–12 meses; 13–18 bimestres. */
    public const MESES = [
        '01' => 'Enero', '02' => 'Febrero', '03' => 'Marzo', '04' => 'Abril', '05' => 'Mayo', '06' => 'Junio', '07' => 'Julio', '08' => 'Agosto',
        '09' => 'Septiembre', '10' => 'Octubre', '11' => 'Noviembre', '12' => 'Diciembre',
        '13' => 'Enero-Febrero', '14' => 'Marzo-Abril', '15' => 'Mayo-Junio', '16' => 'Julio-Agosto', '17' => 'Septiembre-Octubre', '18' => 'Noviembre-Diciembre',
    ];

    /** c_Moneda de uso común. */
    public const MONEDAS = ['MXN' => 'Peso mexicano', 'USD' => 'Dólar americano', 'EUR' => 'Euro'];

    /** Retenciones federales comunes (tasa => nombre). */
    public const RETENCIONES_ISR = ['0.100000' => 'ISR 10 %', '0.012500' => 'ISR 1.25 % (RESICO)'];

    public const RETENCIONES_IVA = ['0.106667' => 'IVA 10.6667 % (dos terceras partes)', '0.060000' => 'IVA 6 %', '0.040000' => 'IVA 4 % (autotransporte)'];

    /** Búsqueda en c_ClaveProdServ por clave o por palabras de la descripción. */
    public static function buscarProductos(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $consulta = DB::table('sat_productos');
        if (ctype_digit($q)) {
            $consulta->where('clave', 'like', $q.'%');
        } else {
            foreach (preg_split('/\s+/', $q) as $palabra) {
                $consulta->where(fn ($w) => $w->where('descripcion', 'like', "%{$palabra}%")->orWhere('similares', 'like', "%{$palabra}%"));
            }
        }

        return $consulta->orderByRaw('length(descripcion)')->limit(40)->get(['clave', 'descripcion'])->all();
    }

    /** Unidad sugerida según el tipo de artículo. */
    public const UNIDAD_POR_TIPO = ['producto' => 'H87', 'servicio' => 'E48'];
}
