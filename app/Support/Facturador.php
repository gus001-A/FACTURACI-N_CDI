<?php

namespace App\Support;

use App\Models\CfdiEmitido;
use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\Serie;
use App\Models\SysLog;
use App\Support\Timbrado\Timbrador;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Emite un CFDI de ingreso: asigna el folio de la serie, arma el XML, lo timbra y lo registra en el Registro de CFDI.
 * Las notas de venta incluidas quedan como facturadas y la prefactura (si viene de una) como timbrada.
 */
class Facturador
{
    public function __construct(private Timbrador $timbrador) {}

    /**
     * @param  array  $enc  encabezado validado por Comprobante::validar
     * @param  list<array>  $conceptos  conceptos calculados
     */
    public function emitir(Empresa $empresa, int $usuario, array $enc, array $conceptos, int $serieId, string $origen, ?Prefactura $prefactura = null): CfdiEmitido
    {
        return DB::transaction(function () use ($empresa, $usuario, $enc, $conceptos, $serieId, $origen, $prefactura) {
            $serie = Serie::where('empresa_id', $empresa->id)->lockForUpdate()->findOrFail($serieId);
            $numero = $serie->folio_siguiente;
            while (CfdiEmitido::withTrashed()->where('empresa_id', $empresa->id)->where('serie', $serie->serie)->where('folio', (string) $numero)->exists()) {
                $numero++;
            }
            $serie->update(['folio_siguiente' => $numero + 1]);

            $xml = $this->timbrador->timbrar(GeneradorCfdi::xml($empresa, $enc, $conceptos, $serie->serie, (string) $numero, now()), $empresa);
            $d = LectorCfdi::leer($xml);
            $ruta = "emitidos/{$empresa->id}/".substr($d['fecha'], 0, 4)."/{$d['uuid']}.xml";
            Storage::disk('local')->put($ruta, $xml);
            $cfdi = CfdiEmitido::create([...$d, 'empresa_id' => $empresa->id, 'cliente_id' => $enc['cliente_id'] ?? null, 'archivo' => $ruta,
                'prueba' => $this->timbrador->esPrueba(), 'origen' => $origen, 'prefactura_id' => $prefactura?->id,
                'observaciones' => $enc['observaciones'] ?? null, 'created_by' => $usuario, 'updated_by' => $usuario]);

            $notas = collect($conceptos)->pluck('nota_venta_id')->filter()->unique();
            if ($notas->isNotEmpty()) {
                NotaVenta::whereIn('id', $notas)->update(['cfdi_emitido_id' => $cfdi->id]);
                NotaVenta::whereIn('id', $notas)->whereNull('fecha_factura')->update(['fecha_factura' => now()->toDateString()]);
            }
            $prefactura?->update(['estado' => 'timbrada', 'cfdi_emitido_id' => $cfdi->id, 'updated_by' => $usuario]);

            $origenTxt = CfdiEmitido::ORIGENES[$origen] ?? $origen;
            SysLog::registrar('emitidos', $cfdi, 'CFDI timbrado'.($cfdi->prueba ? ' (pruebas)' : ''),
                "{$cfdi->serieFolio()} · {$cfdi->receptor_nombre} · $".number_format($cfdi->total, 2)." · {$origenTxt}".($notas->isNotEmpty() ? " · {$notas->count()} nota(s) de venta" : ''), $usuario);
            if ($prefactura) {
                SysLog::registrar('prefacturas', $prefactura, 'Prefactura timbrada', "{$prefactura->folio} → CFDI {$cfdi->serieFolio()} · {$cfdi->uuid}", $usuario);
            }

            return $cfdi;
        });
    }

    /**
     * Emite un complemento de pago (CFDI tipo P) por un pago del cliente aplicado a una o varias facturas PPD.
     *
     * @param  array  $receptor  rfc, nombre, cp, regimen, cliente_id
     * @param  array  $pago  fecha, forma, monto, num_operacion
     * @param  list<array{cfdi: CfdiEmitido, pagado: float}>  $aplicar
     */
    public function emitirPago(Empresa $empresa, int $usuario, array $receptor, array $pago, array $aplicar, int $serieId, ?string $observaciones = null): CfdiEmitido
    {
        return DB::transaction(function () use ($empresa, $usuario, $receptor, $pago, $aplicar, $serieId, $observaciones) {
            $serie = Serie::where('empresa_id', $empresa->id)->lockForUpdate()->findOrFail($serieId);
            // Los saldos se vuelven a calcular dentro de la transacción para no pagar de más
            $pendientes = Cobranza::pendientes($empresa, $receptor['rfc'])->keyBy('id');
            $docs = [];
            foreach ($aplicar as $a) {
                $c = $pendientes[$a['cfdi']->id] ?? null;
                if (! $c || $a['pagado'] - $c->saldo > 0.009) {
                    throw ValidationException::withMessages(['documentos' => "La factura {$a['cfdi']->serieFolio()} ya no tiene ese saldo por cobrar; vuelve a cargar la pantalla."]);
                }
                $docs[] = ['cfdi' => $c, 'parcialidad' => $c->parcialidad, 'saldo_anterior' => $c->saldo, 'pagado' => round($a['pagado'], 2)];
            }
            $numero = $serie->folio_siguiente;
            while (CfdiEmitido::withTrashed()->where('empresa_id', $empresa->id)->where('serie', $serie->serie)->where('folio', (string) $numero)->exists()) {
                $numero++;
            }
            $serie->update(['folio_siguiente' => $numero + 1]);

            $xml = $this->timbrador->timbrar(GeneradorPago::xml($empresa, $receptor, $pago, $docs, $serie->serie, (string) $numero, now()), $empresa);
            $d = LectorCfdi::leer($xml);
            $ruta = "emitidos/{$empresa->id}/".substr($d['fecha'], 0, 4)."/{$d['uuid']}.xml";
            Storage::disk('local')->put($ruta, $xml);
            $cfdi = CfdiEmitido::create([...$d, 'empresa_id' => $empresa->id, 'cliente_id' => $receptor['cliente_id'] ?? null, 'archivo' => $ruta,
                'prueba' => $this->timbrador->esPrueba(), 'origen' => 'pago', 'observaciones' => $observaciones, 'created_by' => $usuario, 'updated_by' => $usuario]);
            $facturas = collect($docs)->map(fn ($x) => $x['cfdi']->serieFolio().' $'.number_format($x['pagado'], 2))->implode(', ');
            SysLog::registrar('emitidos', $cfdi, 'Complemento de pago timbrado'.($cfdi->prueba ? ' (pruebas)' : ''),
                "{$cfdi->serieFolio()} · {$cfdi->receptor_nombre} · pago $".number_format($pago['monto'], 2)." · {$facturas}", $usuario);
            foreach ($docs as $x) {
                SysLog::registrar('emitidos', $x['cfdi'], 'Pago registrado', "Complemento {$cfdi->serieFolio()} · parcialidad {$x['parcialidad']} · $".number_format($x['pagado'], 2)
                    .' · saldo $'.number_format($x['saldo_anterior'] - $x['pagado'], 2), $usuario);
            }

            return $cfdi;
        });
    }
}
