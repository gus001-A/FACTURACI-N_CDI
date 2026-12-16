<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Datos del emisor para el CFDI 4.0
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('regimen_fiscal', 3)->nullable()->after('nombre_corto');
            $table->string('codigo_postal', 5)->nullable()->after('regimen_fiscal'); // Lugar de expedición
            $table->string('correo', 150)->nullable()->after('codigo_postal');
            $table->string('telefono', 15)->nullable()->after('correo');
            $table->string('logo')->nullable()->after('color');
            // Domicilio fiscal
            $table->string('calle', 120)->nullable();
            $table->string('num_exterior', 15)->nullable();
            $table->string('num_interior', 15)->nullable();
            $table->string('colonia', 100)->nullable();
            $table->string('municipio', 100)->nullable();
            $table->string('estado', 40)->nullable();
            $table->string('pais', 60)->default('México');
        });

        // Series (prefijos) y folios consecutivos por empresa y tipo de documento
        Schema::create('series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('tipo', 20); // factura | publico | prefactura (las notas de venta usan los giros)
            $table->string('serie', 10);
            $table->string('descripcion', 120)->nullable();
            $table->unsignedInteger('folio_siguiente')->default(1);
            $table->unsignedTinyInteger('digitos')->default(6);
            $table->boolean('predeterminada')->default(false);
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['empresa_id', 'serie']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('series');
        Schema::table('empresas', fn (Blueprint $t) => $t->dropColumn(['regimen_fiscal', 'codigo_postal', 'correo', 'telefono', 'logo', 'calle', 'num_exterior', 'num_interior', 'colonia', 'municipio', 'estado', 'pais']));
    }
};
