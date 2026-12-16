<?php

namespace App\Support;

/**
 * Cálculo de un comprobante CFDI 4.0 de ingreso (impuestos por concepto).
 * Importe = cantidad × valor unitario; base = importe − descuento; traslados y retenciones sobre la base, redondeados a 2 decimales.
 * Total = subtotal − descuento + traslados − retenciones.
 */
class CalculoCfdi
{
    /** Completa un concepto con su importe e impuestos. */
    public static function concepto(array $c): array
    {
        $importe = round((float) $c['cantidad'] * (float) $c['valor_unitario'], 2);
        $descuento = round(min((float) ($c['descuento'] ?? 0), $importe), 2);
        $base = $importe - $descuento;
        $objeto = $c['objeto_imp'] ?? '02';
        $conImpuestos = $objeto === '02';
        $iva = $conImpuestos ? ($c['iva'] ?? '0.16') : 'exento';
        $tasaIva = is_numeric($iva) ? (float) $iva : 0.0;
        $isr = $conImpuestos && ! empty($c['ret_isr_tasa']) ? (float) $c['ret_isr_tasa'] : null;
        $retIva = $conImpuestos && ! empty($c['ret_iva_tasa']) ? (float) $c['ret_iva_tasa'] : null;

        return [...$c,
            'importe' => $importe, 'descuento' => $descuento, 'objeto_imp' => $objeto, 'iva' => $iva,
            'iva_importe' => round($base * $tasaIva, 2),
            'ret_isr_tasa' => $isr, 'ret_isr' => $isr ? round($base * $isr, 2) : 0.0,
            'ret_iva_tasa' => $retIva, 'ret_iva' => $retIva ? round($base * $retIva, 2) : 0.0,
        ];
    }

    /**
     * Totales del comprobante a partir de conceptos ya calculados.
     *
     * @param  list<array>  $conceptos
     */
    public static function totales(array $conceptos): array
    {
        $c = collect($conceptos);
        $base = fn ($x) => $x['importe'] - $x['descuento'];
        $t = [
            'subtotal' => round($c->sum('importe'), 2),
            'descuento' => round($c->sum('descuento'), 2),
            'iva_16' => round($c->where('iva', '0.16')->sum('iva_importe'), 2),
            'iva_8' => round($c->where('iva', '0.08')->sum('iva_importe'), 2),
            'base_iva_0' => round($c->where('objeto_imp', '02')->where('iva', '0.00')->sum($base), 2),
            'base_exenta' => round($c->filter(fn ($x) => $x['objeto_imp'] === '02' && $x['iva'] === 'exento')->sum($base), 2),
            'ret_isr' => round($c->sum('ret_isr'), 2),
            'ret_iva' => round($c->sum('ret_iva'), 2),
        ];
        $t['total'] = round($t['subtotal'] - $t['descuento'] + $t['iva_16'] + $t['iva_8'] - $t['ret_isr'] - $t['ret_iva'], 2);

        return $t;
    }

    /** Valor unitario a partir del precio final por unidad (cálculo inverso de impuestos). */
    public static function valorDesdePrecioFinal(float $precio, array $c): float
    {
        if (($c['objeto_imp'] ?? '02') !== '02') {
            return round($precio, 6);
        }
        $factor = 1 + (is_numeric($c['iva'] ?? null) ? (float) $c['iva'] : 0) - (float) ($c['ret_isr_tasa'] ?? 0) - (float) ($c['ret_iva_tasa'] ?? 0);

        return round($precio / max($factor, 0.01), 6);
    }

    /**
     * Base (importe sin IVA, cantidad 1) cuyo IVA redondeado da exactamente el total capturado; p. ej. 500 con IVA 16 % → 431.04 + 68.96.
     * Si ningún centavo lo cuadra, la base más cercana.
     */
    public static function baseDesdeTotal(float $total, float $tasa): float
    {
        $base = round($total / (1 + $tasa), 2);
        foreach ([0, 0.01, -0.01, 0.02, -0.02] as $d) {
            $b = round($base + $d, 2);
            if (abs($b + round($b * $tasa, 2) - $total) < 0.001) {
                return $b;
            }
        }

        return $base;
    }
}
