<?php

namespace App\Http\Controllers;

use App\Models\CuentaBancaria;
use App\Models\Empresa;
use App\Models\Giro;
use App\Models\Serie;
use App\Models\SysLog;
use App\Support\Bancos;
use App\Support\Sat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Empresas: datos fiscales, domicilio, cuentas bancarias, giros (series de notas de venta con su formato impreso)
 * y series de facturación.
 */
class EmpresaController extends Controller
{
    private const CAMPOS = ['nombre_corto', 'razon_social', 'rfc', 'regimen_fiscal', 'calle', 'num_exterior', 'num_interior', 'colonia', 'codigo_postal', 'municipio', 'estado', 'pais', 'telefono', 'correo', 'color'];

    public function index(Request $request): Response
    {
        return Inertia::render('Empresas/Index', [
            'empresas' => Empresa::with(['series', 'giros', 'cuentas', 'usuarios:id,name,rol', 'creador:id,name', 'editor:id,name'])->orderBy('nombre_corto')->get()
                ->map(fn (Empresa $e) => $this->datos($e)),
            'seleccion' => $request->integer('empresa') ?: null,
            'regimenes' => Sat::regimenes(),
            'tipos' => Sat::tipos(),
            'bancos' => Bancos::nombres(),
            'clavesBanco' => Bancos::TODOS,
            'estados' => Sat::ESTADOS,
        ]);
    }

    /** Historial de la bitácora (trazabilidad). */
    public function show(Empresa $empresa): array
    {
        return [
            'historial' => SysLog::with('usuario:id,name')
                ->whereIn('tabla', ['empresas'])->where('registro_id', $empresa->id)
                ->latest('id')->limit(60)->get()
                ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip]),
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $v = $this->validar($request);
        $yo = $request->user()->id;

        $empresa = DB::transaction(function () use ($request, $v, $yo) {
            $e = Empresa::create([...$v['empresa'], 'created_by' => $yo, 'updated_by' => $yo]);
            $this->guardarLogo($request, $e);
            $this->sincronizar($request, $e, $v, $yo);

            return $e;
        });
        SysLog::registrar('empresas', $empresa, 'Alta de empresa', count($v['giros']).' giro(s), '.count($v['cuentas']).' cuenta(s) bancaria(s), '.count($v['series']).' serie(s)');

