<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Carga acumulativa: cada CFDI recuerda la carga que lo agregó (para resaltarlo y poder deshacer esa carga)
        Schema::table('cargas_recibidos', function (Blueprint $table) {
            $table->unsignedInteger('restaurados')->default(0)->after('nuevos');
            $table->string('periodos', 255)->nullable()->after('omitidos');
            $table->foreignId('deshecha_por')->nullable()->after('periodos')->constrained('users')->nullOnDelete();
            $table->timestamp('deshecha_at')->nullable()->after('deshecha_por');
        });
        Schema::table('cfdi_recibidos', function (Blueprint $table) {
            $table->foreignId('carga_recibido_id')->nullable()->after('empresa_id')->constrained('cargas_recibidos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cfdi_recibidos', fn (Blueprint $t) => $t->dropConstrainedForeignId('carga_recibido_id'));
        Schema::table('cargas_recibidos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deshecha_por');
            $table->dropColumn(['restaurados', 'periodos', 'deshecha_at']);
        });
    }
};
