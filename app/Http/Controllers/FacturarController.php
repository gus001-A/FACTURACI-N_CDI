<?php

namespace App\Http\Controllers;

use App\Models\CfdiEmitido;
use App\Models\Cliente;
use App\Models\ConceptoPrefactura;
use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Support\CatalogosSat;
use App\Support\Cobranza;
use App\Support\Comprobante;
use App\Support\Facturador;
use App\Support\Sat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Facturar (permiso «facturar»): factura individual, público en general (factura global) y facturación masiva desde Excel.
 * Las tres capturan un CFDI 4.0 de ingreso, se validan con las reglas de Comprobante y se timbran con Facturador.
 */
class FacturarController extends Controller
{
    public function individual(Request $request): Response
    {
        $empresa = $this->empresa($request);

        return Inertia::render('Facturar/Individual', Comprobante::formulario($empresa, null, false, ['factura', 'publico']));
    }

    public function publico(Request $request): Response
    {
        $empresa = $this->empresa($request);
        $pendientes = ConceptoPrefactura::whereNotNull('nota_venta_id')->whereHas('prefactura', fn ($q) => $q->whereIn('estado', ['borrador', 'lista']))->pluck('nota_venta_id');
        $notas = NotaVenta::with('conceptos.articulo:id,iva,objeto_imp')->where('empresa_id', $empresa->id)->where('estado', 'vigente')->whereNull('cliente_id')
            ->whereNull('cfdi_emitido_id')->whereNotIn('id', $pendientes)->orderBy('fecha')->limit(1000)->get();

        return Inertia::render('Facturar/Publico', [
            'empresa' => $this->datosEmpresa($empresa),
            'series' => $this->series($empresa, ['publico', 'factura']),
            // Notas a público aún sin facturar, con su importe separado por tasa de IVA según el artículo
            'notas' => $notas->map(function (NotaVenta $n) {
                $tasa = fn ($c) => $c->articulo && $c->articulo->objeto_imp === '02' ? $c->articulo->iva : '0.16';

                return ['id' => $n->id, 'folio' => $n->folio, 'fecha' => $n->fecha->format('Y-m-d'), 'total' => $n->total,
                    'con16' => round($n->conceptos->filter(fn ($c) => $tasa($c) === '0.16')->sum('importe'), 2),
                    'tasa0' => round($n->conceptos->filter(fn ($c) => $tasa($c) === '0.00')->sum('importe'), 2),
                    'exento' => round($n->conceptos->filter(fn ($c) => ! in_array($tasa($c), ['0.16', '0.00'], true))->sum('importe'), 2)];
            })->filter(fn ($n) => $n['con16'] + $n['tasa0'] + $n['exento'] > 0)->values(),
            'catalogos' => $this->catalogos(['formas', 'metodos', 'periodicidades', 'meses']),
        ]);
    }

    public function masiva(Request $request): Response
    {
        $empresa = $this->empresa($request);

        return Inertia::render('Facturar/Masiva', [
            'empresa' => $this->datosEmpresa($empresa),
            'series' => $this->series($empresa, ['factura']),
            'clientes' => Cliente::where('activo', true)->whereNotIn('rfc', [Sat::RFC_PUBLICO])->orderBy('razon_social')
                ->get(['id', 'rfc', 'razon_social', 'nombre_comercial', 'codigo_postal', 'regimen_fiscal', 'uso_cfdi']),
            'catalogos' => [...$this->catalogos(['formas', 'metodos']), 'regimenes' => Sat::regimenes(), 'usos' => Sat::usos(),
                'unidades' => DB::table('sat_unidades')->orderBy('nombre')->get(['clave', 'nombre'])],
        ]);
    }

