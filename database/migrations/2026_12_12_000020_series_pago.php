<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Serie para los complementos de pago (CFDI tipo P) en cada empresa que aún no la tenga: prefijo de su serie de facturas + «CP». */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('empresas')->get(['id', 'nombre_corto']) as $e) {
            if (DB::table('series')->where('empresa_id', $e->id)->where('tipo', 'pago')->exists()) {
                continue;
            }
            $factura = DB::table('series')->where('empresa_id', $e->id)->where('tipo', 'factura')->orderByDesc('predeterminada')->value('serie');
            $prefijo = $factura ? preg_replace('/F$/', '', $factura) : mb_strtoupper(mb_substr(preg_replace('/[^A-Za-z]/', '', (string) $e->nombre_corto), 0, 2));
            $serie = $prefijo.'CP';
            for ($i = 2; DB::table('series')->where('empresa_id', $e->id)->where('serie', $serie)->exists(); $i++) {
                $serie = $prefijo.'CP'.$i;
            }
            DB::table('series')->insert(['empresa_id' => $e->id, 'tipo' => 'pago', 'serie' => $serie, 'descripcion' => 'Complementos de pago', 'folio_siguiente' => 1,
                'digitos' => 6, 'predeterminada' => true, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('series')->where('tipo', 'pago')->where('descripcion', 'Complementos de pago')->delete();
    }
};
