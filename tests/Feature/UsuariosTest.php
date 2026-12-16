<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\SysLog;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UsuariosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Las pruebas recrean la BD: solo se corren contra SQLite para no borrar la de MySQL
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Las pruebas requieren SQLite en memoria.');
        }
        $this->seed(DatabaseSeeder::class);
    }

    private function u(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    /** Datos mínimos de un usuario nuevo. */
    private function datos(array $extra = []): array
    {
        return [
            'nombres' => 'María José', 'apellido_paterno' => 'López', 'apellido_materno' => 'Ruiz', 'fecha_nacimiento' => '1995-05-10',
            'email' => 'maria@sifac.mx', 'rol' => 'capturista', 'empresas' => [Empresa::first()->id], ...$extra,
        ];
    }

    public function test_login_y_cuenta_inactiva(): void
    {
        $this->post('/login', ['usuario' => 'super.usuario', 'password' => 'mala123'])->assertSessionHasErrors('usuario');
        $this->post('/login', ['usuario' => 'ana.torres', 'password' => DatabaseSeeder::PASSWORD_DEMO])->assertSessionHasErrors('usuario');
        $this->assertGuest();

        // Con el correo ya no se entra: solo con el nombre de usuario
        $this->post('/login', ['usuario' => 'super@sifac.mx', 'password' => DatabaseSeeder::PASSWORD_DEMO])->assertSessionHasErrors('usuario');
        $this->assertGuest();
        $this->post('/login', ['usuario' => 'super.usuario', 'password' => DatabaseSeeder::PASSWORD_DEMO])->assertRedirect('/');
        $this->assertAuthenticated();
        $this->get('/')->assertOk();
    }

    public function test_capturista_no_entra_a_usuarios(): void
    {
        $this->actingAs($this->u('capturista@sifac.mx'))->get('/usuarios')->assertForbidden();
        $this->get('/')->assertOk();
    }

    public function test_super_crea_usuario_con_empresas(): void
    {
        $empresa = Empresa::first();
        $this->actingAs($this->u('super@sifac.mx'))->post('/usuarios', $this->datos([
            'nombres' => 'Nuevo', 'apellido_paterno' => 'Admin', 'email' => 'nuevo@sifac.mx', 'rol' => 'admin', 'empresas' => [$empresa->id], 'password' => 'Clave1234',
        ]))->assertSessionHasNoErrors();

        $nuevo = $this->u('nuevo@sifac.mx');
        $this->assertSame('admin', $nuevo->rol);
        $this->assertEquals([$empresa->id], $nuevo->empresas->pluck('id')->all());
        $this->assertDatabaseHas('sys_logs', ['tabla' => 'users', 'registro_id' => $nuevo->id, 'accion' => 'Alta de usuario']);
    }

    public function test_capturista_requiere_empresa(): void
    {
        $this->actingAs($this->u('super@sifac.mx'))->post('/usuarios', $this->datos(['empresas' => []]))->assertSessionHasErrors('empresas');
    }

    public function test_admin_solo_gestiona_capturistas(): void
    {
        $admin = $this->u('admin@sifac.mx');
        $this->actingAs($admin)->post('/usuarios', $this->datos(['rol' => 'admin']))->assertSessionHasErrors('rol');

        $super = $this->u('super@sifac.mx');
        $this->actingAs($admin)->withHeader('X-Inertia', 'true')->from('/usuarios')->delete("/usuarios/{$super->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($super);

        $cap = $this->u('capturista@sifac.mx');
        $this->actingAs($admin)->from('/usuarios')->put("/usuarios/{$cap->id}/estado")->assertSessionHas('success');
        $this->assertFalse($cap->fresh()->activo);
    }

    public function test_no_se_elimina_a_si_mismo_ni_al_ultimo_super(): void
    {
        $super = $this->u('super@sifac.mx');
        $this->actingAs($super)->withHeader('X-Inertia', 'true')->from('/usuarios')->delete("/usuarios/{$super->id}")->assertSessionHas('error');
        $this->actingAs($super)->from('/usuarios')->put("/usuarios/{$super->id}", $this->datos([
            'nombres' => 'Súper', 'apellido_paterno' => 'Usuario', 'email' => $super->email, 'usuario' => $super->usuario, 'rol' => 'admin',
        ]))->assertSessionHasErrors('rol');
        $this->assertSame('super', $super->fresh()->rol);
    }

    public function test_eliminacion_logica_y_sesion_cerrada(): void
    {
        $cap = $this->u('capturista@sifac.mx');
        $this->actingAs($this->u('super@sifac.mx'))->delete("/usuarios/{$cap->id}");
        $this->assertSoftDeleted($cap);

        $this->post('/logout');
        $this->post('/login', ['usuario' => 'jorge.salgado', 'password' => DatabaseSeeder::PASSWORD_DEMO])->assertSessionHasErrors('usuario');
    }

    public function test_cambio_de_contrasena_propia(): void
    {
        $cap = $this->u('capturista@sifac.mx');
        $this->actingAs($cap)->put('/cuenta/password', ['actual' => 'mala', 'password' => 'Nueva1234', 'password_confirmation' => 'Nueva1234'])->assertSessionHasErrors('actual');
        $this->actingAs($cap)->put('/cuenta/password', ['actual' => DatabaseSeeder::PASSWORD_DEMO, 'password' => 'Nueva1234', 'password_confirmation' => 'Nueva1234'])->assertSessionHasNoErrors();
    }

    public function test_usuario_unico_generado_y_login_con_usuario(): void
    {
        $this->assertSame('maria.lopez', User::generarUsuario('María José', 'López'));
        $this->assertSame('jorge.salgado2', User::generarUsuario('Jorge', 'Salgado Núñez'));

        // Sin usuario en el formulario: se genera a partir del nombre
        $this->actingAs($this->u('super@sifac.mx'))->post('/usuarios', $this->datos())->assertSessionHasNoErrors()->assertSessionHas('credenciales');
        $nueva = $this->u('maria@sifac.mx');
        $this->assertSame('maria.lopez', $nueva->usuario);
        $this->assertSame('María José López Ruiz', $nueva->name);
        // Usuario repetido
        $this->post('/usuarios', $this->datos(['email' => 'otra@sifac.mx', 'usuario' => 'maria.lopez']))->assertSessionHasErrors('usuario');

        $this->post('/logout');
        $this->post('/login', ['usuario' => 'jorge.salgado', 'password' => DatabaseSeeder::PASSWORD_DEMO])->assertRedirect('/');
        $this->assertAuthenticatedAs($this->u('capturista@sifac.mx'));
    }

    public function test_contrasena_temporal_obliga_a_cambiarla(): void
    {
        $this->actingAs($this->u('super@sifac.mx'))->post('/usuarios', $this->datos(['password' => 'Temporal123']));
        $nueva = $this->u('maria@sifac.mx');
        $this->assertTrue($nueva->debe_cambiar_password);

        $this->post('/logout');
        $this->post('/login', ['usuario' => 'maria.lopez', 'password' => 'Temporal123'])->assertRedirect('/cuenta/nueva-password');
        $this->get('/')->assertRedirect('/cuenta/nueva-password');
        $this->put('/cuenta/nueva-password', ['password' => 'Temporal123', 'password_confirmation' => 'Temporal123'])->assertSessionHasErrors('password');
        $this->put('/cuenta/nueva-password', ['password' => 'MiClave2026', 'password_confirmation' => 'MiClave2026'])->assertRedirect('/');
        $this->assertFalse($nueva->fresh()->debe_cambiar_password);
        $this->get('/')->assertOk();
    }

    public function test_restablecer_contrasena(): void
    {
        $cap = $this->u('capturista@sifac.mx');
        $this->actingAs($this->u('admin@sifac.mx'))->from('/usuarios')->put("/usuarios/{$cap->id}/password")->assertSessionHas('credenciales');
        $temporal = session('credenciales')['password'];
        $this->assertMatchesRegularExpression('/^(?=.*[A-Z])(?=.*[a-z])(?=.*\d).{12}$/', $temporal);
        $this->assertTrue($cap->fresh()->debe_cambiar_password);
        $this->assertDatabaseHas('sys_logs', ['registro_id' => $cap->id, 'accion' => 'Restablecimiento de contraseña']);

        $this->post('/logout');
        $this->post('/login', ['usuario' => 'jorge.salgado', 'password' => DatabaseSeeder::PASSWORD_DEMO])->assertSessionHasErrors('usuario');
        $this->post('/login', ['usuario' => 'jorge.salgado', 'password' => $temporal])->assertRedirect('/cuenta/nueva-password');
    }

    public function test_permisos_distintos_por_empresa(): void
    {
        [$a, $b] = Empresa::orderBy('id')->take(2)->get()->all();
        $this->actingAs($this->u('super@sifac.mx'))->post('/usuarios', $this->datos([
            // «cancelar» no lo admite el capturista: se descarta
            'empresas' => [['id' => $a->id, 'permisos' => ['facturar', 'notas', 'cancelar']], ['id' => $b->id, 'permisos' => ['notas']]],
        ]))->assertSessionHasNoErrors();

        $u = $this->u('maria@sifac.mx');
        $this->assertSame(['facturar', 'notas'], $u->permisosEn($a));
        $this->assertSame(['notas'], $u->permisosEn($b));
        $this->assertFalse($u->puedeEn($b, 'facturar'));

        // Cada empresa necesita al menos un permiso
        $this->post('/usuarios', $this->datos(['email' => 'x@sifac.mx', 'usuario' => 'x.y', 'empresas' => [['id' => $a->id, 'permisos' => []]]]))->assertSessionHasErrors('empresas.0.permisos');

        // Al editar, la bitácora registra el cambio de permisos
        $this->put("/usuarios/{$u->id}", $this->datos(['usuario' => $u->usuario, 'empresas' => [['id' => $a->id, 'permisos' => ['facturar']]]]))->assertSessionHasNoErrors();
        $log = SysLog::where('registro_id', $u->id)->where('accion', 'Modificación')->latest('id')->first();
        $this->assertStringContainsString('Quitó', $log->detalle);
        $this->assertStringContainsString('Permisos en', $log->detalle);
    }

    public function test_admin_solo_asigna_sus_empresas(): void
    {
        $admin = $this->u('admin@sifac.mx');
        $ajena = Empresa::create(['rfc' => 'AAA010101AAA', 'razon_social' => 'AJENA', 'nombre_corto' => 'Ajena']);
        $this->actingAs($admin)->post('/usuarios', $this->datos(['empresas' => [$ajena->id]]))->assertSessionHasErrors('empresas.0.id');
    }

    public function test_cambiar_de_empresa_sin_cerrar_sesion(): void
    {
        $admin = $this->u('admin@sifac.mx');
        [$a, $b] = $admin->empresas->all();
        $this->actingAs($admin)->from('/')->put('/cuenta/empresa', ['empresa_id' => $b->id])->assertSessionHas('success');
        $this->assertSame($b->id, $admin->fresh()->empresa_activa_id);
        $this->assertAuthenticatedAs($admin);

        // No puede elegir una empresa que no tiene asignada
        $cap = $this->u('capturista@sifac.mx');
        $otra = Empresa::whereNotIn('id', $cap->empresas->pluck('id'))->first();
        $this->actingAs($cap)->withHeader('X-Inertia', 'true')->from('/')->put('/cuenta/empresa', ['empresa_id' => $otra->id])->assertSessionHas('error');
    }

    public function test_editar_mis_datos(): void
    {
        $cap = $this->u('capturista@sifac.mx');
        $this->actingAs($cap)->put('/cuenta/datos', [
            'nombres' => 'Jorge Luis', 'apellido_paterno' => 'Salgado', 'apellido_materno' => 'Pérez', 'fecha_nacimiento' => '1996-11-05',
            'email' => 'capturista@sifac.mx', 'codigo_postal' => '62000', 'estado' => 'Morelos', 'telefono' => '7770001122',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Jorge Luis Salgado Pérez', $cap->fresh()->name);
        $this->actingAs($cap)->put('/cuenta/datos', ['nombres' => 'X', 'apellido_paterno' => 'Y', 'fecha_nacimiento' => '2020-01-01', 'email' => 'capturista@sifac.mx', 'estado' => 'Narnia'])
            ->assertSessionHasErrors(['fecha_nacimiento', 'estado']);
    }
}
