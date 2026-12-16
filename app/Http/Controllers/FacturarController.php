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
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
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

        return Inertia::render('Facturar/Individual', [...Comprobante::formulario($empresa, null, false, ['factura', 'publico']), 'pruebas' => config('sifac.timbrado') === 'pruebas']);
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
    /**
     * Plantilla de Excel para la facturación masiva, con los encabezados exactos que lee leerExcel(),
     * ejemplos, listas desplegables de unidad y objeto de impuesto, instrucciones y claves comunes del SAT.
     */
    public function plantilla(Request $request): StreamedResponse
    {
        $empresa = $this->empresa($request);
        $libro = new Spreadsheet;
        $libro->getProperties()->setCreator('SIFAC')->setTitle('Plantilla de facturación masiva');
        $morado = '6D5DFC';
        $borde = ['borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E3E3EA']]]];

        // ===== Hoja 1: Notas (la que se carga) =====
        $h = $libro->getActiveSheet()->setTitle('Notas');
        $h->setCellValue('A1', "Facturación masiva · {$empresa->nombre_corto}");
        $h->setCellValue('A2', 'Llena una nota por bloque desde la fila 5. Borra los ejemplos antes de cargar. Consulta la hoja «Instrucciones».');
        $h->mergeCells('A1:F1');
        $h->mergeCells('A2:F2');
        $h->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB('2A1F7A');
        $h->getStyle('A2')->getFont()->setItalic(true)->setSize(10)->getColor()->setRGB('6B6B76');
        $enc = ['NOTA', 'DESCRIPCIÓN', 'PRECIO', 'CLAVE DE PRODUCTO/SERVICIO', 'CLAVE DE UNIDAD', 'OBJETO DE IMPUESTO'];
        $h->fromArray($enc, null, 'A4');
        $h->getStyle('A4:F4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $morado]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $h->getRowDimension(4)->setRowHeight(32);
        $ejemplos = [
            ['1001', 'Consulta médica general', 500, '85121800', 'E48', '02'],
            ['1002', 'Paquete de laboratorio', null, '85121800', 'E48', '02'],
            [null, 'Biometría hemática', 250, null, null, null],
            [null, 'Química sanguínea de 6 elementos', 300, null, null, null],
            [null, 'TOTAL', 550, null, null, null],
            ['1003', 'Venta de mostrador', 1160, '01010101', 'ACT', '02'],
        ];
        $h->fromArray($ejemplos, null, 'A5', true);
        $h->getStyle('A5:F10')->getFont()->getColor()->setRGB('8A8A96');
        $h->getStyle('B9:C9')->getFont()->setBold(true);
        $h->getStyle('A4:F205')->applyFromArray($borde);
        $h->getStyle('C5:C205')->getNumberFormat()->setFormatCode('"$"#,##0.00');
        $h->getStyle('A5:A205')->getNumberFormat()->setFormatCode('@');
        $h->getStyle('D5:F205')->getNumberFormat()->setFormatCode('@');
        $h->getStyle('A5:A205')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F4F2FF');
        foreach (['A' => 12, 'B' => 46, 'C' => 14, 'D' => 26, 'E' => 18, 'F' => 22] as $c => $w) {
            $h->getColumnDimension($c)->setWidth($w);
        }
        $h->freezePane('A5');
        // Listas desplegables
        $lista = function (string $rango, string $formula, string $titulo, string $ayuda) use ($h) {
            $v = new DataValidation;
            $v->setType(DataValidation::TYPE_LIST)->setErrorStyle(DataValidation::STYLE_WARNING)->setAllowBlank(true)
                ->setShowDropDown(true)->setShowErrorMessage(true)->setShowInputMessage(true)
                ->setPromptTitle($titulo)->setPrompt($ayuda)->setErrorTitle($titulo)->setError('Elige un valor de la lista o consulta la hoja «Claves SAT».')->setFormula1($formula);
            $h->setDataValidation($rango, $v);
        };
        $nUni = count(CatalogosSat::UNIDADES);
        $lista('E5:E205', "'Claves SAT'!\$D\$4:\$D\$".(3 + $nUni), 'Clave de unidad', 'E48 servicio, H87 pieza, ACT actividad…');
        $lista('F5:F205', '"01,02,03,04"', 'Objeto de impuesto', '02 = sí causa IVA (lo normal). 01 = no objeto.');
        $num = new DataValidation;
        $num->setType(DataValidation::TYPE_DECIMAL)->setOperator(DataValidation::OPERATOR_GREATERTHANOREQUAL)->setFormula1('0')->setAllowBlank(true)
            ->setShowErrorMessage(true)->setErrorTitle('Precio')->setError('Escribe solo el número, sin signo de pesos. El precio ya incluye IVA.')
            ->setShowInputMessage(true)->setPromptTitle('Precio con IVA')->setPrompt('Importe que pagó el cliente, con IVA incluido.');
        $h->setDataValidation('C5:C205', $num);

        // ===== Hoja 2: Instrucciones =====
        $i = $libro->createSheet()->setTitle('Instrucciones');
        $pasos = [
            ['Cómo llenar la plantilla', ''],
            ['', ''],
            ['Columna', 'Qué escribir'],
            ['NOTA', 'Número o folio de la nota. Cada número nuevo empieza una nota (un concepto en la factura).'],
            ['DESCRIPCIÓN', 'Lo que se vendió. Si la nota tiene varias partidas, escribe el nombre en la fila de la nota y cada partida abajo, sin número de nota.'],
            ['PRECIO', 'Importe con IVA incluido, sin signo de pesos. En una nota de varias partidas, el precio va en cada partida.'],
            ['TOTAL (opcional)', 'Al final de una nota de varias partidas escribe TOTAL en DESCRIPCIÓN y la suma en PRECIO: el sistema avisa si no cuadra.'],
            ['CLAVE DE PRODUCTO/SERVICIO', 'Clave de 8 dígitos del catálogo del SAT (ver hoja «Claves SAT»). Va en la fila de la nota.'],
            ['CLAVE DE UNIDAD', 'E48 para servicios, H87 para piezas, ACT para actividad. Hay lista desplegable.'],
            ['OBJETO DE IMPUESTO', 'Opcional. 02 = sí causa IVA (si lo dejas vacío se usa 02). 01 = no objeto de impuesto.'],
            ['', ''],
            ['Antes de cargar', 'Borra las filas de ejemplo (grises), guarda como .xlsx y súbelo en Facturar › Facturación masiva.'],
            ['Límites', 'Máximo 300 notas por archivo (una factura admite 300 conceptos) y 10 MB.'],
        ];
        $i->fromArray($pasos, null, 'A1');
        $i->getStyle('A1')->getFont()->setBold(true)->setSize(15)->getColor()->setRGB('2A1F7A');
        $i->getStyle('A3:B3')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $morado]]]);
        $i->getStyle('A4:A13')->getFont()->setBold(true);
        $i->getStyle('A3:B10')->applyFromArray($borde);
        $i->getStyle('B1:B13')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $i->getColumnDimension('A')->setWidth(30);
        $i->getColumnDimension('B')->setWidth(95);

        // ===== Hoja 3: Claves SAT comunes =====
        $k = $libro->createSheet()->setTitle('Claves SAT');
        $k->setCellValue('A1', 'Claves comunes del SAT');
        $k->getStyle('A1')->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('2A1F7A');
        $k->fromArray(['Clave producto/servicio', 'Descripción'], null, 'A3');
        $k->fromArray(['Clave unidad', 'Nombre'], null, 'D3');
        $k->fromArray(collect(CatalogosSat::PRODUCTOS)->map(fn ($d, $c) => [(string) $c, $d])->values()->all(), null, 'A4', true);
        $k->fromArray(collect(CatalogosSat::UNIDADES)->map(fn ($d, $c) => [(string) $c, $d[0]])->values()->all(), null, 'D4', true);
        foreach (['A3:B3', 'D3:E3'] as $r) {
            $k->getStyle($r)->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $morado]]]);
        }
        $k->getStyle('A4:A200')->getNumberFormat()->setFormatCode('@');
        foreach (['A' => 24, 'B' => 70, 'C' => 4, 'D' => 14, 'E' => 34] as $c => $w) {
            $k->getColumnDimension($c)->setWidth($w);
        }

        $libro->setActiveSheetIndex(0);

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'), 'Plantilla facturación masiva.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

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
