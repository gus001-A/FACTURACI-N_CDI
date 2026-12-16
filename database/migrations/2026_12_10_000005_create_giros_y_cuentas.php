<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Giros del negocio (farmacia, laboratorio…): cada uno con su serie, consecutivo, logotipo y formato de nota de venta
        Schema::create('giros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('nombre', 80);
            $table->string('serie', 10);
            $table->unsignedInteger('folio_siguiente')->default(1);
            $table->unsignedTinyInteger('digitos')->default(5);
            // Sin logotipo propio se usa el de la empresa. Los archivos no se borran al reemplazarlos:
            // las notas ya emitidas conservan el logotipo con el que se generaron.
            $table->string('logo')->nullable();
            $table->string('color', 9)->default('#6d5dfc'); // color del formato impreso
            // Datos comerciales que aparecen en la nota
            $table->string('nombre_comercial', 120)->nullable();
            $table->string('telefono', 15)->nullable();
            $table->string('correo', 150)->nullable();
            $table->string('domicilio', 255)->nullable();
            $table->string('leyenda', 500)->nullable();
            $table->unsignedSmallInteger('orden')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['empresa_id', 'serie']);
        });

        // Cuentas bancarias de cada empresa (pueden ser varias del mismo banco)
        Schema::create('cuentas_bancarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->string('banco', 60);
            $table->string('alias', 80)->nullable();
            $table->string('cuenta', 20)->nullable();
            $table->char('clabe', 18)->nullable();
            $table->char('moneda', 3)->default('MXN');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
            $table->softDeletes(); // la conciliación de una cuenta quitada se conserva
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cuentas_bancarias');
        Schema::dropIfExists('giros');
    }
};
