<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bitácora de cargas de XML emitidos (acumulativas, se pueden deshacer)
        Schema::create('cargas_emitidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archivos', 255);
            $table->unsignedInteger('leidos')->default(0);
            $table->unsignedInteger('nuevos')->default(0);
            $table->unsignedInteger('restaurados')->default(0);
            $table->unsignedInteger('duplicados')->default(0);
            $table->string('periodos', 255)->nullable();
            $table->foreignId('deshecha_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('deshecha_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        // Registro de CFDI emitidos por la empresa (XML timbrados) con su estado de cancelación y envío
        Schema::create('cfdi_emitidos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('carga_emitido_id')->nullable()->constrained('cargas_emitidos')->nullOnDelete();
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->nullOnDelete();
            $table->char('uuid', 36);
            $table->string('version', 4);
            $table->char('tipo', 1);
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
            foreach (['subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta', 'ieps', 'ret_isr', 'ret_iva', 'total'] as $c) {
                $table->decimal($c, 16, 2)->default(0);
            }
            $table->json('conceptos');
            $table->json('relacionados')->nullable();
            $table->json('pagos')->nullable();
            $table->string('archivo', 255);
            // vigente · en_proceso (espera aceptación del receptor) · cancelado
            $table->string('estado', 12)->default('vigente');
            $table->char('motivo_cancelacion', 2)->nullable();
            $table->char('folio_sustitucion', 36)->nullable();
            $table->foreignId('cancelacion_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelacion_solicitada_at')->nullable();
            $table->timestamp('cancelado_at')->nullable();
            $table->string('cancelacion_nota', 500)->nullable();
            $table->timestamp('enviado_at')->nullable();
            $table->string('enviado_a', 255)->nullable();
            $table->text('observaciones')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['empresa_id', 'uuid']);
            $table->index(['empresa_id', 'fecha']);
            $table->index(['empresa_id', 'receptor_rfc']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cfdi_emitidos');
        Schema::dropIfExists('cargas_emitidos');
    }
};
