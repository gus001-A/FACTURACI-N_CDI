<?php

namespace App\Support;

/**
 * Catálogos del SAT para el emisor (CFDI 4.0).
 * Más adelante se cargarán todos los catálogos del SAT en base de datos; por ahora el de régimen fiscal vive aquí.
 */
class Sat
{
    /** c_RegimenFiscal: clave => [descripción, aplica a física, aplica a moral] */
    public const REGIMENES = [
        '601' => ['General de Ley Personas Morales', false, true],
        '603' => ['Personas Morales con Fines no Lucrativos', false, true],
        '605' => ['Sueldos y Salarios e Ingresos Asimilados a Salarios', true, false],
        '606' => ['Arrendamiento', true, false],
        '607' => ['Régimen de Enajenación o Adquisición de Bienes', true, false],
        '608' => ['Demás ingresos', true, false],
        '610' => ['Residentes en el Extranjero sin Establecimiento Permanente en México', true, true],
        '611' => ['Ingresos por Dividendos (socios y accionistas)', true, false],
        '612' => ['Personas Físicas con Actividades Empresariales y Profesionales', true, false],
        '614' => ['Ingresos por intereses', true, false],
        '615' => ['Régimen de los ingresos por obtención de premios', true, false],
        '616' => ['Sin obligaciones fiscales', true, false],
        '620' => ['Sociedades Cooperativas de Producción que optan por diferir sus ingresos', false, true],
        '621' => ['Incorporación Fiscal', true, false],
        '622' => ['Actividades Agrícolas, Ganaderas, Silvícolas y Pesqueras', false, true],
        '623' => ['Opcional para Grupos de Sociedades', false, true],
        '624' => ['Coordinados', false, true],
        '625' => ['Régimen de las Actividades Empresariales con ingresos a través de Plataformas Tecnológicas', true, false],
        '626' => ['Régimen Simplificado de Confianza', true, true],
    ];

    /** Catálogo c_FormaPago del SAT. */
    public const FORMAS_PAGO = [
        '01' => 'Efectivo', '02' => 'Cheque nominativo', '03' => 'Transferencia electrónica de fondos', '04' => 'Tarjeta de crédito',
        '05' => 'Monedero electrónico', '06' => 'Dinero electrónico', '08' => 'Vales de despensa', '12' => 'Dación en pago',
        '13' => 'Pago por subrogación', '14' => 'Pago por consignación', '15' => 'Condonación', '17' => 'Compensación', '23' => 'Novación',
        '24' => 'Confusión', '25' => 'Remisión de deuda', '26' => 'Prescripción o caducidad', '27' => 'A satisfacción del acreedor',
        '28' => 'Tarjeta de débito', '29' => 'Tarjeta de servicios', '30' => 'Aplicación de anticipos', '31' => 'Intermediario pagos', '99' => 'Por definir',
    ];

    /** Tipos de documento que llevan serie y folio propios. */
    public const TIPOS_SERIE = [
        'factura' => ['nombre' => 'Factura', 'color' => '#6d5dfc', 'descripcion' => 'Facturación masiva e individual (CFDI de ingreso).'],
        'publico' => ['nombre' => 'Público en general', 'color' => '#0d9488', 'descripcion' => 'Factura global a público en general.'],
        'pago' => ['nombre' => 'Complemento de pago', 'color' => '#16a34a', 'descripcion' => 'Recibos electrónicos de pago (CFDI tipo P) de las facturas PPD.'],
        'prefactura' => ['nombre' => 'Prefactura', 'color' => '#2563eb', 'descripcion' => 'Borradores para revisión antes de timbrar.'],
    ];

    public const RFC_REGEX = '/^([A-ZÑ&]{3,4})(\d{6})([A-Z\d]{3})$/u';

    public const RFC_PUBLICO = 'XAXX010101000';

    public const RFC_EXTRANJERO = 'XEXX010101000';

