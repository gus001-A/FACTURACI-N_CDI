<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bitácora de cada carga masiva de artículos: quién, cuándo, a qué empresa y con qué resultado
        Schema::create('importaciones_articulos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archivo', 255);
            $table->string('existentes', 12); // actualizar | omitir
            $table->unsignedInteger('leidos')->default(0);
            $table->unsignedInteger('nuevos')->default(0);
            $table->unsignedInteger('actualizados')->default(0);
            $table->unsignedInteger('omitidos')->default(0);
            $table->unsignedInteger('errores')->default(0);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['empresa_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('importaciones_articulos');
    }
};
