<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** La importación ahora es genérica (el sistema reconoce los encabezados de cualquier banco): ya no hay formatos de banco. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('importaciones_banco', 'formato_banco_id')) {
            Schema::table('importaciones_banco', function (Blueprint $table) {
                $table->dropConstrainedForeignId('formato_banco_id');
            });
        }
        Schema::dropIfExists('formatos_banco');
    }

    public function down(): void {}
};
