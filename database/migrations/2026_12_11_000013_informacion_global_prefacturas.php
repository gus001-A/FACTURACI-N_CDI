<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Información global del CFDI (solo público en general): c_Periodicidad, c_Meses y año
        Schema::table('prefacturas', function (Blueprint $table) {
            $table->char('periodicidad', 2)->nullable()->after('uso_cfdi');
            $table->char('meses', 2)->nullable()->after('periodicidad');
            $table->unsignedSmallInteger('anio')->nullable()->after('meses');
        });
    }

    public function down(): void
    {
        Schema::table('prefacturas', fn (Blueprint $table) => $table->dropColumn(['periodicidad', 'meses', 'anio']));
    }
};
