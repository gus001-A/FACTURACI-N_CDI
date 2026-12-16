<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notas_venta', function (Blueprint $table) {
            $table->date('fecha_factura')->nullable()->after('fecha');                       // fecha de la factura relacionada (independiente)
            $table->string('condiciones', 10)->default('contado')->after('forma_pago');      // contado | credito
            $table->date('vencimiento')->nullable()->after('condiciones');
            $table->decimal('pago_recibido', 14, 2)->default(0)->after('total');             // pagado al emitir (contado = total; crédito = anticipo)
            $table->string('observaciones_cliente', 500)->nullable()->after('observaciones'); // se imprimen en la nota
        });
        // Las notas existentes se consideran de contado y pagadas al emitirse
        DB::table('notas_venta')->update(['pago_recibido' => DB::raw('total')]);
    }

    public function down(): void
    {
        Schema::table('notas_venta', fn (Blueprint $table) => $table->dropColumn(['fecha_factura', 'condiciones', 'vencimiento', 'pago_recibido', 'observaciones_cliente']));
    }
};
