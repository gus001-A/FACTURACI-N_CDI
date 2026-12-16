<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // CFDI emitidos desde SIFAC: de dónde salieron y si el timbre es de pruebas (sin validez fiscal)
        Schema::table('cfdi_emitidos', function (Blueprint $table) {
            $table->boolean('prueba')->default(false)->after('archivo');
            $table->string('origen', 12)->nullable()->after('prueba'); // individual · publico · masiva · prefactura (null: XML cargado)
            $table->foreignId('prefactura_id')->nullable()->after('origen')->constrained('prefacturas')->nullOnDelete();
        });
        // La prefactura timbrada y las notas de venta facturadas apuntan a su CFDI
        Schema::table('prefacturas', function (Blueprint $table) {
            $table->foreignId('cfdi_emitido_id')->nullable()->after('estado')->constrained('cfdi_emitidos')->nullOnDelete();
        });
        Schema::table('notas_venta', function (Blueprint $table) {
            $table->foreignId('cfdi_emitido_id')->nullable()->after('estado')->constrained('cfdi_emitidos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('notas_venta', fn (Blueprint $t) => $t->dropConstrainedForeignId('cfdi_emitido_id'));
        Schema::table('prefacturas', fn (Blueprint $t) => $t->dropConstrainedForeignId('cfdi_emitido_id'));
        Schema::table('cfdi_emitidos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('prefactura_id');
            $table->dropColumn(['prueba', 'origen']);
        });
    }
};
