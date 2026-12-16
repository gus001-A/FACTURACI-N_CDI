<?php

namespace App\Http\Controllers;

use App\Models\SysLog;
use App\Models\User;
use App\Support\Bitacora;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bitácora de movimientos de los usuarios, redactada en lenguaje claro.
 * El súper usuario ve todo; el administrador, lo ocurrido en sus empresas y lo suyo.
 */
class BitacoraController extends Controller
{
    public function index(Request $request): Response
    {
        $f = $this->filtros($request);
        $q = $this->consulta($request, $f);
        $pagina = (clone $q)->with(['usuario:id,name,rol', 'empresa:id,nombre_corto'])->orderByDesc('created_at')->orderByDesc('id')->paginate(50)->withQueryString();

        $ids = $this->empresasVisibles($request);

        return Inertia::render('Bitacora/Index', [
            'filtros' => $f,
            'movimientos' => Bitacora::redactar(collect($pagina->items())),
            'pagina' => ['actual' => $pagina->currentPage(), 'ultima' => $pagina->lastPage(), 'total' => $pagina->total(), 'desde' => $pagina->firstItem(), 'hasta' => $pagina->lastItem()],
            'resumen' => [
                'total' => $pagina->total(),
                'usuarios' => (clone $q)->whereNotNull('usuario_id')->distinct()->count('usuario_id'),
                'accesos' => (clone $q)->where('accion', 'Inicio de sesión')->count(),
                'fallidos' => (clone $q)->where('accion', 'Acceso fallido')->count(),
                'fiscal' => (clone $q)->where(fn ($w) => $w->where('accion', 'like', 'CFDI timbrado%')->orWhere('accion', 'like', 'Complemento de pago timbrado%'))->count(),
            ],
            'usuarios' => User::withTrashed()->when($ids !== null, fn ($u) => $u->where(fn ($w) => $w->whereKey($request->user()->id)
                ->orWhereHas('empresas', fn ($e) => $e->whereIn('empresas.id', $ids))))->orderBy('name')->get(['id', 'name', 'usuario'])
                ->map(fn ($u) => ['value' => $u->id, 'label' => "{$u->name} ({$u->usuario})"]),
            'empresas' => $request->user()->empresasDisponibles()->map(fn ($e) => ['value' => $e->id, 'label' => $e->nombre_corto])->values(),
            'modulos' => collect(Bitacora::MODULOS)->map(fn ($n, $k) => ['value' => $k, 'label' => $n])->values(),
            'tipos' => Bitacora::TIPOS,
        ]);
    }

    public function exportar(Request $request): StreamedResponse
    {
        $f = $this->filtros($request);
        $logs = $this->consulta($request, $f)->with(['usuario:id,name,rol', 'empresa:id,nombre_corto'])->orderByDesc('created_at')->orderByDesc('id')->limit(20000)->get();
        $libro = new Spreadsheet;
        $h = $libro->getActiveSheet()->setTitle('Bitácora');
        $h->setCellValue('A1', 'Bitácora de movimientos · '.($f['desde'] ? "del {$f['desde']} " : '').($f['hasta'] ? "al {$f['hasta']}" : '').' · generada el '.now()->format('d/m/Y H:i'));
        $h->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $h->fromArray(['Fecha', 'Hora', 'Qué pasó', 'Usuario', 'Módulo', 'Empresa', 'Detalle', 'IP'], null, 'A3');
        $h->getStyle('A3:H3')->getFont()->setBold(true);
        $r = 4;
        foreach ($logs->chunk(500) as $parte) {
            foreach (Bitacora::redactar($parte) as $m) {
                $h->fromArray([substr($m['fecha'], 0, 10), substr($m['fecha'], 11, 5), $m['frase'], $m['usuario'], $m['modulo'], $m['empresa'], $m['detalle'], $m['ip']], null, "A{$r}");
                $r++;
            }
        }
        foreach (['A' => 12, 'B' => 8, 'C' => 80, 'D' => 26, 'E' => 22, 'F' => 14, 'G' => 60, 'H' => 15] as $c => $w) {
            $h->getColumnDimension($c)->setWidth($w);
        }
        $h->freezePane('A4');
        SysLog::registrar('usuarios', $request->user(), 'Descarga de bitácora', ($r - 4).' movimiento(s)');

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'), 'Bitacora '.now()->format('Y-m-d').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function filtros(Request $request): array
    {
        $d = $request->validate([
            'desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date', 'after_or_equal:desde'], 'usuario' => ['nullable', 'integer'],
            'modulo' => ['nullable', Rule::in(array_keys(Bitacora::MODULOS))], 'empresa' => ['nullable', 'integer'], 'buscar' => ['nullable', 'string', 'max:100'],
        ]);

        return [
            'desde' => $d['desde'] ?? now()->subDays(29)->toDateString(), 'hasta' => $d['hasta'] ?? now()->toDateString(),
            'usuario' => $d['usuario'] ?? null, 'modulo' => $d['modulo'] ?? null, 'empresa' => $d['empresa'] ?? null, 'buscar' => trim($d['buscar'] ?? ''),
        ];
    }

    /** null = todas (súper usuario); si no, las empresas del administrador. */
    private function empresasVisibles(Request $request): ?array
    {
        return $request->user()->esSuper() ? null : $request->user()->empresas()->pluck('empresas.id')->all();
    }

    private function consulta(Request $request, array $f): Builder
    {
        $ids = $this->empresasVisibles($request);
        $yo = $request->user()->id;

        return SysLog::query()
            ->when($ids !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('empresa_id', $ids)->orWhere('usuario_id', $yo)))
            ->where('created_at', '>=', $f['desde'].' 00:00:00')->where('created_at', '<=', $f['hasta'].' 23:59:59')
            ->when($f['usuario'], fn ($q, $u) => $q->where('usuario_id', $u))
            ->when($f['modulo'], fn ($q, $m) => $q->where('modulo', $m))
            ->when($f['empresa'], fn ($q, $e) => $q->where('empresa_id', $e))
            ->when($f['buscar'] !== '', function ($q) use ($f) {
                $t = '%'.str_replace(['%', '_'], ['\%', '\_'], $f['buscar']).'%';
                $q->where(fn ($w) => $w->where('accion', 'like', $t)->orWhere('detalle', 'like', $t)->orWhere('registro', 'like', $t)
                    ->orWhereHas('usuario', fn ($u) => $u->where('name', 'like', $t)->orWhere('usuario', 'like', $t)));
            });
    }
}
