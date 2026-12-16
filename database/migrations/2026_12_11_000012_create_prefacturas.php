<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Prefactura: borrador de un CFDI 4.0 de ingreso para revisarlo antes de timbrar
        Schema::create('prefacturas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('serie_id')->nullable()->constrained('series')->nullOnDelete();
            $table->string('serie', 10);
            $table->unsignedInteger('numero');
            $table->string('folio', 30);
            $table->date('fecha');
            // Receptor (foto al guardar)
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->nullOnDelete();
            $table->string('receptor_rfc', 13);
            $table->string('receptor_nombre', 255);
            $table->string('receptor_cp', 10);
            $table->string('receptor_regimen', 3);
            $table->string('uso_cfdi', 4);
            // Datos del comprobante
            $table->char('metodo_pago', 3);
            $table->string('forma_pago', 2);
            $table->char('moneda', 3)->default('MXN');
            $table->decimal('tipo_cambio', 12, 6)->nullable();
            $table->string('condiciones', 255)->nullable();
            // Totales
            $table->decimal('subtotal', 16, 2)->default(0);
            $table->decimal('descuento', 16, 2)->default(0);
            $table->decimal('iva_16', 16, 2)->default(0);
            $table->decimal('iva_8', 16, 2)->default(0);
            $table->decimal('base_iva_0', 16, 2)->default(0);
            $table->decimal('base_exenta', 16, 2)->default(0);
            $table->decimal('ret_isr', 16, 2)->default(0);
            $table->decimal('ret_iva', 16, 2)->default(0);
            $table->decimal('total', 16, 2)->default(0);
            $table->text('observaciones')->nullable();
            // borrador → lista (revisada, lista para timbrar) · descartada
            $table->string('estado', 12)->default('borrador');
            $table->foreignId('revisada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revisada_at')->nullable();
            $table->string('motivo_descarte', 255)->nullable();
            $table->foreignId('descartada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('descartada_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['empresa_id', 'folio']);
        });

        Schema::create('conceptos_prefactura', function (Blueprint $table) {
            $table->id();
            $table->foreignId('prefactura_id')->constrained('prefacturas')->cascadeOnDelete();
            $table->unsignedSmallInteger('orden');
            $table->foreignId('articulo_id')->nullable()->constrained('articulos')->nullOnDelete();
            $table->foreignId('nota_venta_id')->nullable()->constrained('notas_venta')->nullOnDelete();
            $table->char('clave_prod_serv', 8);
            $table->string('no_identificacion', 40)->nullable();
            $table->decimal('cantidad', 14, 3);
            $table->string('clave_unidad', 3);
            $table->string('unidad', 40)->nullable();
            $table->string('descripcion', 1000);
            $table->decimal('valor_unitario', 18, 6);
            $table->decimal('importe', 16, 2);
            $table->decimal('descuento', 16, 2)->default(0);
            $table->char('objeto_imp', 2)->default('02');
            $table->string('iva', 6)->default('0.16'); // 0.16, 0.08, 0.00 o exento
            $table->decimal('iva_importe', 16, 2)->default(0);
            $table->decimal('ret_isr_tasa', 8, 6)->nullable();
            $table->decimal('ret_isr', 16, 2)->default(0);
            $table->decimal('ret_iva_tasa', 8, 6)->nullable();
            $table->decimal('ret_iva', 16, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conceptos_prefactura');
        Schema::dropIfExists('prefacturas');
    }
};
