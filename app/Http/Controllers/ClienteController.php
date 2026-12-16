<?php

namespace App\Http\Controllers;

use App\Models\Cliente;
use App\Models\SysLog;
use App\Support\ConstanciaFiscal;
use App\Support\Sat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/** Clientes (receptores del CFDI 4.0): catálogo general, compartido por todas las empresas. */
class ClienteController extends Controller
{
    private const CAMPOS = [
        'rfc', 'razon_social', 'nombre_comercial', 'regimen_fiscal', 'uso_cfdi', 'residencia_fiscal', 'num_reg_id_trib',
        'telefono', 'telefono_ext', 'celular', 'correo', 'correo_alterno',
        'pais', 'codigo_postal', 'estado', 'municipio', 'localidad', 'colonia', 'calle', 'num_exterior', 'num_interior', 'referencia',
    ];

    private const NOMBRES = [
        'rfc' => 'RFC', 'razon_social' => 'razón social', 'nombre_comercial' => 'nombre comercial', 'regimen_fiscal' => 'régimen fiscal', 'uso_cfdi' => 'uso CFDI',
        'residencia_fiscal' => 'residencia fiscal', 'num_reg_id_trib' => 'número de registro tributario', 'telefono' => 'teléfono', 'telefono_ext' => 'extensión',
        'celular' => 'celular', 'correo' => 'correo', 'correo_alterno' => 'correo alterno', 'pais' => 'país', 'codigo_postal' => 'código postal',
        'num_exterior' => 'número exterior', 'num_interior' => 'número interior',
    ];

    public function index(Request $request): Response
    {
        $this->autorizar($request);

        return Inertia::render('Clientes/Index', [
            'clientes' => Cliente::with(['creador:id,name', 'editor:id,name'])->orderBy('razon_social')->get()->map(fn (Cliente $c) => $this->fila($c)),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->formulario($request, null);
    }

    public function edit(Request $request, Cliente $cliente): Response
    {
        $this->autorizar($request);

        return $this->formulario($request, $cliente);
    }

    /** Detalle e historial de movimientos. */
    public function show(Request $request, Cliente $cliente): array
    {
        $this->autorizar($request);

        return [
            'historial' => SysLog::with('usuario:id,name')->where('tabla', 'clientes')->where('registro_id', $cliente->id)
                ->latest('id')->limit(60)->get()
                ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip]),
        ];
    }

    /** Al capturar un RFC: avisa si ese cliente ya está registrado. */
    public function rfc(Request $request): array
    {
        $this->autorizar($request);
        $rfc = mb_strtoupper(trim((string) $request->query('rfc')));
        $ignorar = $request->integer('ignorar');
        if (! preg_match(Sat::RFC_REGEX, $rfc) || Sat::esGenerico($rfc)) {
            return ['existe' => null];
        }
        $existe = Cliente::where('rfc', $rfc)->when($ignorar, fn ($q) => $q->whereKeyNot($ignorar))->first();

        return ['existe' => $existe?->only('id', 'razon_social')];
    }

    /** Lee la constancia de situación fiscal (PDF) y devuelve los datos para llenar el formulario. No se guarda el archivo. */
    public function constancia(Request $request): array
    {
        $this->autorizar($request);
        $request->validate(['archivo' => ['required', 'file', 'mimes:pdf', 'max:5120']], [
            'archivo.mimes' => 'La constancia debe ser un archivo PDF.',
            'archivo.max' => 'La constancia pesa más de 5 MB.',
        ]);
        try {
            $datos = ConstanciaFiscal::desdeArchivo($request->file('archivo')->getRealPath());
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }

        return $datos;
    }

    public function store(Request $request): RedirectResponse
    {
        $this->autorizar($request);
        $datos = $this->validar($request);
        $yo = $request->user()->id;
        $c = Cliente::create([...$datos, 'created_by' => $yo, 'updated_by' => $yo]);
        SysLog::registrar('clientes', $c, 'Alta de cliente', "{$c->rfc} · {$c->razon_social}");

        return redirect('/clientes')->with('success', "Cliente {$c->razon_social} registrado.");
    }

