<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogo de códigos postales de SEPOMEX (se carga con: php artisan sepomex:importar archivo.txt)
        Schema::create('codigos_postales', function (Blueprint $table) {
            $table->id();
            $table->char('cp', 5)->index();
            $table->string('colonia', 150);
            $table->string('tipo', 40)->nullable();
            $table->string('municipio', 100);
            $table->string('estado', 40);
            $table->string('ciudad', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('codigos_postales');
    }
};
