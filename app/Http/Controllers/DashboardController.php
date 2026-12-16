<?php

namespace App\Http\Controllers;

use App\Models\CfdiEmitido;
use App\Models\Empresa;
use App\Models\Giro;
use App\Models\MovimientoBancario;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Resumen: empresas del usuario con los folios de sus giros (notas de venta) e indicadores del mes. */
class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $u = $request->user();
        $empresas = ($u->esSuper() ? Empresa::activas() : $u->empresas()->where('activo', true))
            ->with('giros')
            ->orderBy('nombre_corto')->get();

        return Inertia::render('Dashboard', [
            'empresas' => $empresas->map(fn (Empresa $e) => [
                ...$e->only('id', 'rfc', 'nombre_corto', 'razon_social', 'color'),
                'logo_url' => $e->logo ? '/storage/'.$e->logo : null,
                'notas' => $u->puedeEn($e, 'notas'),
                'giros' => $e->giros->map(fn (Giro $g) => [
                    'id' => $g->id,
                    'giro' => $g->nombre,
                    'color' => $g->color,
                    'ultimo' => $g->ultimo(),
                    'proximo' => $g->siguiente(),
                ]),
            ]),
            'indicadores' => $this->indicadores($request),
            'puedeConfigurar' => $u->esSuper(),
        ]);
    }

    /**
     * Indicadores del mes en la empresa de trabajo, según los permisos del usuario
     * (el capturista solo ve lo que él facturó y sus prefacturas; sin permiso de conciliar no ve el banco).
     */
    private function indicadores(Request $request): array
    {
        $u = $request->user();
        $e = $u->empresaDeTrabajo();
        $mes = now()->startOfMonth();
        $vacio = ['facturas' => 0, 'facturado' => 0, 'prefacturas' => 0, 'notas' => 0, 'ventas' => 0, 'ingresos' => 0, 'egresos' => 0, 'banco' => false,
            'empresa' => $e?->nombre_corto, 'mes' => mb_strtolower(now()->locale('es')->translatedFormat('F Y'))];
        if (! $e) {
            return $vacio;
        }
        $consulta = $u->puedeEn($e, 'consultar');
        $facturas = CfdiEmitido::where('empresa_id', $e->id)->where('tipo', 'I')->where('estado', '!=', 'cancelado')->where('fecha', '>=', $mes)
            ->when(! $consulta, fn ($q) => $q->where('created_by', $u->id));
        $notas = NotaVenta::where('empresa_id', $e->id)->where('estado', 'vigente');
        $banco = $u->puedeEn($e, 'conciliar');
        $movs = MovimientoBancario::where('empresa_id', $e->id)->where('fecha', '>=', $mes->toDateString());

        return [...$vacio,
            'facturas' => (clone $facturas)->count(),
            'facturado' => round((float) (clone $facturas)->sum('total'), 2),
            'prefacturas' => $u->puedeEn($e, 'prefacturas') ? Prefactura::where('empresa_id', $e->id)->whereIn('estado', ['borrador', 'lista'])
                ->when(! $u->esSuper() && ! $u->esAdmin(), fn ($q) => $q->where('created_by', $u->id))->count() : 0,
            'notas' => $u->puedeEn($e, 'notas') ? (clone $notas)->whereNull('cfdi_emitido_id')->count() : 0,
            'ventas' => $u->puedeEn($e, 'notas') ? round((float) (clone $notas)->where('fecha', '>=', $mes->toDateString())->sum('total'), 2) : 0,
            'ingresos' => $banco ? round((float) (clone $movs)->sum('deposito'), 2) : 0,
            'egresos' => $banco ? round((float) (clone $movs)->sum('retiro'), 2) : 0,
            'banco' => $banco,
        ];
    }
}
