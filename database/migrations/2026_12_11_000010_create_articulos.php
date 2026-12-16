<?php

use App\Support\CatalogosSat;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catálogos del SAT para el CFDI 4.0: c_ClaveProdServ y c_ClaveUnidad.
        // Se precargan las claves de uso común; el catálogo completo se carga con: php artisan sat:catalogos catCFDI.xls
        Schema::create('sat_productos', function (Blueprint $table) {
            $table->char('clave', 8)->primary();
            $table->string('descripcion', 255);
            $table->string('similares', 500)->nullable();
        });
        Schema::create('sat_unidades', function (Blueprint $table) {
            $table->string('clave', 3)->primary();
            $table->string('nombre', 150);
            $table->string('simbolo', 30)->nullable();
        });
        DB::table('sat_productos')->insert(collect(CatalogosSat::PRODUCTOS)->map(fn ($d, $c) => ['clave' => (string) $c, 'descripcion' => $d, 'similares' => null])->values()->all());
        DB::table('sat_unidades')->insert(collect(CatalogosSat::UNIDADES)->map(fn ($u, $c) => ['clave' => $c, 'nombre' => $u[0], 'simbolo' => $u[1]])->values()->all());

        // Catálogo de artículos (productos y servicios) de cada empresa
        Schema::create('articulos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('giro_id')->nullable()->constrained('giros')->nullOnDelete();
            $table->string('codigo', 40);
            $table->string('descripcion', 500);
            $table->enum('tipo', ['producto', 'servicio'])->default('producto');
            $table->char('clave_prod_serv', 8);
            $table->string('clave_unidad', 3);
            $table->string('unidad', 40)->nullable();
            $table->decimal('precio', 16, 4)->default(0); // precio unitario sin impuestos
            $table->char('objeto_imp', 2)->default('02');
            $table->string('iva', 6)->default('0.16'); // 0.16, 0.08, 0.00 o exento
            $table->boolean('activo')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['empresa_id', 'codigo']);
        });

        // De qué artículo salió cada concepto de una nota de venta (opcional)
        Schema::table('conceptos_nota', function (Blueprint $table) {
            $table->foreignId('articulo_id')->nullable()->after('nota_venta_id')->constrained('articulos')->nullOnDelete();
        });

        // Quien ya hace notas o facturas en una empresa también usa su catálogo de artículos
        foreach (DB::table('empresa_user')->whereNotNull('permisos')->get() as $p) {
            $permisos = json_decode($p->permisos, true) ?: [];
            if (array_intersect(['notas', 'facturar'], $permisos) && ! in_array('articulos', $permisos, true)) {
                $permisos[] = 'articulos';
                DB::table('empresa_user')->where('empresa_id', $p->empresa_id)->where('user_id', $p->user_id)->update(['permisos' => json_encode(array_values($permisos))]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('conceptos_nota', function (Blueprint $table) {
            $table->dropConstrainedForeignId('articulo_id');
        });
        Schema::dropIfExists('articulos');
        Schema::dropIfExists('sat_unidades');
        Schema::dropIfExists('sat_productos');
    }
};
