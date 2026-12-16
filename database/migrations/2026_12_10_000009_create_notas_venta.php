<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Notas de venta: documento interno (no CFDI) con serie y folio consecutivo del giro.
        // No se borran: se cancelan con motivo, para no dejar huecos ni reutilizar folios.
        Schema::create('notas_venta', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('giro_id')->constrained('giros');
            $table->string('serie', 10);
            $table->unsignedInteger('numero');
            $table->string('folio', 30);
            $table->date('fecha');
            $table->foreignId('cliente_id')->nullable()->constrained('clientes')->nullOnDelete();
            $table->string('cliente_nombre', 255);       // foto del cliente al emitir
            $table->string('cliente_rfc', 13)->nullable();
            $table->string('forma_pago', 2)->default('01');
            $table->decimal('total', 14, 2)->default(0);
            $table->text('observaciones')->nullable();   // notas internas, no se imprimen
            $table->json('formato');                     // foto de los datos y logotipo del giro con que se emitió
            $table->string('estado', 12)->default('vigente'); // vigente | cancelada
            $table->string('motivo_cancelacion', 255)->nullable();
            $table->foreignId('cancelada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelada_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['empresa_id', 'folio']);
            $table->index(['empresa_id', 'fecha']);
        });

        Schema::create('conceptos_nota', function (Blueprint $table) {
            $table->id();
            $table->foreignId('nota_venta_id')->constrained('notas_venta')->cascadeOnDelete();
            $table->unsignedSmallInteger('orden')->default(0);
            $table->decimal('cantidad', 12, 3);
            $table->string('descripcion', 500);
            $table->decimal('precio', 14, 2);
            $table->decimal('importe', 14, 2);
        });

        // Observaciones de los movimientos bancarios: texto libre amplio (concepto real, aclaraciones, referencias…)
        Schema::table('movimientos_bancarios', function (Blueprint $table) {
            $table->text('observacion')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conceptos_nota');
        Schema::dropIfExists('notas_venta');
    }
};
