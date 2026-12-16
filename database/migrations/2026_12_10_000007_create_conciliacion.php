<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Marcadores para clasificar movimientos (Clip, Público en general, Factura…)
        Schema::create('marcadores', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 60);
            $table->string('color', 9)->default('#6d5dfc');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        // Cada archivo cargado (se conserva el original tal como lo dio el banco)
        Schema::create('importaciones_banco', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cuenta_bancaria_id')->constrained('cuentas_bancarias')->cascadeOnDelete();
            $table->string('archivo');          // nombre original
            $table->string('ruta');             // copia guardada
            $table->date('desde')->nullable();
            $table->date('hasta')->nullable();
            $table->unsignedInteger('leidos')->default(0);
            $table->unsignedInteger('nuevos')->default(0);
            $table->unsignedInteger('repetidos')->default(0);
            $table->unsignedInteger('diferencias')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('movimientos_bancarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cuenta_bancaria_id')->constrained('cuentas_bancarias')->cascadeOnDelete();
            $table->foreignId('importacion_banco_id')->nullable()->constrained('importaciones_banco')->nullOnDelete();
            $table->date('fecha');
            $table->string('movimiento', 40)->nullable(); // folio o número del banco
            $table->text('concepto');
            $table->string('referencia', 120)->nullable();
            $table->decimal('deposito', 14, 2)->default(0);
            $table->decimal('retiro', 14, 2)->default(0);
            $table->decimal('saldo', 14, 2)->nullable();
            // Importación acumulativa:
            //  · llave = identidad del movimiento (fecha + número del banco o, si no lo trae, fecha + importe + orden estable);
            //  · huella = sus datos (concepto, referencia, importes y saldo).
            // Si un archivo nuevo trae la misma llave con otra huella NO se sobrescribe: se genera una diferencia para revisión manual.
            $table->string('llave', 64);
            $table->string('huella', 64);
            // Conciliación capturada por el usuario (nunca la toca una importación)
            $table->string('folio', 40)->nullable();       // folio / nota de venta
            $table->string('factura', 40)->nullable();
            $table->foreignId('marcador_id')->nullable()->constrained('marcadores')->nullOnDelete();
            $table->string('observacion', 255)->nullable();
            $table->string('estado', 12)->default('pendiente'); // pendiente | proceso | autorizado
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('autorizado_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['cuenta_bancaria_id', 'llave']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'fecha']);
        });

        // Diferencias detectadas al reimportar un movimiento ya registrado (alerta para revisión manual)
        Schema::create('diferencias_movimiento', function (Blueprint $table) {
            $table->id();
            $table->foreignId('movimiento_bancario_id')->constrained('movimientos_bancarios')->cascadeOnDelete();
            $table->foreignId('importacion_banco_id')->nullable()->constrained('importaciones_banco')->nullOnDelete();
            $table->string('huella', 64);   // huella de los datos que trajo el archivo
            $table->json('datos');          // valores del archivo
            $table->json('campos');         // campos que no coinciden
            $table->string('estado', 12)->default('pendiente'); // pendiente | conservado | aplicado
            $table->foreignId('resuelto_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resuelto_at')->nullable();
            $table->timestamps();
            $table->index(['movimiento_bancario_id', 'estado']);
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('diferencias_movimiento');
        Schema::dropIfExists('movimientos_bancarios');
        Schema::dropIfExists('importaciones_banco');
        Schema::dropIfExists('marcadores');
    }
};