    /**
     * Lee el Excel de la facturación masiva: cada bloque empieza con el número de nota y el nombre; le siguen renglones de texto
     * (p. ej. la dependencia) y renglones con precio; el renglón TOTAL, si viene, sirve para comprobar la suma. Cada bloque es un concepto.
     */
    public function leerExcel(Request $request): array
    {
        $this->empresa($request);
        $request->validate(['archivo' => ['required', 'file', 'max:10240', 'mimes:xlsx,xls,csv,txt']],
            ['archivo.required' => 'Selecciona el archivo de Excel.', 'archivo.mimes' => 'El archivo debe ser Excel (.xlsx o .xls) o CSV.', 'archivo.max' => 'El archivo pesa más de 10 MB.']);
        try {
            $filas = IOFactory::load($request->file('archivo')->getRealPath())->getActiveSheet()->toArray(null, true, false, false);
        } catch (Throwable) {
            throw ValidationException::withMessages(['archivo' => 'No se pudo leer el archivo. Guárdalo como .xlsx e inténtalo de nuevo.']);
        }
        $texto = fn ($v) => trim(preg_replace('/\s+/', ' ', (string) $v));
        $numero = function ($v) {
            if (is_numeric($v)) {
                return (float) $v;
            }
            $t = preg_replace('/[$,\s]/', '', (string) $v);

            return is_numeric($t) ? (float) $t : null;
        };

        // Encabezados: NOTA, descripción (ESTUDIOS / DESCRIPCIÓN / CONCEPTO), PRECIO, CLAVE DE PRODUCTO, CLAVE DE UNIDAD
        $col = null;
        foreach ($filas as $i => $fila) {
            $enc = array_map(fn ($v) => mb_strtoupper($texto($v)), $fila);
            $nota = collect($enc)->search(fn ($v) => preg_match('/^(NOTA|NO\.? ?NOTA|FOLIO|TICKET)$/u', $v));
            $precio = collect($enc)->search(fn ($v) => preg_match('/PRECIO|IMPORTE/u', $v));
            if ($nota !== false && $precio !== false) {
                $desc = collect($enc)->search(fn ($v) => preg_match('/ESTUDIO|DESCRIP|CONCEPTO|SERVICIO$/u', $v));
                $col = ['inicio' => $i + 1, 'nota' => $nota, 'precio' => $precio, 'desc' => $desc !== false ? $desc : $nota + 1,
                    'clave' => collect($enc)->search(fn ($v) => preg_match('/PRODUCTO|PROD\.?\s*SERV|CLAVE SAT/u', $v)),
                    'unidad' => collect($enc)->search(fn ($v) => preg_match('/UNIDAD/u', $v)),
                    'objeto' => collect($enc)->search(fn ($v) => preg_match('/OBJETO/u', $v))];
                break;
            }
        }
        if (! $col) {
            throw ValidationException::withMessages(['archivo' => 'No encontré los encabezados. El Excel debe tener las columnas NOTA, ESTUDIOS (o DESCRIPCIÓN), PRECIO, CLAVE DE PRODUCTO/SERVICIO y CLAVE DE UNIDAD.']);
        }

        $bloques = [];
        $b = null;
        $cerrar = function () use (&$b, &$bloques) {
            if (! $b) {
                return;
            }
            $suma = round(array_sum(array_column($b['partidas'], 1)), 2);
            $importe = $b['partidas'] ? $suma : (float) ($b['total_excel'] ?? 0);
            $avisos = [];
            if ($b['total_excel'] !== null && $b['partidas'] && abs($suma - $b['total_excel']) > 0.009) {
                $avisos[] = 'La suma de los precios ($'.number_format($suma, 2).') no coincide con el TOTAL del Excel ($'.number_format($b['total_excel'], 2).').';
            }
            if (! preg_match('/^\d{8}$/', $b['clave'])) {
                $avisos[] = 'Falta la clave de producto o servicio (8 dígitos).';
            }
            if ($importe <= 0) {
                $avisos[] = 'El bloque no tiene importe.';
            }
            $bloques[] = [
                'n' => count($bloques), 'nota' => $b['nota'], 'clave' => $b['clave'], 'unidad' => $b['unidad'] ?: 'E48', 'importe' => $importe, 'objeto' => $b['objeto'],
                'total_excel' => $b['total_excel'], 'partidas' => count($b['partidas']),
                'descripcion' => mb_substr(implode("\n", array_filter([$b['nombre'], ...$b['lineas'], ...array_column($b['partidas'], 0)])), 0, 1000),
                'avisos' => $avisos,
            ];
            $b = null;
        };
        foreach (array_slice($filas, $col['inicio'], null, true) as $fila) {
            $nota = $texto($fila[$col['nota']] ?? '');
            $desc = $texto($fila[$col['desc']] ?? '');
            $precio = $numero($fila[$col['precio']] ?? null);
            $esTotal = collect($fila)->contains(fn ($v) => preg_match('/^TOTAL\b/i', $texto($v)));
            if ($nota !== '' && ! $esTotal && preg_match('/\d/', $nota)) {
                $cerrar();
                $b = ['nota' => mb_substr($nota, 0, 40), 'nombre' => $desc, 'lineas' => [], 'partidas' => [], 'total_excel' => null,
                    'clave' => $col['clave'] !== false ? preg_replace('/\D/', '', (string) ($fila[$col['clave']] ?? '')) : '',
                    'unidad' => $col['unidad'] !== false ? mb_strtoupper($texto($fila[$col['unidad']] ?? '')) : '',
                    // Objeto de impuesto opcional en el Excel (01 no objeto, 02 sí objeto); sin la columna, 02
                    'objeto' => $col['objeto'] !== false && preg_match('/^0?([1-8])/', $texto($fila[$col['objeto']] ?? ''), $o) ? '0'.$o[1] : '02'];
                if ($precio) {
                    $b['partidas'][] = [$desc, $precio];
                    $b['nombre'] = '';
                }

                continue;
            }
            if (! $b) {
                continue;
            }
            if ($esTotal) {
                $b['total_excel'] = $precio;
            } elseif ($precio !== null && $precio > 0) {
                $b['partidas'][] = [$desc, $precio];
            } elseif ($desc !== '') {
                $b['lineas'][] = $desc;
            }
            // La clave o la unidad pueden venir en el renglón siguiente al nombre
            if ($b['clave'] === '' && $col['clave'] !== false) {
                $b['clave'] = preg_replace('/\D/', '', (string) ($fila[$col['clave']] ?? ''));
            }
            if ($b['unidad'] === '' && $col['unidad'] !== false && preg_match('/^[A-Z0-9]{2,3}$/', mb_strtoupper($texto($fila[$col['unidad']] ?? '')))) {
                $b['unidad'] = mb_strtoupper($texto($fila[$col['unidad']]));
            }
        }
        $cerrar();
        if (! $bloques) {
            throw ValidationException::withMessages(['archivo' => 'No encontré notas en el archivo: cada bloque debe empezar con el número de nota en la columna NOTA.']);
        }
        if (count($bloques) > 300) {
            throw ValidationException::withMessages(['archivo' => 'El archivo tiene '.count($bloques).' notas: una factura admite máximo 300 conceptos. Divide el archivo.']);
        }
        $unidades = DB::table('sat_unidades')->whereIn('clave', array_column($bloques, 'unidad'))->pluck('clave')->all();
        foreach ($bloques as &$x) {
            if (! in_array($x['unidad'], $unidades, true)) {
                $x['avisos'][] = "La unidad {$x['unidad']} no está en el catálogo del SAT.";
            }
        }
        unset($x);

        return ['archivo' => $request->file('archivo')->getClientOriginalName(), 'bloques' => $bloques, 'total' => round(array_sum(array_column($bloques, 'importe')), 2)];
    }