    /**
     * c_UsoCFDI (CFDI 4.0): clave => [descripción, física, moral, regímenes del receptor con los que aplica].
     */
    public const USOS_CFDI = [
        'G01' => ['Adquisición de mercancías', true, true, self::REG_ACTIVIDAD],
        'G02' => ['Devoluciones, descuentos o bonificaciones', true, true, self::REG_ACTIVIDAD],
        'G03' => ['Gastos en general', true, true, self::REG_ACTIVIDAD],
        'I01' => ['Construcciones', true, true, self::REG_ACTIVIDAD],
        'I02' => ['Mobiliario y equipo de oficina por inversiones', true, true, self::REG_ACTIVIDAD],
        'I03' => ['Equipo de transporte', true, true, self::REG_ACTIVIDAD],
        'I04' => ['Equipo de cómputo y accesorios', true, true, self::REG_ACTIVIDAD],
        'I05' => ['Dados, troqueles, moldes, matrices y herramental', true, true, self::REG_ACTIVIDAD],
        'I06' => ['Comunicaciones telefónicas', true, true, self::REG_ACTIVIDAD],
        'I07' => ['Comunicaciones satelitales', true, true, self::REG_ACTIVIDAD],
        'I08' => ['Otra maquinaria y equipo', true, true, self::REG_ACTIVIDAD],
        'D01' => ['Honorarios médicos, dentales y gastos hospitalarios', true, false, self::REG_DEDUCCIONES],
        'D02' => ['Gastos médicos por incapacidad o discapacidad', true, false, self::REG_DEDUCCIONES],
        'D03' => ['Gastos funerales', true, false, self::REG_DEDUCCIONES],
        'D04' => ['Donativos', true, false, self::REG_DEDUCCIONES],
        'D05' => ['Intereses reales efectivamente pagados por créditos hipotecarios (casa habitación)', true, false, self::REG_DEDUCCIONES],
        'D06' => ['Aportaciones voluntarias al SAR', true, false, self::REG_DEDUCCIONES],
        'D07' => ['Primas por seguros de gastos médicos', true, false, self::REG_DEDUCCIONES],
        'D08' => ['Gastos de transportación escolar obligatoria', true, false, self::REG_DEDUCCIONES],
        'D09' => ['Depósitos en cuentas para el ahorro, primas que tengan como base planes de pensiones', true, false, self::REG_DEDUCCIONES],
        'D10' => ['Pagos por servicios educativos (colegiaturas)', true, false, self::REG_DEDUCCIONES],
        'S01' => ['Sin efectos fiscales', true, true, self::REG_TODOS],
        'CP01' => ['Pagos', true, true, self::REG_TODOS],
        'CN01' => ['Nómina', true, false, ['605']],
    ];

    private const REG_ACTIVIDAD = ['601', '603', '606', '612', '620', '621', '622', '623', '624', '625', '626'];

    private const REG_DEDUCCIONES = ['605', '606', '607', '608', '611', '612', '614', '615', '625'];

    private const REG_TODOS = ['601', '603', '605', '606', '607', '608', '610', '611', '612', '614', '615', '616', '620', '621', '622', '623', '624', '625', '626'];

    /** c_Pais (los más usados): clave ISO 3166-1 alfa-3 => nombre. */
    public const PAISES = [
        'MEX' => 'México', 'USA' => 'Estados Unidos', 'CAN' => 'Canadá', 'GTM' => 'Guatemala', 'BLZ' => 'Belice', 'SLV' => 'El Salvador', 'HND' => 'Honduras',
        'NIC' => 'Nicaragua', 'CRI' => 'Costa Rica', 'PAN' => 'Panamá', 'CUB' => 'Cuba', 'DOM' => 'República Dominicana', 'PRI' => 'Puerto Rico',
        'COL' => 'Colombia', 'VEN' => 'Venezuela', 'ECU' => 'Ecuador', 'PER' => 'Perú', 'BOL' => 'Bolivia', 'CHL' => 'Chile', 'ARG' => 'Argentina',
        'URY' => 'Uruguay', 'PRY' => 'Paraguay', 'BRA' => 'Brasil', 'ESP' => 'España', 'PRT' => 'Portugal', 'FRA' => 'Francia', 'DEU' => 'Alemania',
        'ITA' => 'Italia', 'GBR' => 'Reino Unido', 'IRL' => 'Irlanda', 'NLD' => 'Países Bajos', 'BEL' => 'Bélgica', 'CHE' => 'Suiza', 'AUT' => 'Austria',
        'SWE' => 'Suecia', 'NOR' => 'Noruega', 'DNK' => 'Dinamarca', 'FIN' => 'Finlandia', 'POL' => 'Polonia', 'CHN' => 'China', 'JPN' => 'Japón',
        'KOR' => 'Corea del Sur', 'TWN' => 'Taiwán', 'IND' => 'India', 'SGP' => 'Singapur', 'ISR' => 'Israel', 'ARE' => 'Emiratos Árabes Unidos',
        'AUS' => 'Australia', 'NZL' => 'Nueva Zelanda',
    ];

