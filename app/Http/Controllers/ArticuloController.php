<?php

namespace App\Http\Controllers;

use App\Models\Articulo;
use App\Models\Empresa;
use App\Models\Giro;
use App\Models\SysLog;
use App\Support\CatalogosSat;
use App\Support\ImportadorArticulos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Catálogo de artículos (productos y servicios) de la empresa de trabajo, con lo que pide el CFDI 4.0:
 * clave de producto o servicio y clave de unidad del SAT, objeto de impuesto e IVA. Se usan al capturar notas de venta
 * (y después en facturas). El capturista da de alta, edita y activa; eliminar es del administrador o el súper usuario.
 */
class ArticuloController extends Controller
{
    public function index(Request $request): Response
    {
        $empresa = $this->empresa($request);
        $articulos = Articulo::with(['giro:id,nombre,color', 'creador:id,name', 'editor:id,name'])->where('empresa_id', $empresa->id)
            ->orderBy('descripcion')->get();
        $productos = DB::table('sat_productos')->whereIn('clave', $articulos->pluck('clave_prod_serv')->unique())->pluck('descripcion', 'clave');
        $usos = DB::table('conceptos_nota')->whereIn('articulo_id', $articulos->pluck('id'))->groupBy('articulo_id')->selectRaw('articulo_id, count(*) n')->pluck('n', 'articulo_id');

        return Inertia::render('Articulos/Index', [
            'empresa' => ['id' => $empresa->id, 'nombre_corto' => $empresa->nombre_corto],
            'articulos' => $articulos->map(fn (Articulo $a) => $this->fila($a, $productos[$a->clave_prod_serv] ?? null, (int) ($usos[$a->id] ?? 0))),
            'giros' => $empresa->giros()->orderBy('orden')->orderBy('id')->get(['id', 'nombre', 'serie', 'color']),
            'unidades' => DB::table('sat_unidades')->orderBy('nombre')->get(['clave', 'nombre', 'simbolo']),
            'comunes' => DB::table('sat_productos')->whereIn('clave', array_keys(CatalogosSat::PRODUCTOS))->orderBy('descripcion')->get(['clave', 'descripcion']),
            'objetos' => collect(CatalogosSat::OBJETOS_IMPUESTO)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "$c · $n"])->values(),
            'ivas' => collect(CatalogosSat::IVA)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => $n])->values(),
            'satCompleto' => $this->satCompleto(),
            'siguienteCodigo' => $this->siguienteCodigo($empresa),
            'puedeEliminar' => $this->esAdministrador($request),
            // Empresas a las que puede cargar artículos de forma masiva
            'empresas' => $request->user()->empresasDisponibles()->filter(fn (Empresa $e) => $request->user()->puedeEn($e, 'articulos'))
                ->map(fn (Empresa $e) => ['id' => $e->id, 'nombre_corto' => $e->nombre_corto])->values(),
        ]);
    }

    // ===== Carga masiva desde Excel =====

    public function plantilla(Request $request): StreamedResponse
    {
        $this->empresa($request);
        $libro = ImportadorArticulos::plantilla();

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'), 'plantilla-articulos-sifac.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** Lee el archivo y devuelve la vista previa; los renglones válidos quedan guardados 30 minutos con un token. */
    public function previsualizar(Request $request): array
    {
        $request->validate(['empresa_id' => ['required', 'integer'], 'archivo' => ['required', 'file', 'max:10240', 'mimes:xlsx,xls,csv,txt']],
            ['archivo.required' => 'Selecciona el archivo de Excel.', 'archivo.mimes' => 'El archivo debe ser .xlsx, .xls o .csv.', 'archivo.max' => 'El archivo debe pesar máximo 10 MB.']);
        $empresa = $this->empresaImportacion($request);
        try {
            $filas = ImportadorArticulos::leer($request->file('archivo')->getRealPath());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }
        if (! $filas) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no trae artículos debajo de los encabezados.']);
        }
        if (count($filas) > 3000) {
            throw ValidationException::withMessages(['archivo' => 'Carga máximo 3,000 artículos por archivo.']);
        }

        // ¿Nuevo o actualiza uno que ya está? Por código o, si no trae código, por el nombre exacto
        $existentes = Articulo::where('empresa_id', $empresa->id)->get(['id', 'codigo', 'descripcion']);
        $porCodigo = $existentes->keyBy(fn ($a) => mb_strtoupper($a->codigo));
        $porNombre = $existentes->keyBy(fn ($a) => mb_strtolower($a->descripcion));
        $vistos = [];
        foreach ($filas as &$f) {
            $llave = $f['codigo'] ? 'c:'.$f['codigo'] : 'n:'.mb_strtolower($f['descripcion']);
            if (isset($vistos[$llave])) {
                $f['errores'][] = "Repetido en el archivo (renglón {$vistos[$llave]})";
            }
            $vistos[$llave] ??= $f['fila'];
            $ya = $f['codigo'] ? $porCodigo[$f['codigo']] ?? null : $porNombre[mb_strtolower($f['descripcion'])] ?? null;
            $f['articulo_id'] = $ya?->id;
            $f['situacion'] = $f['errores'] ? 'error' : ($ya ? 'actualiza' : 'nuevo');
        }
        unset($f);

        $token = (string) Str::uuid();
        Cache::put("articulos-importar:{$request->user()->id}:{$token}", ['empresa_id' => $empresa->id, 'filas' => $filas, 'archivo' => $request->file('archivo')->getClientOriginalName()], now()->addMinutes(30));
        $c = collect($filas);

        return [
            'token' => $token, 'nombre' => $request->file('archivo')->getClientOriginalName(), 'empresa' => $empresa->nombre_corto,
            'resumen' => ['leidos' => $c->count(), 'nuevos' => $c->where('situacion', 'nuevo')->count(), 'actualiza' => $c->where('situacion', 'actualiza')->count(),
                'errores' => $c->where('situacion', 'error')->count(), 'avisos' => $c->filter(fn ($f) => $f['avisos'])->count()],
            'filas' => $filas,
        ];
    }

    /**
     * Da de alta los renglones nuevos; los que ya existían se actualizan u omiten según se elija. Los renglones con error se omiten.
     * Cada carga queda en la bitácora de importaciones con usuario, fecha y hora.
     */
    public function importar(Request $request): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'empresa_id' => ['required', 'integer'], 'existentes' => ['nullable', Rule::in(['actualizar', 'omitir'])]]);
        $modo = $data['existentes'] ?? 'actualizar';
        $empresa = $this->empresaImportacion($request);
        $llave = "articulos-importar:{$request->user()->id}:{$data['token']}";
        $carga = Cache::get($llave);
        abort_unless($carga && $carga['empresa_id'] === $empresa->id, 422, 'La vista previa expiró. Vuelve a seleccionar el archivo.');

        $r = DB::transaction(function () use ($request, $empresa, $carga, $modo) {
            $r = ['nuevos' => 0, 'actualizados' => 0, 'omitidos' => 0];
            foreach (collect($carga['filas'])->where('situacion', '!=', 'error') as $f) {
                $datos = collect($f)->only(['descripcion', 'detalle', 'tipo', 'unidad', 'clave_unidad', 'clave_prod_serv', 'precio', 'objeto_imp', 'iva', 'lote', 'caducidad'])->all();
                $articulo = $f['articulo_id'] ? Articulo::where('empresa_id', $empresa->id)->find($f['articulo_id']) : null;
                if ($articulo && $modo === 'omitir') {
                    $r['omitidos']++;
                } elseif ($articulo) {
                    $articulo->update([...$datos, 'updated_by' => $request->user()->id]);
                    $r['actualizados']++;
                } else {
                    Articulo::create([...$datos, 'empresa_id' => $empresa->id, 'codigo' => $f['codigo'] ?: $this->siguienteCodigo($empresa), 'activo' => true,
                        'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
                    $r['nuevos']++;
                }
            }
            DB::table('importaciones_articulos')->insert([
                ...$r, 'empresa_id' => $empresa->id, 'user_id' => $request->user()->id, 'archivo' => mb_substr($carga['archivo'] ?? 'archivo', 0, 255), 'existentes' => $modo,
                'leidos' => count($carga['filas']), 'errores' => collect($carga['filas'])->where('situacion', 'error')->count(), 'created_at' => now(),
            ]);

            return $r;
        });
        Cache::forget($llave);
        SysLog::registrar('articulos', $empresa, 'Carga masiva de artículos', "{$empresa->nombre_corto} · {$carga['archivo']}: {$r['nuevos']} nuevo(s), {$r['actualizados']} actualizado(s), {$r['omitidos']} existente(s) omitido(s)");

        return back()->with('success', "Carga terminada en {$empresa->nombre_corto}: {$r['nuevos']} artículo(s) nuevo(s)"
            .($modo === 'omitir' ? " y {$r['omitidos']} existente(s) sin cambios." : " y {$r['actualizados']} actualizado(s)."));
    }

    /** Bitácora de cargas masivas de las empresas a las que el usuario tiene acceso. */
    public function importaciones(Request $request): array
    {
        $ids = $request->user()->empresasDisponibles()->filter(fn (Empresa $e) => $request->user()->puedeEn($e, 'articulos'))->pluck('id');

        return ['importaciones' => DB::table('importaciones_articulos as i')->join('empresas as e', 'e.id', '=', 'i.empresa_id')->leftJoin('users as u', 'u.id', '=', 'i.user_id')
            ->whereIn('i.empresa_id', $ids)->orderByDesc('i.id')->limit(100)
            ->get(['i.id', 'e.nombre_corto as empresa', 'e.color', 'u.name as usuario', 'i.archivo', 'i.existentes', 'i.leidos', 'i.nuevos', 'i.actualizados', 'i.omitidos', 'i.errores', 'i.created_at as fecha'])];
    }

    private function empresaImportacion(Request $request): Empresa
    {
        $empresa = Empresa::find($request->integer('empresa_id'));
        abort_unless($empresa && $request->user()->empresasDisponibles()->contains('id', $empresa->id) && $request->user()->puedeEn($empresa, 'articulos'), 403,
            'No tienes permiso del catálogo de artículos en esa empresa.');

        return $empresa;
    }

    /** Búsqueda en c_ClaveProdServ por clave o por palabras de la descripción. */
    public function buscarProducto(Request $request): array
    {
        $this->empresa($request);

        return ['resultados' => CatalogosSat::buscarProductos((string) $request->query('q'))];
    }

    public function store(Request $request): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $datos = $this->validar($request, $empresa);
        $articulo = Articulo::create([...$datos, 'empresa_id' => $empresa->id, 'activo' => true, 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        SysLog::registrar('articulos', $articulo, 'Alta de artículo', "{$articulo->codigo} · {$articulo->descripcion} · $".number_format($articulo->precio, 2));

        return back()->with('success', "Artículo {$articulo->codigo} agregado al catálogo.");
    }

    public function update(Request $request, Articulo $articulo): RedirectResponse
    {
        $empresa = $this->acceso($request, $articulo);
        $datos = $this->validar($request, $empresa, $articulo);
        $articulo->fill([...$datos, 'updated_by' => $request->user()->id]);
        $nombres = ['codigo' => 'Código', 'descripcion' => 'Descripción', 'tipo' => 'Tipo', 'clave_prod_serv' => 'Clave SAT', 'clave_unidad' => 'Unidad SAT', 'unidad' => 'Unidad',
            'precio' => 'Precio', 'objeto_imp' => 'Objeto de impuesto', 'iva' => 'IVA', 'giro_id' => 'Giro',
            'detalle' => 'Descripción', 'lote' => 'Lote', 'caducidad' => 'Caducidad'];
        $cambios = collect($articulo->getDirty())->except('updated_by')
            ->map(fn ($v, $k) => ($nombres[$k] ?? $k).': '.($k === 'precio' ? '$'.number_format($articulo->getOriginal('precio'), 2).' → $'.number_format($v, 2) : ($articulo->getOriginal($k) ?? '—').' → '.($v ?? '—')))
            ->implode(' · ');
        $articulo->save();
        SysLog::registrar('articulos', $articulo, 'Artículo modificado', $articulo->codigo.($cambios ? " · $cambios" : ' · sin cambios'));

        return back()->with('success', "Artículo {$articulo->codigo} actualizado.");
    }

    /** Activar o desactivar: el inactivo ya no se ofrece al capturar notas, pero se conserva. */
    public function estado(Request $request, Articulo $articulo): RedirectResponse
    {
        $this->acceso($request, $articulo);
        $articulo->update(['activo' => ! $articulo->activo, 'updated_by' => $request->user()->id]);
        SysLog::registrar('articulos', $articulo, $articulo->activo ? 'Artículo activado' : 'Artículo desactivado', "{$articulo->codigo} · {$articulo->descripcion}");

        return back()->with('success', "Artículo {$articulo->codigo} ".($articulo->activo ? 'activado.' : 'desactivado: ya no se ofrecerá al capturar.'));
    }

    public function destroy(Request $request, Articulo $articulo): RedirectResponse
    {
        $this->acceso($request, $articulo);
        abort_unless($this->esAdministrador($request), 403, 'Solo el administrador o el súper usuario eliminan artículos.');
        $articulo->update(['updated_by' => $request->user()->id]);
        $articulo->delete();
        SysLog::registrar('articulos', $articulo, 'Artículo eliminado', "{$articulo->codigo} · {$articulo->descripcion}");

        return back()->with('success', "Artículo {$articulo->codigo} eliminado. Las notas que ya lo usan no cambian.");
    }

    public function historial(Request $request, Articulo $articulo): array
    {
        $this->acceso($request, $articulo);

        return [
            'historial' => SysLog::with('usuario:id,name')->where('tabla', 'articulos')->where('registro_id', $articulo->id)->latest('id')->limit(80)->get()
                ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip]),
        ];
    }

    // ===== Apoyo =====

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()->empresaDeTrabajo();
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'articulos'), 403, 'No tienes permiso del catálogo de artículos en la empresa seleccionada.');

        return $empresa;
    }

    private function acceso(Request $request, Articulo $articulo): Empresa
    {
        $empresa = $articulo->empresa;
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'articulos'), 403, 'No tienes permiso del catálogo de artículos en esa empresa.');

        return $empresa;
    }

    private function esAdministrador(Request $request): bool
    {
        return $request->user()->esSuper() || $request->user()->esAdmin();
    }

    /** ¿Se cargó el catálogo completo del SAT? (el precargado solo trae las claves de uso común). */
    private function satCompleto(): bool
    {
        return DB::table('sat_productos')->count() > 1000;
    }

    private function siguienteCodigo(Empresa $empresa): string
    {
        $n = Articulo::withTrashed()->where('empresa_id', $empresa->id)->where('codigo', 'like', 'ART-%')->pluck('codigo')
            ->map(fn ($c) => (int) substr($c, 4))->max() ?? 0;

        return 'ART-'.str_pad((string) ($n + 1), 4, '0', STR_PAD_LEFT);
    }

    private function validar(Request $request, Empresa $empresa, ?Articulo $articulo = null): array
    {
        $limpio = fn ($v) => trim(preg_replace('/\s+/', ' ', (string) $v));
        $request->merge([
            'codigo' => mb_strtoupper($limpio($request->input('codigo'))) ?: ($articulo?->codigo ?? $this->siguienteCodigo($empresa)),
            'descripcion' => $limpio($request->input('descripcion')),
            'detalle' => $limpio($request->input('detalle')) ?: null,
            'lote' => $limpio($request->input('lote')) ?: null,
            'clave_prod_serv' => preg_replace('/\D/', '', (string) $request->input('clave_prod_serv')),
            'clave_unidad' => mb_strtoupper(trim((string) $request->input('clave_unidad'))),
            'unidad' => $limpio($request->input('unidad')) ?: null,
        ]);
        $d = $request->validate([
            'codigo' => ['required', 'string', 'max:40', Rule::unique('articulos', 'codigo')->where('empresa_id', $empresa->id)->whereNull('deleted_at')->ignore($articulo?->id)],
            'descripcion' => ['required', 'string', 'min:2', 'max:500'],
            'tipo' => ['required', Rule::in(['producto', 'servicio'])],
            'clave_prod_serv' => ['required', 'digits:8'],
            'clave_unidad' => ['required', Rule::exists('sat_unidades', 'clave')],
            'unidad' => ['nullable', 'string', 'max:40'],
            'detalle' => ['nullable', 'string', 'max:255'],
            'lote' => ['nullable', 'string', 'max:40'],
            'caducidad' => ['nullable', 'date', 'after:2000-01-01'],
            'precio' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'precio_con_iva' => ['boolean'],
            'objeto_imp' => ['required', Rule::in(array_keys(CatalogosSat::OBJETOS_IMPUESTO))],
            'iva' => ['required_if:objeto_imp,02', 'nullable', Rule::in(array_map('strval', array_keys(CatalogosSat::IVA)))],
            'giro_id' => ['nullable', Rule::exists('giros', 'id')->where('empresa_id', $empresa->id)->whereNull('deleted_at')],
        ], [
            'codigo.unique' => 'Ya hay otro artículo con ese código en esta empresa.',
            'clave_prod_serv.required' => 'Elige la clave de producto o servicio del SAT.',
            'clave_prod_serv.digits' => 'La clave de producto o servicio del SAT tiene 8 dígitos.',
            'clave_unidad.exists' => 'Elige una clave de unidad del catálogo del SAT.',
            'iva.required_if' => 'Indica el IVA que se traslada.',
        ], ['clave_prod_serv' => 'clave de producto o servicio', 'clave_unidad' => 'clave de unidad', 'objeto_imp' => 'objeto de impuesto', 'precio' => 'precio']);

        // Con el catálogo completo del SAT cargado, la clave debe existir en él
        if ($this->satCompleto() && ! DB::table('sat_productos')->where('clave', $d['clave_prod_serv'])->exists()) {
            throw ValidationException::withMessages(['clave_prod_serv' => "La clave {$d['clave_prod_serv']} no está en el catálogo c_ClaveProdServ del SAT."]);
        }
        $d['iva'] = $d['objeto_imp'] === '02' ? $d['iva'] : 'exento';
        // El precio se guarda sin impuestos; si se capturó con IVA, se le quita
        $tasa = $d['objeto_imp'] === '02' && is_numeric($d['iva']) ? (float) $d['iva'] : 0;
        $d['precio'] = round((float) $d['precio'] / (! empty($d['precio_con_iva']) ? 1 + $tasa : 1), 4);
        unset($d['precio_con_iva']);

        return $d;
    }

    private function fila(Articulo $a, ?string $producto, int $usos): array
    {
        $giro = $a->giro;

        return [
            'id' => $a->id, 'codigo' => $a->codigo, 'descripcion' => $a->descripcion, 'detalle' => $a->detalle,
            'lote' => $a->lote, 'caducidad' => $a->caducidad?->format('Y-m-d'), 'tipo' => $a->tipo, 'tipo_txt' => $a->tipo === 'servicio' ? 'Servicio' : 'Producto',
            'clave_prod_serv' => $a->clave_prod_serv, 'producto_sat' => $producto, 'clave_unidad' => $a->clave_unidad, 'unidad' => $a->unidad,
            'precio' => $a->precio, 'precio_iva' => $a->precioConIva(), 'objeto_imp' => $a->objeto_imp, 'iva' => $a->iva,
            'iva_txt' => $a->objeto_imp === '02' ? (CatalogosSat::IVA[$a->iva] ?? $a->iva) : (CatalogosSat::OBJETOS_IMPUESTO[$a->objeto_imp] ?? $a->objeto_imp),
            'giro_id' => $giro instanceof Giro && ! $giro->trashed() ? $a->giro_id : null, 'giro' => $giro?->nombre, 'color' => $giro?->color,
            'activo' => $a->activo, 'estado_txt' => $a->activo ? 'Activo' : 'Inactivo', 'usos' => $usos,
            'creado' => $a->created_at?->format('Y-m-d H:i:s'), 'creado_por' => $a->creador?->name,
            'modificado' => $a->updated_by ? $a->updated_at?->format('Y-m-d H:i:s') : null, 'modificado_por' => $a->editor?->name,
        ];
    }
}
