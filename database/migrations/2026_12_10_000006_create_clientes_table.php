<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Clientes (receptores del CFDI 4.0): catálogo general para todas las empresas.
        Schema::create('clientes', function (Blueprint $table) {
            $table->id();
            // Datos generales
            $table->string('rfc', 13);
            $table->string('razon_social', 255);
            $table->string('nombre_comercial', 255);
            $table->string('regimen_fiscal', 3);
            $table->string('uso_cfdi', 4);
            $table->char('residencia_fiscal', 3)->nullable(); // solo extranjeros (c_Pais)
            $table->string('num_reg_id_trib', 40)->nullable(); // número de registro tributario en el extranjero
            $table->string('telefono', 10)->nullable();
            $table->string('telefono_ext', 6)->nullable();
            $table->string('celular', 10)->nullable();
            $table->string('correo', 150)->nullable();
            $table->string('correo_alterno', 150)->nullable();
            // Datos adicionales: domicilio
            $table->char('pais', 3)->default('MEX');
            $table->string('codigo_postal', 10)->nullable(); // DomicilioFiscalReceptor
            $table->string('estado', 60)->nullable();
            $table->string('municipio', 100)->nullable();
            $table->string('localidad', 100)->nullable();
            $table->string('colonia', 100)->nullable();
            $table->string('calle', 120)->nullable();
            $table->string('num_exterior', 15)->nullable();
            $table->string('num_interior', 15)->nullable();
            $table->string('referencia', 255)->nullable();
            $table->boolean('activo')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('rfc');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clientes');
    }
};
