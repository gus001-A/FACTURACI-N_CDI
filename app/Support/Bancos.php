<?php

namespace App\Support;

/** Bancos que operan en México con su clave en la CLABE (3 primeros dígitos). */
class Bancos
{
    public const TODOS = [
        '002' => 'Banamex', '006' => 'Bancomext', '009' => 'Banobras', '012' => 'BBVA Bancomer', '014' => 'Santander', '019' => 'Banjército',
        '021' => 'HSBC', '030' => 'BanBajío', '036' => 'Inbursa', '042' => 'Mifel', '044' => 'Scotiabank', '058' => 'Banregio',
        '059' => 'Invex', '060' => 'Bansi', '062' => 'Afirme', '072' => 'Banorte', '106' => 'Bank of America', '112' => 'Monex',
        '113' => 'Ve por Más', '127' => 'Banco Azteca', '128' => 'Autofin', '130' => 'Compartamos', '132' => 'Multiva', '133' => 'Actinver',
        '136' => 'Intercam', '137' => 'BanCoppel', '140' => 'Consubanco', '143' => 'CIBanco', '145' => 'Bbase', '147' => 'Bankaool',
        '166' => 'Banco del Bienestar', '638' => 'Nu México', '722' => 'Mercado Pago', '728' => 'Spin by OXXO',
    ];

    public static function nombres(): array
    {
        $n = array_values(self::TODOS);
        sort($n);

        return [...$n, 'Otro'];
    }

    /** Banco al que pertenece una CLABE. */
    public static function deClabe(string $clabe): ?string
    {
        return self::TODOS[substr($clabe, 0, 3)] ?? null;
    }

    /** Valida el dígito verificador de la CLABE (pesos 3, 7, 1). */
    public static function clabeValida(string $clabe): bool
    {
        if (! preg_match('/^\d{18}$/', $clabe)) {
            return false;
        }
        $pesos = [3, 7, 1];
        $suma = 0;
        for ($i = 0; $i < 17; $i++) {
            $suma += ((int) $clabe[$i] * $pesos[$i % 3]) % 10;
        }

        return (10 - $suma % 10) % 10 === (int) $clabe[17];
    }

    /** Completa el dígito verificador (para datos de ejemplo). */
    public static function conVerificador(string $diecisiete): string
    {
        foreach (range(0, 9) as $d) {
            if (self::clabeValida($diecisiete.$d)) {
                return $diecisiete.$d;
            }
        }

        return $diecisiete.'0';
    }
}