    /** Timbra la factura capturada en cualquiera de las tres pantallas. */
    public function store(Request $request, Facturador $facturador): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $origen = $request->validate(['origen' => ['required', Rule::in(['individual', 'publico', 'masiva'])]])['origen'];
        if (! $empresa->codigo_postal || ! $empresa->regimen_fiscal) {
            throw ValidationException::withMessages(['serie_id' => 'A la empresa le falta código postal o régimen fiscal: complétalo en Empresas antes de facturar.']);
        }
        $request->validate(['serie_id' => ['required']], ['serie_id.required' => 'Elige la serie de la factura.']);
        $d = Comprobante::validar($request, $empresa, null, ['factura', 'publico']);
        $cfdi = $facturador->emitir($empresa, $request->user()->id, $d['encabezado'], $d['conceptos'], (int) $d['serie_id'], $origen);

        return back()->with('success', "Factura {$cfdi->serieFolio()} timbrada".($cfdi->prueba ? ' en modo de pruebas (sin validez fiscal).' : '.'))->with('factura', $this->resumen($cfdi));
    }

    // ===== Complemento de pago =====

    /** Facturas PPD con saldo, agrupadas por cliente, para registrar un pago. */
    public function pago(Request $request): Response
    {
        $empresa = $this->empresa($request);
        $pendientes = Cobranza::pendientes($empresa);
        $clientes = Cliente::whereIn('rfc', $pendientes->pluck('receptor_rfc')->unique())->get()->keyBy('rfc');

        return Inertia::render('Facturar/Pago', [
            'empresa' => $this->datosEmpresa($empresa),
            'series' => $this->series($empresa, ['pago']),
            'clientes' => $pendientes->groupBy('receptor_rfc')->map(function ($fs, $rfc) use ($clientes) {
                $cl = $clientes[$rfc] ?? null;

                return ['rfc' => $rfc, 'nombre' => $cl?->razon_social ?? $fs->first()->receptor_nombre, 'cliente_id' => $cl?->id, 'cp' => $cl?->codigo_postal, 'regimen' => $cl?->regimen_fiscal,
                    'saldo' => round($fs->sum('saldo'), 2),
                    'facturas' => $fs->map(fn (CfdiEmitido $c) => ['id' => $c->id, 'folio' => $c->serieFolio(), 'uuid' => $c->uuid, 'fecha' => $c->fecha->format('Y-m-d'), 'total' => $c->total,
                        'saldo' => $c->saldo, 'parcialidad' => $c->parcialidad, 'prueba' => $c->prueba])->values()];
            })->sortBy('nombre')->values(),
            'factura' => $request->integer('factura') ?: null,
            'catalogos' => ['formas' => collect($this->catalogos(['formas'])['formas'])->reject(fn ($f) => $f['value'] === '99')->values()],
        ]);
    }

    public function storePago(Request $request, Facturador $facturador): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $d = $request->validate([
            'serie_id' => ['required', Rule::exists('series', 'id')->where('empresa_id', $empresa->id)->where('tipo', 'pago')->where('activo', true)],
            'rfc' => ['required', 'string', 'max:13'],
            'fecha_pago' => ['required', 'date', 'before_or_equal:now', 'after:'.now()->subYears(5)->toDateString()],
            'forma_pago' => ['required', Rule::in(array_diff(array_map('strval', array_keys(Sat::FORMAS_PAGO)), ['99']))],
            'monto' => ['required', 'numeric', 'min:0.01', 'max:9999999999'],
            'num_operacion' => ['nullable', 'string', 'max:100'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'documentos' => ['required', 'array', 'min:1', 'max:100'],
            'documentos.*.id' => ['required', 'integer', 'distinct'],
            'documentos.*.pagado' => ['required', 'numeric', 'min:0.01'],
        ], [
            'serie_id.required' => 'La empresa no tiene serie para complementos de pago (Empresas › Series).', 'fecha_pago.before_or_equal' => 'La fecha del pago no puede ser futura.',
            'forma_pago.in' => 'Elige cómo se recibió el pago (la forma 99 no aplica en complementos).', 'documentos.required' => 'Elige al menos una factura a la que se aplica el pago.',
            'monto.min' => 'Captura el monto recibido.',
        ]);
        $suma = round(collect($d['documentos'])->sum('pagado'), 2);
        if (abs($suma - (float) $d['monto']) > 0.009) {
            throw ValidationException::withMessages(['monto' => 'Lo aplicado a las facturas ($'.number_format($suma, 2).') debe ser igual al monto recibido ($'.number_format($d['monto'], 2).').']);
        }
        $cliente = Cliente::where('rfc', $d['rfc'])->first();
        if (! $cliente || ! $cliente->codigo_postal || ! $cliente->regimen_fiscal) {
            throw ValidationException::withMessages(['rfc' => 'El cliente debe estar en el catálogo con código postal y régimen fiscal para emitirle el complemento.']);
        }
        if (! $empresa->codigo_postal || ! $empresa->regimen_fiscal) {
            throw ValidationException::withMessages(['rfc' => 'A la empresa le falta código postal o régimen fiscal: complétalo en Empresas.']);
        }
        $cfdis = CfdiEmitido::where('empresa_id', $empresa->id)->where('receptor_rfc', $d['rfc'])->whereIn('id', array_column($d['documentos'], 'id'))->get()->keyBy('id');
        $aplicar = collect($d['documentos'])->map(function ($x) use ($cfdis) {
            abort_unless(isset($cfdis[$x['id']]), 422, 'Una de las facturas no es de este cliente.');

            return ['cfdi' => $cfdis[$x['id']], 'pagado' => round((float) $x['pagado'], 2)];
        })->all();
        $cfdi = $facturador->emitirPago($empresa, $request->user()->id,
            ['rfc' => $cliente->rfc, 'nombre' => $cliente->razon_social, 'cp' => $cliente->codigo_postal, 'regimen' => $cliente->regimen_fiscal, 'cliente_id' => $cliente->id],
            ['fecha' => date('Y-m-d H:i:s', strtotime($d['fecha_pago'].(strlen($d['fecha_pago']) <= 10 ? ' 12:00:00' : ''))), 'forma' => $d['forma_pago'], 'monto' => round((float) $d['monto'], 2),
                'num_operacion' => $d['num_operacion'] ?? null],
            $aplicar, (int) $d['serie_id'], $d['observaciones'] ?? null);

        return back()->with('success', "Complemento de pago {$cfdi->serieFolio()} timbrado".($cfdi->prueba ? ' en modo de pruebas (sin validez fiscal).' : '.'))->with('factura', $this->resumen($cfdi));
    }

    public function pdf(Request $request, CfdiEmitido $emitido): HttpResponse
    {
        $empresa = $this->acceso($request, $emitido);
        $pdf = app(CfdiEmitidoController::class)->documentoPdf($emitido, $empresa);
        $nombre = "{$emitido->receptor_rfc} {$emitido->serieFolio()}.pdf";

        return $request->boolean('descargar') ? $pdf->download($nombre) : $pdf->stream($nombre);
    }

    public function xml(Request $request, CfdiEmitido $emitido): StreamedResponse
    {
        $this->acceso($request, $emitido);
        abort_unless(Storage::disk('local')->exists($emitido->archivo), 404, 'No se encontró el XML.');

        return Storage::disk('local')->download($emitido->archivo, "{$emitido->receptor_rfc}_{$emitido->serieFolio()}_{$emitido->uuid}.xml", ['Content-Type' => 'application/xml']);
    }

    // ===== Apoyo =====

    /** Datos de la factura recién timbrada para el aviso de la pantalla. */
    public static function resumen(CfdiEmitido $c): array
    {
        return ['id' => $c->id, 'folio' => $c->serieFolio(), 'uuid' => $c->uuid, 'total' => $c->tipo === 'P' ? round(collect($c->pagos ?? [])->sum('monto'), 2) : $c->total, 'receptor' => $c->receptor_nombre, 'rfc' => $c->receptor_rfc, 'prueba' => $c->prueba, 'tipo' => $c->tipo];
    }

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()->empresaDeTrabajo();
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'facturar'), 403, 'No tienes permiso para facturar en la empresa seleccionada.');

        return $empresa;
    }

    /** El PDF y el XML los descarga quien la timbró o quien puede consultar el registro. */
    private function acceso(Request $request, CfdiEmitido $c): Empresa
    {
        $empresa = $c->empresa;
        $u = $request->user();
        abort_unless($empresa && ($u->puedeEn($empresa, 'consultar') || ($u->puedeEn($empresa, 'facturar') && (int) $c->created_by === (int) $u->id)), 403, 'No tienes acceso a este CFDI.');

        return $empresa;
    }

    private function datosEmpresa(Empresa $e): array
    {
        return ['id' => $e->id, 'nombre_corto' => $e->nombre_corto, 'rfc' => $e->rfc, 'razon_social' => $e->razon_social, 'regimen' => $e->regimen_fiscal, 'cp' => $e->codigo_postal];
    }

    private function series(Empresa $empresa, array $tipos): array
    {
        return Comprobante::series($empresa, $tipos)->sortBy(fn ($s) => array_search($s->tipo, $tipos, true))->values()
            ->map(fn ($s) => ['id' => $s->id, 'serie' => $s->serie, 'tipo' => $s->tipo, 'siguiente' => $s->serie.'-'.$s->folio_siguiente, 'predeterminada' => $s->predeterminada])->all();
    }

    private function catalogos(array $que): array
    {
        $op = fn (array $lista) => collect($lista)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "{$c} · {$n}"])->values();

        return collect([
            'formas' => fn () => $op(Sat::FORMAS_PAGO), 'metodos' => fn () => $op(CatalogosSat::METODOS_PAGO),
            'periodicidades' => fn () => $op(CatalogosSat::PERIODICIDADES), 'meses' => fn () => $op(CatalogosSat::MESES),
        ])->only($que)->map(fn ($f) => $f())->all();
    }
}
