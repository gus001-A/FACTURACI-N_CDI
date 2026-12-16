<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Datos personales (name guarda el nombre completo armado con estos campos)
            $table->string('nombres', 80)->nullable()->after('name');
            $table->string('apellido_paterno', 60)->nullable()->after('nombres');
            $table->string('apellido_materno', 60)->nullable()->after('apellido_paterno');
            $table->date('fecha_nacimiento')->nullable()->after('apellido_materno');
            // Domicilio
            $table->string('calle', 120)->nullable();
            $table->string('num_exterior', 15)->nullable();
            $table->string('num_interior', 15)->nullable();
            $table->string('codigo_postal', 5)->nullable();
            $table->string('colonia', 100)->nullable();
            $table->string('municipio', 100)->nullable();
            $table->string('estado', 40)->nullable();
            // Nombre de usuario único, generado a partir del nombre (también sirve para iniciar sesión)
            $table->string('usuario', 40)->nullable()->unique()->after('name');
            // Contraseña temporal: obliga a cambiarla en el siguiente inicio de sesión
            $table->boolean('debe_cambiar_password')->default(false)->after('password');
            $table->string('ultimo_acceso_ip', 45)->nullable()->after('ultimo_acceso');
            // Empresa en la que trabaja ahora (se cambia desde la barra superior sin cerrar sesión)
            $table->foreignId('empresa_activa_id')->nullable()->after('rol')->constrained('empresas')->nullOnDelete();
        });

        // Permisos de cada usuario dentro de cada empresa
        Schema::table('empresa_user', function (Blueprint $table) {
            $table->json('permisos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresa_user', fn (Blueprint $table) => $table->dropColumn('permisos'));
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('empresa_activa_id');
            $table->dropColumn(['nombres', 'apellido_paterno', 'apellido_materno', 'fecha_nacimiento', 'calle', 'num_exterior', 'num_interior', 'codigo_postal', 'colonia', 'municipio', 'estado', 'usuario', 'debe_cambiar_password', 'ultimo_acceso_ip']);
        });
    }
};
