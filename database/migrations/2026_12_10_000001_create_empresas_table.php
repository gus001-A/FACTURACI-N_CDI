<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Empresas emisoras. Su configuración completa (series, folios, prefijos, CSD) vivirá en el módulo Configuración.
        Schema::create('empresas', function (Blueprint $table) {
            $table->id();
            $table->string('rfc', 13)->unique();
            $table->string('razon_social');
            $table->string('nombre_corto', 60);
            $table->string('color', 9)->default('#6d5dfc');
            $table->boolean('activo')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        // Empresas en las que puede trabajar cada usuario (capturistas y administradores)
        Schema::create('empresa_user', function (Blueprint $table) {
            $table->foreignId('empresa_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['empresa_id', 'user_id']);
        });

        // Bitácora de auditoría: usuario, fecha y hora de cada movimiento
        Schema::create('sys_logs', function (Blueprint $table) {
            $table->id();
            $table->string('modulo', 40)->index();
            $table->string('tabla', 60);
            $table->unsignedBigInteger('registro_id')->nullable();
            $table->string('registro')->nullable();
            $table->string('accion', 60);
            $table->text('detalle')->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tabla', 'registro_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys_logs');
        Schema::dropIfExists('empresa_user');
        Schema::dropIfExists('empresas');
    }
};