    public function update(Request $request, Cliente $cliente): RedirectResponse
    {
        $this->autorizar($request);
        $datos = $this->validar($request, $cliente);
        $antes = $cliente->only(self::CAMPOS);
        $cliente->fill([...$datos, 'updated_by' => $request->user()->id])->save();

        $cambios = collect($antes)->filter(fn ($v, $k) => (string) $v !== (string) $cliente->$k)->keys()->map(fn ($k) => self::NOMBRES[$k] ?? $k);
        SysLog::registrar('clientes', $cliente, 'Modificación', $cambios->isEmpty() ? 'Sin cambios' : 'Cambió: '.$cambios->implode(', '));

        return redirect('/clientes')->with('success', "Cliente {$cliente->razon_social} actualizado.");
    }

    public function estado(Request $request, Cliente $cliente): RedirectResponse
    {
        $this->autorizar($request);
        $cliente->forceFill(['activo' => ! $cliente->activo, 'updated_by' => $request->user()->id])->save();
        SysLog::registrar('clientes', $cliente, $cliente->activo ? 'Activación' : 'Desactivación');

        return back()->with('success', $cliente->activo ? "{$cliente->razon_social} vuelve a aparecer al facturar." : "{$cliente->razon_social} ya no aparecerá al facturar.");
    }

    /** Eliminación lógica: los CFDI emitidos conservan los datos del receptor. */
    public function destroy(Request $request, Cliente $cliente): RedirectResponse
    {
        $this->autorizar($request);
        $cliente->forceFill(['updated_by' => $request->user()->id])->save();
        $cliente->delete();
        SysLog::registrar('clientes', $cliente, 'Eliminación', "{$cliente->rfc} · {$cliente->razon_social}");

        return back()->with('success', "Cliente {$cliente->razon_social} eliminado.");
    }

    private function formulario(Request $request, ?Cliente $cliente): Response
    {
        $this->autorizar($request);

        return Inertia::render('Clientes/Form', [
            'cliente' => $cliente ? ['id' => $cliente->id, ...$cliente->only(self::CAMPOS), 'creado' => $cliente->created_at?->format('Y-m-d H:i'),
                'creado_por' => $cliente->creador?->name, 'modificado' => $cliente->updated_at?->format('Y-m-d H:i'), 'modificado_por' => $cliente->editor?->name] : null,
            'regimenes' => Sat::regimenes(),
            'usos' => Sat::usos(),
            'paises' => Sat::paises(),
            'estados' => Sat::ESTADOS,
            'genericos' => ['publico' => Sat::RFC_PUBLICO, 'extranjero' => Sat::RFC_EXTRANJERO],
        ]);
    }

    /** Los clientes son generales: los administra quien tenga el permiso «clientes» en alguna de sus empresas. */
    private function autorizar(Request $request): void
    {
        abort_unless($request->user()->puedeEnAlguna('clientes'), 403, 'No tienes permiso para administrar clientes.');
    }

