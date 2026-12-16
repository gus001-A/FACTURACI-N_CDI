<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Datos opcionales del artículo (no es inventario: no lleva existencias)
        Schema::table('articulos', function (Blueprint $table) {
            $table->string('detalle', 255)->nullable()->after('descripcion'); // descripción adicional o categoría
            $table->string('lote', 40)->nullable()->after('iva');
            $table->date('caducidad')->nullable()->after('lote');
        });
    }

    public function down(): void
    {
        Schema::table('articulos', function (Blueprint $table) {
            $table->dropColumn(['detalle', 'lote', 'caducidad']);
        });
    }
};
