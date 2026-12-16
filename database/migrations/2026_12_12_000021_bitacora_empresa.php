<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Bitácora por empresa: cada movimiento guarda la empresa en la que ocurrió (para que el administrador vea solo las suyas). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sys_logs', function (Blueprint $table) {
            $table->foreignId('empresa_id')->nullable()->after('modulo')->constrained()->nullOnDelete();
            $table->index(['empresa_id', 'created_at']);
            $table->index('created_at');
        });

        // Movimientos anteriores: la empresa del registro afectado, o la empresa misma
        DB::table('sys_logs')->where('tabla', 'empresas')->update(['empresa_id' => DB::raw('registro_id')]);
        foreach (DB::table('sys_logs')->whereNull('empresa_id')->distinct()->pluck('tabla') as $tabla) {
            if ($tabla === 'empresas' || ! Schema::hasTable($tabla) || ! Schema::hasColumn($tabla, 'empresa_id')) {
                continue;
            }
            foreach (DB::table('sys_logs')->where('tabla', $tabla)->whereNull('empresa_id')->distinct()->pluck('registro_id')->filter()->chunk(500) as $ids) {
                foreach (DB::table($tabla)->whereIn('id', $ids)->pluck('empresa_id', 'id') as $id => $empresa) {
                    DB::table('sys_logs')->where('tabla', $tabla)->where('registro_id', $id)->whereNull('empresa_id')->update(['empresa_id' => $empresa]);
                }
            }
        }
        // Sesiones y demás movimientos de usuarios: la empresa de trabajo actual de quien lo hizo
        foreach (DB::table('users')->whereNotNull('empresa_activa_id')->pluck('empresa_activa_id', 'id') as $u => $empresa) {
            DB::table('sys_logs')->whereNull('empresa_id')->where('usuario_id', $u)->update(['empresa_id' => $empresa]);
        }
    }

    public function down(): void
    {
        Schema::table('sys_logs', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'created_at']);
            $table->dropIndex(['created_at']);
            $table->dropConstrainedForeignId('empresa_id');
        });
    }
};