    private function validar(Request $request, ?Cliente $cliente = null): array
    {
        $limpio = fn ($v) => ($t = trim(preg_replace('/\s+/', ' ', (string) $v))) === '' ? null : $t;
        $digitos = fn ($v) => preg_replace('/\D/', '', (string) $v) ?: null;
        $rfc = mb_strtoupper(preg_replace('/[\s-]/', '', (string) $request->input('rfc')));
        $extranjero = $rfc === Sat::RFC_EXTRANJERO;
        $publico = $rfc === Sat::RFC_PUBLICO;
        $request->merge([
            'rfc' => $rfc,
            'razon_social' => mb_strtoupper((string) $limpio($request->input('razon_social'))),
            'nombre_comercial' => $limpio($request->input('nombre_comercial')),
            'telefono' => $digitos($request->input('telefono')),
            'telefono_ext' => $digitos($request->input('telefono_ext')),
            'celular' => $digitos($request->input('celular')),
            'pais' => $request->input('pais') ?: 'MEX',
            // Solo los extranjeros llevan residencia fiscal y registro tributario
            'residencia_fiscal' => $extranjero ? $request->input('residencia_fiscal') : null,
            'num_reg_id_trib' => $extranjero ? $limpio($request->input('num_reg_id_trib')) : null,
        ]);
        $nacional = $request->input('pais') === 'MEX';

        $data = $request->validate([
            'rfc' => ['required', 'regex:'.Sat::RFC_REGEX],
            'razon_social' => ['required', 'string', 'max:255'],
            'nombre_comercial' => ['required', 'string', 'max:255'],
            'regimen_fiscal' => ['required', Rule::in(array_map('strval', array_keys(Sat::REGIMENES)))],
            'uso_cfdi' => ['required', Rule::in(array_keys(Sat::USOS_CFDI))],
            'residencia_fiscal' => [Rule::requiredIf($extranjero), 'nullable', Rule::in(array_keys(Sat::PAISES)), 'not_in:MEX'],
            'num_reg_id_trib' => [Rule::requiredIf($extranjero), 'nullable', 'string', 'max:40'],
            'telefono' => ['nullable', 'digits:10'],
            'telefono_ext' => ['nullable', 'digits_between:1,6'],
            'celular' => ['nullable', 'digits:10'],
            'correo' => ['nullable', 'email', 'max:150'],
            'correo_alterno' => ['nullable', 'email', 'max:150', 'different:correo'],
            'pais' => ['required', Rule::in(array_keys(Sat::PAISES))],
            'codigo_postal' => $nacional ? [Rule::requiredIf(! $extranjero && ! $publico), 'nullable', 'digits:5'] : ['nullable', 'string', 'max:10'],
            'estado' => $nacional ? ['nullable', Rule::in(Sat::ESTADOS)] : ['nullable', 'string', 'max:60'],
            'municipio' => ['nullable', 'string', 'max:100'],
            'localidad' => ['nullable', 'string', 'max:100'],
            'colonia' => ['nullable', 'string', 'max:100'],
            'calle' => ['nullable', 'string', 'max:120'],
            'num_exterior' => ['nullable', 'string', 'max:15'],
            'num_interior' => ['nullable', 'string', 'max:15'],
            'referencia' => ['nullable', 'string', 'max:255'],
        ], [
            'rfc.regex' => 'El RFC no tiene un formato válido (12 caracteres para persona moral, 13 para física).',
            'codigo_postal.required' => 'El código postal del domicilio fiscal es obligatorio para facturar (CFDI 4.0).',
            'codigo_postal.digits' => 'El código postal debe tener 5 dígitos.',
            'residencia_fiscal.required' => 'Indica el país de residencia fiscal del cliente extranjero.',
            'residencia_fiscal.not_in' => 'La residencia fiscal de un cliente extranjero no puede ser México.',
            'num_reg_id_trib.required' => 'Captura el número de registro tributario (Tax ID) del cliente extranjero.',
            'telefono.digits' => 'El teléfono debe tener 10 dígitos.',
            'celular.digits' => 'El celular debe tener 10 dígitos.',
            'correo_alterno.different' => 'El correo alterno debe ser distinto del principal.',
        ], self::NOMBRES);

        $errores = [];
        $rfc = $data['rfc'];
        if (! Sat::rfcVerificado($rfc)) {
            $errores['rfc'] = 'El RFC parece mal capturado: su último carácter (dígito verificador) no corresponde. Revísalo con la constancia de situación fiscal.';
        }
        $moral = Sat::esMoral($rfc);
        [$descReg, $fisica, $esMoral] = Sat::REGIMENES[$data['regimen_fiscal']];
        if (Sat::esGenerico($rfc)) {
            if ($data['regimen_fiscal'] !== '616') {
                $errores['regimen_fiscal'] = 'Para el RFC genérico el régimen debe ser 616 · Sin obligaciones fiscales.';
            }
            if ($data['uso_cfdi'] !== 'S01') {
                $errores['uso_cfdi'] = 'Para el RFC genérico el uso CFDI debe ser S01 · Sin efectos fiscales.';
            }
        } elseif ($moral ? ! $esMoral : ! $fisica) {
            $errores['regimen_fiscal'] = "El régimen «{$descReg}» no aplica a una persona ".($moral ? 'moral' : 'física').'.';
        }
        [$descUso, $usoFisica, $usoMoral, $regs] = Sat::USOS_CFDI[$data['uso_cfdi']];
        if (! isset($errores['uso_cfdi']) && ! Sat::esGenerico($rfc)) {
            if ($moral ? ! $usoMoral : ! $usoFisica) {
                $errores['uso_cfdi'] = "El uso «{$descUso}» no aplica a una persona ".($moral ? 'moral' : 'física').'.';
            } elseif (! in_array($data['regimen_fiscal'], $regs, true)) {
                $errores['uso_cfdi'] = "El uso «{$descUso}» no es válido con el régimen {$data['regimen_fiscal']}.";
            }
        }
        if ($moral && preg_match(Sat::REGIMEN_CAPITAL_REGEX, $data['razon_social'])) {
            $errores['razon_social'] = 'En CFDI 4.0 la razón social va sin el régimen capital (p. ej. sin «S.A. DE C.V.»), tal como aparece en la constancia de situación fiscal.';
        }
        if ($rfc === Sat::RFC_PUBLICO && $data['razon_social'] !== 'PUBLICO EN GENERAL') {
            $errores['razon_social'] = 'Con el RFC genérico XAXX010101000 la razón social debe ser «PUBLICO EN GENERAL».';
        }
        // Un RFC no se repite en el catálogo (los extranjeros se distinguen por su registro tributario)
        $repetido = Cliente::where('rfc', $rfc)->when($cliente, fn ($q) => $q->whereKeyNot($cliente->id))
            ->when($rfc === Sat::RFC_EXTRANJERO, fn ($q) => $q->where('num_reg_id_trib', $data['num_reg_id_trib']))->first();
        if ($repetido) {
            $errores['rfc'] = "Ya está registrado {$repetido->razon_social} con ese RFC.";
        }
        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        // Público en general y extranjeros: al facturar, el domicilio fiscal del receptor será el lugar de expedición de la empresa emisora

        return collect($data)->only(self::CAMPOS)->all();
    }