        return redirect('/empresas?empresa='.$empresa->id)->with('success', "Empresa {$empresa->nombre_corto} registrada.");
    }

    public function update(Request $request, Empresa $empresa): RedirectResponse
    {
        $v = $this->validar($request, $empresa);
        $antes = $empresa->only(array_keys($v['empresa']));
        $foto = fn (Empresa $e) => [
            'giros' => $e->giros()->get()->map(fn ($g) => $g->only('nombre', 'serie', 'folio_siguiente', 'digitos', 'color', 'logo', 'nombre_comercial', 'telefono', 'correo', 'domicilio', 'leyenda'))->all(),
            'cuentas' => $e->cuentas()->get()->map(fn ($c) => $c->only('banco', 'alias', 'cuenta', 'clabe', 'moneda'))->all(),
            'series' => $e->series()->get()->map(fn ($s) => $s->only('tipo', 'serie', 'folio_siguiente', 'digitos', 'predeterminada'))->all(),
        ];
        $relAntes = $foto($empresa);

        DB::transaction(function () use ($request, $empresa, $v) {
            $empresa->fill([...$v['empresa'], 'updated_by' => $request->user()->id])->save();
            $this->guardarLogo($request, $empresa);
            $this->sincronizar($request, $empresa, $v, $request->user()->id);
        });

        $nombres = ['rfc' => 'RFC', 'razon_social' => 'razón social', 'nombre_corto' => 'nombre comercial', 'regimen_fiscal' => 'régimen fiscal', 'codigo_postal' => 'código postal',
            'num_exterior' => 'número exterior', 'num_interior' => 'número interior', 'telefono' => 'teléfono', 'pais' => 'país'];
        $cambios = collect($antes)->filter(fn ($val, $k) => $val != $empresa->$k)->keys()->map(fn ($k) => $nombres[$k] ?? $k);
        if ($request->hasFile('logo') || $request->boolean('quitar_logo')) {
            $cambios->push('logotipo');
        }
        $relDespues = $foto($empresa->fresh());
        foreach (['giros' => 'giros', 'cuentas' => 'cuentas bancarias', 'series' => 'series de facturación'] as $k => $txt) {
            if ($relAntes[$k] != $relDespues[$k]) {
                $cambios->push($txt);
            }
        }
        SysLog::registrar('empresas', $empresa, 'Modificación', $cambios->isEmpty() ? 'Sin cambios' : 'Cambió: '.$cambios->implode(', '));

        return back()->with('success', "Empresa {$empresa->nombre_corto} actualizada.");
    }

    public function estado(Request $request, Empresa $empresa): RedirectResponse
    {
        $empresa->forceFill(['activo' => ! $empresa->activo, 'updated_by' => $request->user()->id])->save();
        SysLog::registrar('empresas', $empresa, $empresa->activo ? 'Activación' : 'Desactivación');

        return back()->with('success', $empresa->activo ? "{$empresa->nombre_corto} vuelve a estar disponible." : "{$empresa->nombre_corto} ya no aparecerá para facturar.");
    }

    /** Eliminación lógica: se conserva en la bitácora. */
    public function destroy(Request $request, Empresa $empresa): RedirectResponse
    {
        $empresa->forceFill(['activo' => false, 'updated_by' => $request->user()->id])->save();
        $empresa->delete();
        SysLog::registrar('empresas', $empresa, 'Eliminación', $empresa->usuarios()->count().' usuario(s) tenían acceso');

        return redirect('/empresas')->with('success', "Empresa {$empresa->nombre_corto} eliminada.");
    }

    /**
     * Vista previa del formato impreso de la nota de venta de un giro: pantalla propia con el PDF incrustado.
     * Con ?pdf=1 entrega el PDF (en línea, o descarga con &descargar=1).
     */
    public function formato(Request $request, Empresa $empresa, Giro $giro): Response|HttpResponse
    {
        abort_unless($giro->empresa_id === $empresa->id, 404);
        $giro->setRelation('empresa', $empresa);

        if (! $request->boolean('pdf')) {
            $giros = $empresa->giros()->orderBy('orden')->orderBy('id')->get()->each(fn (Giro $g) => $g->setRelation('empresa', $empresa));

            return Inertia::render('Empresas/FormatoNota', [
                'empresa' => $empresa->only('id', 'nombre_corto', 'razon_social', 'rfc', 'color'),
                'giroId' => $giro->id,
                'giros' => $giros->map(fn (Giro $g) => [
                    'id' => $g->id, 'nombre' => $g->nombre, 'serie' => $g->serie, 'color' => $g->color, 'siguiente' => $g->siguiente(),
                    ...collect($g->datosFormato())->only(['nombre_comercial', 'telefono', 'correo', 'domicilio', 'leyenda'])->all(),
                    'logo' => (bool) $g->logoEfectivo(), 'logo_propio' => (bool) $g->logo,
                ])->values(),
            ]);
        }

        $f = $giro->datosFormato();
        $datos = [
            'f' => $f,
            'logo' => $this->imagenEmbebida($f['logo']),
            'folio' => $giro->siguiente(),
            'fecha' => now()->locale('es')->isoFormat('D [de] MMMM [de] YYYY'),
            'fechaCorta' => now()->locale('es')->isoFormat('D MMM YYYY'),
            // Conceptos de ejemplo: solo para la vista previa
            'conceptos' => [
                ['cantidad' => 2, 'descripcion' => 'Artículo de ejemplo', 'precio' => 150.00],
                ['cantidad' => 1, 'descripcion' => 'Servicio de ejemplo', 'precio' => 480.00],
                ['cantidad' => 3, 'descripcion' => 'Producto de muestra', 'precio' => 35.50],
            ],
            'pdf' => true,
            'preview' => false,
        ];
        $pdf = Pdf::loadView('formatos.nota', $datos)->setPaper('letter');
        $archivo = 'Nota '.$giro->siguiente().' - '.$empresa->nombre_corto.' (vista previa).pdf';

        return $request->boolean('descargar') ? $pdf->download($archivo) : $pdf->stream($archivo);
    }

    /** @return array{empresa: array, cuentas: array, giros: array, series: array} */
    private function validar(Request $request, ?Empresa $empresa = null): array
    {
        $mayus = fn ($v) => mb_strtoupper(trim((string) $v));
        $request->merge([
            'rfc' => $mayus($request->input('rfc')),
            'razon_social' => $mayus($request->input('razon_social')),
            'pais' => trim((string) $request->input('pais')) ?: 'México',
            'giros' => collect($request->input('giros', []))->map(fn ($g) => [...$g, 'serie' => $mayus($g['serie'] ?? '')])->all(),
            'series' => collect($request->input('series', []))->map(fn ($s) => [...$s, 'serie' => $mayus($s['serie'] ?? '')])->all(),
            'cuentas' => collect($request->input('cuentas', []))->map(fn ($c) => [
                ...$c, 'clabe' => preg_replace('/\D/', '', (string) ($c['clabe'] ?? '')) ?: null, 'cuenta' => preg_replace('/\s/', '', (string) ($c['cuenta'] ?? '')) ?: null,
            ])->all(),
        ]);

        $data = $request->validate([
            'nombre_corto' => ['required', 'string', 'max:60'],
            'razon_social' => ['required', 'string', 'max:255'],
            'rfc' => ['required', 'regex:'.Sat::RFC_REGEX, Rule::unique('empresas')->ignore($empresa?->id)->whereNull('deleted_at')],
            'regimen_fiscal' => ['required', Rule::in(array_map('strval', array_keys(Sat::REGIMENES)))],
            'calle' => ['nullable', 'string', 'max:120'],
            'num_exterior' => ['nullable', 'string', 'max:15'],
            'num_interior' => ['nullable', 'string', 'max:15'],
            'colonia' => ['nullable', 'string', 'max:100'],
            'codigo_postal' => ['required', 'digits:5'],
            'municipio' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(Sat::ESTADOS)],
            'pais' => ['required', 'string', 'max:60'],
            'telefono' => ['nullable', 'digits:10'],
            'correo' => ['nullable', 'email', 'max:150'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],

            'cuentas' => ['array'],
            'cuentas.*.id' => ['nullable', 'integer'],
            'cuentas.*.banco' => ['required', Rule::in(Bancos::nombres())],
            'cuentas.*.alias' => ['nullable', 'string', 'max:80'],
            'cuentas.*.cuenta' => ['nullable', 'regex:/^\d{6,20}$/', 'required_without:cuentas.*.clabe'],
            'cuentas.*.clabe' => ['nullable', 'digits:18'],
            'cuentas.*.moneda' => ['required', Rule::in(['MXN', 'USD', 'EUR'])],

            'giros' => ['array'],
            'giros.*.id' => ['nullable', 'integer'],
            'giros.*.nombre' => ['required', 'string', 'max:80'],
            'giros.*.serie' => ['required', 'regex:/^[A-Z0-9]{1,10}$/', 'distinct'],
            'giros.*.folio_siguiente' => ['required', 'integer', 'min:1', 'max:99999999'],
            'giros.*.digitos' => ['required', 'integer', 'min:1', 'max:10'],
            'giros.*.color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'giros.*.nombre_comercial' => ['nullable', 'string', 'max:120'],
            'giros.*.telefono' => ['nullable', 'digits:10'],
            'giros.*.correo' => ['nullable', 'email', 'max:150'],
            'giros.*.domicilio' => ['nullable', 'string', 'max:255'],
            'giros.*.leyenda' => ['nullable', 'string', 'max:500'],
            'giros.*.logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],

            'series' => ['array'],
            'series.*.id' => ['nullable', 'integer'],
            'series.*.tipo' => ['required', Rule::in(array_keys(Sat::TIPOS_SERIE))],
            'series.*.serie' => ['required', 'regex:/^[A-Z0-9]{1,10}$/', 'distinct'],
            'series.*.folio_siguiente' => ['required', 'integer', 'min:1', 'max:99999999'],
            'series.*.digitos' => ['required', 'integer', 'min:1', 'max:10'],
            'series.*.predeterminada' => ['boolean'],
        ], [
            'rfc.regex' => 'El RFC no tiene un formato válido (12 caracteres para persona moral, 13 para física).',
            'rfc.unique' => 'Ya hay una empresa registrada con ese RFC.',
            'codigo_postal.digits' => 'El código postal debe tener 5 dígitos.',
            'codigo_postal.required' => 'El código postal es obligatorio: es el lugar de expedición de los CFDI.',
            'telefono.digits' => 'El teléfono debe tener 10 dígitos.',
            'cuentas.*.cuenta.regex' => 'El número de cuenta :position debe tener de 6 a 20 dígitos.',
            'cuentas.*.cuenta.required_without' => 'Captura el número de cuenta o la CLABE de la cuenta :position.',
            'cuentas.*.clabe.digits' => 'La CLABE de la cuenta :position debe tener 18 dígitos.',
            'giros.*.nombre.required' => 'Escribe el nombre del giro :position.',
            'giros.*.serie.regex' => 'La serie del giro :position solo admite letras y números, sin espacios (máx. 10).',
            'giros.*.serie.distinct' => 'La serie :input se repite en otro giro.',
            'giros.*.serie.required' => 'Escribe la serie del giro :position.',
            'giros.*.telefono.digits' => 'El teléfono del giro :position debe tener 10 dígitos.',
            'giros.*.logo.max' => 'El logotipo del giro :position pesa más de 2 MB.',
            'series.*.serie.regex' => 'La serie :position solo admite letras y números, sin espacios (máx. 10).',
            'series.*.serie.distinct' => 'La serie :input está repetida.',
            'series.*.serie.required' => 'Escribe el prefijo de la serie :position.',
        ], [
            'nombre_corto' => 'nombre comercial', 'razon_social' => 'razón social', 'regimen_fiscal' => 'régimen fiscal', 'codigo_postal' => 'código postal',
            'cuentas.*.banco' => 'banco', 'cuentas.*.moneda' => 'moneda', 'giros.*.folio_siguiente' => 'consecutivo', 'giros.*.digitos' => 'dígitos',
            'giros.*.color' => 'color del formato', 'giros.*.correo' => 'correo del giro', 'series.*.folio_siguiente' => 'folio siguiente', 'series.*.tipo' => 'tipo de documento',
        ]);

        // El régimen debe corresponder al tipo de persona del RFC
        [$desc, $fisica, $moral] = Sat::REGIMENES[$data['regimen_fiscal']];
        if (Sat::esMoral($data['rfc']) ? ! $moral : ! $fisica) {
            throw ValidationException::withMessages(['regimen_fiscal' => "El régimen «{$desc}» no aplica a una persona ".(Sat::esMoral($data['rfc']) ? 'moral' : 'física').'.']);
        }

        $errores = [];
        foreach ($data['cuentas'] ?? [] as $i => $c) {
            if ($c['clabe'] && ! Bancos::clabeValida($c['clabe'])) {
                $errores["cuentas.$i.clabe"] = 'La CLABE de la cuenta '.($i + 1).' no es válida (revisa el dígito verificador).';
            }
        }
        // Las series de los giros no pueden repetir las de facturación
        $seriesFact = collect($data['series'] ?? [])->pluck('serie');
        foreach ($data['giros'] ?? [] as $i => $g) {
            if ($seriesFact->contains($g['serie'])) {
                $errores["giros.$i.serie"] = "La serie {$g['serie']} ya se usa en facturación.";
            }
        }
        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        // Una sola serie de facturación predeterminada por tipo de documento
        $series = collect($data['series'] ?? [])->values()->groupBy('tipo')->flatMap(function ($grupo) {
            $grupo = $grupo->values();
            $pred = $grupo->search(fn ($s) => ! empty($s['predeterminada']));

            return $grupo->map(fn ($s, $i) => [...$s, 'predeterminada' => $i === ($pred === false ? 0 : $pred)]);
        })->values()->all();

        return [
            'empresa' => collect($data)->only(self::CAMPOS)->all(),
            'cuentas' => array_values($data['cuentas'] ?? []),
            'giros' => array_values($data['giros'] ?? []),
            'series' => $series,
        ];
    }

    private function sincronizar(Request $request, Empresa $e, array $v, int $yo): void
    {
        // Cuentas bancarias
        $conservar = [];
        foreach ($v['cuentas'] as $i => $c) {
            $campos = [...collect($c)->only('banco', 'alias', 'cuenta', 'clabe', 'moneda')->all(), 'orden' => $i];
            $cuenta = ! empty($c['id']) ? $e->cuentas()->whereKey($c['id'])->first() : null;
            $cuenta ? $cuenta->update($campos) : $cuenta = $e->cuentas()->create($campos);
            $conservar[] = $cuenta->id;
        }
        $e->cuentas()->whereNotIn('id', $conservar)->delete();

        // Giros (baja lógica: las notas emitidas siguen apuntando a su giro)
        $conservar = [];
        foreach ($v['giros'] as $i => $g) {
            $campos = [...collect($g)->only('nombre', 'serie', 'folio_siguiente', 'digitos', 'color', 'nombre_comercial', 'telefono', 'correo', 'domicilio', 'leyenda')->all(), 'orden' => $i, 'updated_by' => $yo];
            $giro = ! empty($g['id']) ? $e->giros()->whereKey($g['id'])->first() : null;
            $giro ? $giro->update($campos) : $giro = $e->giros()->create([...$campos, 'created_by' => $yo]);
            $archivo = $request->file("giros.$i.logo");
            if ($archivo instanceof UploadedFile) {
                $giro->forceFill(['logo' => $archivo->store('giros', 'public')])->save();
            } elseif ($request->boolean("giros.$i.quitar_logo")) {
                $giro->forceFill(['logo' => null])->save();
            }
            $conservar[] = $giro->id;
        }
        $e->giros()->whereNotIn('id', $conservar)->get()->each->delete();

        // Series de facturación (aún no hay CFDI emitidos: las quitadas se eliminan)
        $conservar = [];
        foreach ($v['series'] as $s) {
            $campos = collect($s)->only(['tipo', 'serie', 'folio_siguiente', 'digitos', 'predeterminada'])->all();
            $serie = ! empty($s['id']) ? $e->series()->whereKey($s['id'])->first() : $e->series()->where('serie', $s['serie'])->first();
            $serie ? $serie->update($campos) : $serie = $e->series()->create($campos);
            $conservar[] = $serie->id;
        }
        $e->series()->whereNotIn('id', $conservar)->delete();
    }

    /** Al reemplazar el logotipo no se borra el archivo anterior: lo conservan los documentos ya emitidos. */
    private function guardarLogo(Request $request, Empresa $empresa): void
    {
        if ($request->hasFile('logo')) {
            $empresa->forceFill(['logo' => $request->file('logo')->store('empresas', 'public')])->save();
        } elseif ($request->boolean('quitar_logo')) {
            $empresa->forceFill(['logo' => null])->save();
        }
    }

    private function imagenEmbebida(?string $ruta): ?string
    {
        if (! $ruta || ! Storage::disk('public')->exists($ruta)) {
            return null;
        }

        return 'data:'.Storage::disk('public')->mimeType($ruta).';base64,'.base64_encode(Storage::disk('public')->get($ruta));
    }

    private function datos(Empresa $e): array
    {
        $regimen = Sat::REGIMENES[$e->regimen_fiscal] ?? null;
        $url = fn (?string $r) => $r ? '/storage/'.$r : null;

        return [
            ...$e->only('id', 'activo', ...self::CAMPOS),
            'regimen_nombre' => $regimen ? "{$e->regimen_fiscal} · {$regimen[0]}" : null,
            'persona' => Sat::esMoral($e->rfc) ? 'Moral' : 'Física',
            'logo_url' => $url($e->logo),
            'cuentas' => $e->cuentas->map(fn (CuentaBancaria $c) => $c->only('id', 'banco', 'alias', 'cuenta', 'clabe', 'moneda')),
            'giros' => $e->giros->map(fn (Giro $g) => [
                ...$g->only('id', 'nombre', 'serie', 'folio_siguiente', 'digitos', 'color', 'nombre_comercial', 'telefono', 'correo', 'domicilio', 'leyenda'),
                'logo_url' => $url($g->logo),
                'siguiente' => $g->siguiente(),
            ]),
            'series' => $e->series->map(fn (Serie $s) => [...$s->only('id', 'tipo', 'serie', 'folio_siguiente', 'digitos', 'predeterminada'), 'siguiente' => $s->siguiente()]),
            'usuarios' => $e->usuarios->map(fn ($u) => $u->only('id', 'name', 'rol')),
            'creado' => $e->created_at?->format('Y-m-d H:i'),
            'creado_por' => $e->creador?->name,
            'modificado' => $e->updated_at?->format('Y-m-d H:i'),
            'modificado_por' => $e->editor?->name,
        ];
    }
}
