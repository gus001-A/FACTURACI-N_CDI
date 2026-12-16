<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // CFDI que recibe la empresa de sus proveedores (se cargan los XML timbrados)
        Schema::create('cfdi_recibidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->char('uuid', 36);
            $table->string('version', 4);
            $table->char('tipo', 1); // I ingreso · E egreso · P pago · N nómina · T traslado
            $table->string('serie', 25)->nullable();
            $table->string('folio', 40)->nullable();
            $table->dateTime('fecha');
            $table->dateTime('fecha_timbrado')->nullable();
            $table->string('emisor_rfc', 13);
            $table->string('emisor_nombre', 255)->nullable();
            $table->string('emisor_regimen', 3)->nullable();
            $table->string('receptor_rfc', 13);
            $table->string('receptor_nombre', 255)->nullable();
            $table->string('uso_cfdi', 4)->nullable();
            $table->char('metodo_pago', 3)->nullable();
            $table->string('forma_pago', 2)->nullable();
            $table->char('moneda', 3)->default('MXN');
            $table->decimal('tipo_cambio', 14, 6)->nullable();
            $table->decimal('subtotal', 16, 2)->default(0);
            $table->decimal('descuento', 16, 2)->default(0);
            $table->decimal('iva_16', 16, 2)->default(0);
            $table->decimal('iva_8', 16, 2)->default(0);
            $table->decimal('base_iva_0', 16, 2)->default(0);
            $table->decimal('base_exenta', 16, 2)->default(0);
            $table->decimal('ieps', 16, 2)->default(0);
            $table->decimal('ret_isr', 16, 2)->default(0);
            $table->decimal('ret_iva', 16, 2)->default(0);
            $table->decimal('total', 16, 2)->default(0);
            $table->json('conceptos');
            $table->json('relacionados')->nullable(); // [{tipo_relacion, uuid}]
            $table->json('pagos')->nullable();        // complemento de pagos: [{fecha, forma, moneda, monto, documentos: [{uuid, parcialidad, pagado, saldo}]}]
            $table->string('archivo', 255);           // XML en el disco privado
            $table->foreignId('marcador_id')->nullable()->constrained('marcadores')->nullOnDelete();
            $table->text('observaciones')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['empresa_id', 'uuid']);
            $table->index(['empresa_id', 'fecha']);
            $table->index(['empresa_id', 'emisor_rfc']);
        });

        // Las altas por archivo quedan en una bitácora con usuario, fecha y resultado
        Schema::create('cargas_recibidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archivos', 255);
            $table->unsignedInteger('leidos')->default(0);
            $table->unsignedInteger('nuevos')->default(0);
            $table->unsignedInteger('duplicados')->default(0);
            $table->unsignedInteger('omitidos')->default(0);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cargas_recibidos');
        Schema::dropIfExists('cfdi_recibidos');
    }
};