    private function fila(Cliente $c): array
    {
        $reg = Sat::REGIMENES[$c->regimen_fiscal] ?? null;
        $uso = Sat::USOS_CFDI[$c->uso_cfdi] ?? null;

        return [
            'id' => $c->id,
            ...$c->only(self::CAMPOS),
            'activo' => $c->activo,
            'estado_txt' => $c->activo ? 'Activo' : 'Inactivo',
            'persona' => Sat::esGenerico($c->rfc) ? ($c->esExtranjero() ? 'Extranjero' : 'Público en general') : (Sat::esMoral($c->rfc) ? 'Moral' : 'Física'),
            'regimen_nombre' => $reg ? "{$c->regimen_fiscal} · {$reg[0]}" : $c->regimen_fiscal,
            'uso_nombre' => $uso ? "{$c->uso_cfdi} · {$uso[0]}" : $c->uso_cfdi,
            'pais_nombre' => Sat::PAISES[$c->pais] ?? $c->pais,
            'residencia_nombre' => $c->residencia_fiscal ? (Sat::PAISES[$c->residencia_fiscal] ?? $c->residencia_fiscal) : null,
            'ubicacion' => collect([$c->municipio, $c->estado])->filter()->implode(', ') ?: ($c->pais !== 'MEX' ? (Sat::PAISES[$c->pais] ?? $c->pais) : null),
            'domicilio' => $c->domicilioTexto(),
            'creado' => $c->created_at?->format('Y-m-d H:i'),
            'creado_por' => $c->creador?->name,
            'modificado' => $c->updated_at?->format('Y-m-d H:i'),
            'modificado_por' => $c->editor?->name,
        ];
    }
}
