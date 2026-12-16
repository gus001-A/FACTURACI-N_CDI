<?php

namespace App\Support;

use App\Models\CfdiEmitido;
use App\Models\Empresa;
use Illuminate\Support\Collection;

/** Saldos de las facturas PPD según los complementos de pago vigentes de la empresa. */
class Cobranza
{
    /** @return array<string, array{pagado: float, parcialidades: int}> por UUID */
    public static function pagos(Empresa $empresa): array
    {
        $r = [];
        foreach (CfdiEmitido::where('empresa_id', $empresa->id)->where('tipo', 'P')->where('estado', '!=', 'cancelado')->get(['uuid', 'pagos']) as $p) {
            foreach ($p->pagos ?? [] as $pg) {
                foreach ($pg['documentos'] ?? [] as $d) {
                    $k = mb_strtoupper($d['uuid']);
                    $r[$k]['pagado'] = round(($r[$k]['pagado'] ?? 0) + $d['pagado'], 2);
                    $r[$k]['parcialidades'] = max($r[$k]['parcialidades'] ?? 0, (int) ($d['parcialidad'] ?? 0), ($r[$k]['parcialidades'] ?? 0) + 1);
                }
            }
        }

        return $r;
    }

    /** Facturas de ingreso PPD vigentes en MXN con saldo por cobrar. */
    public static function pendientes(Empresa $empresa, ?string $rfc = null): Collection
    {
        $pagos = self::pagos($empresa);

        return CfdiEmitido::where('empresa_id', $empresa->id)->where('tipo', 'I')->where('metodo_pago', 'PPD')->where('estado', 'vigente')->where('moneda', 'MXN')
            ->when($rfc, fn ($q) => $q->where('receptor_rfc', $rfc))->orderBy('fecha')->get()
            ->map(function (CfdiEmitido $c) use ($pagos) {
                $p = $pagos[mb_strtoupper($c->uuid)] ?? ['pagado' => 0, 'parcialidades' => 0];
                $c->setAttribute('saldo', round(max(0, $c->total - $p['pagado']), 2));
                $c->setAttribute('parcialidad', $p['parcialidades'] + 1);

                return $c;
            })->filter(fn ($c) => $c->saldo > 0.009)->values();
    }
}