    /** Régimen capital que no debe ir en el nombre del receptor (CFDI 4.0). */
    public const REGIMEN_CAPITAL_REGEX = '/[\s,]+(S\.?\s?A\.?\s?P\.?\s?I\.?|S\.?\s?A\.?\s?B\.?|S\.?\s?A\.?|S\.?\s?DE\s?R\.?\s?L\.?|S\.?\s?C\.?|A\.?\s?C\.?|S\.?\s?A\.?\s?S\.?|S\.?\s?C\.?\s?P\.?)(\s+DE\s+(C\.?\s?V\.?|R\.?\s?L\.?|I\.?\s?P\.?))*\.?$/u';

    public static function esGenerico(string $rfc): bool
    {
        return in_array($rfc, [self::RFC_PUBLICO, self::RFC_EXTRANJERO], true);
    }

    /** Dígito verificador de la homoclave (último carácter del RFC). */
    public static function digitoVerificador(string $rfc): ?string
    {
        if (! preg_match(self::RFC_REGEX, $rfc)) {
            return null;
        }
        $dic = '0123456789ABCDEFGHIJKLMN&OPQRSTUVWXYZ Ñ';
        $c = mb_str_split(mb_strlen($rfc) === 12 ? ' '.$rfc : $rfc);
        $suma = 0;
        for ($i = 0; $i < 12; $i++) {
            $suma += mb_strpos($dic, $c[$i]) * (13 - $i);
        }
        $m = $suma % 11;

        return $m === 0 ? '0' : (11 - $m === 10 ? 'A' : (string) (11 - $m));
    }

    public static function rfcVerificado(string $rfc): bool
    {
        return self::esGenerico($rfc) || self::digitoVerificador($rfc) === mb_substr($rfc, -1);
    }

    public static function usos(): array
    {
        return collect(self::USOS_CFDI)->map(fn ($u, $k) => ['value' => $k, 'label' => "$k · {$u[0]}", 'fisica' => $u[1], 'moral' => $u[2], 'regimenes' => $u[3]])->values()->all();
    }

    public static function paises(): array
    {
        return collect(self::PAISES)->map(fn ($n, $k) => ['value' => $k, 'label' => $n])->values()->all();
    }

    public static function esMoral(string $rfc): bool
    {
        return mb_strlen($rfc) === 12;
    }

    public static function regimenes(): array
    {
        return collect(self::REGIMENES)->map(fn ($r, $k) => ['value' => (string) $k, 'label' => "$k · {$r[0]}", 'fisica' => $r[1], 'moral' => $r[2]])->values()->all();
    }

    public static function tipos(): array
    {
        return collect(self::TIPOS_SERIE)->map(fn ($t, $k) => ['value' => $k, 'label' => $t['nombre'], ...$t])->values()->all();
    }

    /** Entidades federativas para el domicilio. */
    public const ESTADOS = [
        'Aguascalientes', 'Baja California', 'Baja California Sur', 'Campeche', 'Chiapas', 'Chihuahua', 'Ciudad de México', 'Coahuila',
        'Colima', 'Durango', 'Estado de México', 'Guanajuato', 'Guerrero', 'Hidalgo', 'Jalisco', 'Michoacán', 'Morelos', 'Nayarit',
        'Nuevo León', 'Oaxaca', 'Puebla', 'Querétaro', 'Quintana Roo', 'San Luis Potosí', 'Sinaloa', 'Sonora', 'Tabasco', 'Tamaulipas',
        'Tlaxcala', 'Veracruz', 'Yucatán', 'Zacatecas',
    ];
}
