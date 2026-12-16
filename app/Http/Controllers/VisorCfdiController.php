<?php

namespace App\Http\Controllers;

use App\Models\CfdiEmitido;
use App\Models\CfdiRecibido;
use App\Support\CatalogosSat;
use App\Support\LectorCfdi;
use App\Support\Sat;
use App\Support\VisorCfdi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Visor de CFDI: abre cualquier XML (subido o de los registros) y lo muestra como factura, como XML y en PDF.
 * Un XML subido al visor no se guarda en el sistema: solo se conserva un rato para generar su PDF.
 */
class VisorCfdiController extends Controller
{
    public function index(Request $request): Response
    {
        $abrir = in_array($request->query('tipo'), ['emitido', 'recibido'], true) && ctype_digit((string) $request->query('id'))
            ? ['tipo' => $request->query('tipo'), 'id' => (int) $request->query('id')] : null;

        return Inertia::render('Visor/Index', ['abrir' => $abrir]);
    }

    /** Lee un XML subido. */
    public function leer(Request $request): array
    {
        $request->validate(['archivo' => ['required', 'file', 'max:5120', 'extensions:xml']],
            ['archivo.required' => 'Selecciona un archivo XML.', 'archivo.extensions' => 'El archivo debe ser un XML (.xml).', 'archivo.max' => 'El XML pesa más de 5 MB.']);
        $xml = (string) file_get_contents($request->file('archivo')->getRealPath());
        try {
            $d = VisorCfdi::analizar($xml);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }
        $token = Str::random(32);
        Cache::put("visor:{$request->user()->id}:{$token}", $xml, now()->addHours(2));

        return ['nombre' => $request->file('archivo')->getClientOriginalName(), 'datos' => $d, 'pdf' => "/visor/pdf/{$token}", 'descarga' => null];
    }

    /** PDF de un XML subido al visor. */
    public function pdf(Request $request, string $token): HttpResponse
    {
        $xml = Cache::get("visor:{$request->user()->id}:{$token}");
        abort_unless(is_string($xml), 404, 'El XML ya no está disponible: vuelve a abrirlo en el visor.');
        $c = (new CfdiEmitido)->forceFill(LectorCfdi::leer($xml));
        $d = VisorCfdi::analizar($xml);
        $pdf = Pdf::loadView('formatos.cfdi_recibido', [
            'c' => $c, 'empresa' => null, 'tipos' => LectorCfdi::TIPOS, 'logo' => null, 'prueba' => $d['prueba'],
            'aviso' => 'Vista de un XML abierto en el visor de SIFAC. El documento con validez fiscal es el XML timbrado.',
            'pie' => 'Representación impresa de un CFDI · Generada por SIFAC a partir del XML',
            'regimen' => $c->emisor_regimen ? $c->emisor_regimen.' · '.(Sat::REGIMENES[$c->emisor_regimen][0] ?? '') : '—',
            'uso' => $c->uso_cfdi ? $c->uso_cfdi.' · '.(Sat::USOS_CFDI[$c->uso_cfdi][0] ?? '') : '—',
            'forma' => $c->forma_pago ? $c->forma_pago.' · '.(Sat::FORMAS_PAGO[$c->forma_pago] ?? '') : '—',
            'metodo' => $c->metodo_pago ? $c->metodo_pago.' · '.(CatalogosSat::METODOS_PAGO[$c->metodo_pago] ?? '') : '—',
        ])->setPaper('letter');
        $nombre = "{$c->emisor_rfc} {$c->serieFolio()}.pdf";

        return $request->boolean('descargar') ? $pdf->download($nombre) : $pdf->stream($nombre);
    }

    /** XML de un CFDI de los registros (emitido o recibido). */
    public function cfdi(Request $request, string $tipo, int $id): array
    {
        $u = $request->user();
        if ($tipo === 'emitido') {
            $c = CfdiEmitido::findOrFail($id);
            abort_unless($c->empresa && ($u->puedeEn($c->empresa, 'consultar') || ($u->puedeEn($c->empresa, 'facturar') && (int) $c->created_by === (int) $u->id)), 403, 'No tienes acceso a este CFDI.');
            [$pdf, $descarga] = $u->puedeEn($c->empresa, 'consultar') ? ["/emitidos/{$c->id}/pdf", "/emitidos/{$c->id}/xml"] : ["/facturar/{$c->id}/pdf", "/facturar/{$c->id}/xml"];
        } else {
            abort_unless($tipo === 'recibido', 404);
            $c = CfdiRecibido::findOrFail($id);
            abort_unless($c->empresa && $u->puedeEn($c->empresa, 'consultar'), 403, 'No tienes acceso a este CFDI.');
            [$pdf, $descarga] = ["/recibidos/{$c->id}/pdf", "/recibidos/{$c->id}/xml"];
        }
        abort_unless($c->archivo && Storage::disk('local')->exists($c->archivo), 404, 'No se encontró el XML de este CFDI.');
        try {
            $d = VisorCfdi::analizar(Storage::disk('local')->get($c->archivo));
        } catch (RuntimeException $e) {
            abort(422, $e->getMessage());
        }

        return ['nombre' => basename($c->archivo), 'datos' => $d, 'pdf' => $pdf, 'descarga' => $descarga, 'estado' => $c->estado ?? null];
    }
}
