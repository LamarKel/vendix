<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\EmpresaResource\Pages\CreateEmpresa;
use App\Filament\Resources\EmpresaResource\Pages\ListEmpresas;
use App\Models\Empresa;
use App\Models\Localidad;
use App\Models\Role;
use App\Models\Sucursal;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Empresas → «Crear usuario admin»: el primer usuario de un cliente nuevo. */
class CrearUsuarioAdminEmpresaTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_super_admin_crea_el_administrador_de_una_empresa(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->artisan('erp:crear-empresa', ['--razon-social' => 'Restaurante Prueba', '--nombre-comercial' => 'Restaurante Prueba', '--perfil' => 'restaurante', '--rnc' => ''])->assertSuccessful();
        $empresa = Empresa::where('razon_social', 'Restaurante Prueba')->sole();
        $super = User::factory()->create(['es_super_admin' => true, 'empresa_id' => null, 'email' => 'yo@softplez.test']);
        $this->actingAs($super);
        // Abrir la pantalla de verdad: ahí es donde Filament engancha su filtro por la empresa abierta.
        $this->get("/admin/{$this->empresaDefault->slug}/empresas")->assertOk();
        Filament::setTenant($this->empresaDefault);

        $datos = ['name' => 'Dueño', 'email' => 'dueno@cliente.test', 'password' => 'claveLarga123'];
        $pantalla = Livewire::test(ListEmpresas::class);
        $pantalla->callTableAction('crearUsuarioAdmin', $empresa, [...$datos, 'email' => 'yo@softplez.test'])->assertHasTableActionErrors(['email']);
        Livewire::test(ListEmpresas::class)->callTableAction('crearUsuarioAdmin', $empresa, $datos)->assertHasNoTableActionErrors();

        $dueno = User::withoutGlobalScopes()->where('email', 'dueno@cliente.test')->sole();
        $this->assertSame($empresa->id, $dueno->empresa_id);
        Filament::setTenant($empresa);
        setPermissionsTeamId($empresa->id);
        $this->assertTrue($dueno->hasRole('Administrador'));
    }

    /** La caché de permisos se arma con una empresa abierta, pero tiene que servirles a todas. */
    public function test_el_dueno_ve_sus_modulos_aunque_la_cache_se_arme_en_otra_empresa(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->artisan('erp:crear-empresa', ['--razon-social' => 'Restaurante Prueba', '--nombre-comercial' => 'Restaurante Prueba', '--perfil' => 'restaurante', '--rnc' => ''])->assertSuccessful();
        $empresa = Empresa::where('razon_social', 'Restaurante Prueba')->sole();
        $this->actingAs(User::factory()->create(['es_super_admin' => true, 'empresa_id' => null]));
        $this->get("/admin/{$this->empresaDefault->slug}/empresas")->assertOk();
        Filament::setTenant($this->empresaDefault);
        Livewire::test(ListEmpresas::class)
            ->callTableAction('crearUsuarioAdmin', $empresa, ['name' => 'Dueño', 'email' => 'dueno@cliente.test', 'password' => 'claveLarga123'])
            ->assertHasNoTableActionErrors();
        Livewire::test(ListEmpresas::class)->assertTableColumnStateSet('users_count', 1, $empresa);

        // El súper administrador sigue en su empresa y la caché se arma ahí.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(PermissionRegistrar::class)->getPermissions();

        $dueno = User::withoutGlobalScopes()->where('email', 'dueno@cliente.test')->sole();
        Filament::setTenant($empresa);
        setPermissionsTeamId($empresa->id);
        $this->assertTrue($dueno->can('productos.ver'));
        $this->assertTrue($dueno->can('comandas.tomar'));
    }

    /** Creada con otra empresa abierta, todo lo suyo (sucursal, localidades, roles) queda en la nueva. */
    public function test_una_empresa_creada_desde_el_panel_queda_con_lo_suyo(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->actingAs(User::factory()->create(['es_super_admin' => true, 'empresa_id' => null]));
        $this->get("/admin/{$this->empresaDefault->slug}/empresas/create")->assertOk();
        Filament::setTenant($this->empresaDefault);
        $contar = fn (int $id): array => [
            Role::withoutGlobalScopes()->where('empresa_id', $id)->count(),
            Sucursal::withoutGlobalScopes()->where('empresa_id', $id)->count(),
            Localidad::withoutGlobalScopes()->where('empresa_id', $id)->count(),
        ];
        $antes = $contar($this->empresaDefault->id);

        Livewire::test(CreateEmpresa::class)
            ->fillForm(['razon_social' => 'Cliente Nuevo', 'nombre_comercial' => 'Cliente Nuevo', 'perfil' => 'restaurante'])
            ->call('create')->assertHasNoFormErrors();

        $nueva = Empresa::where('razon_social', 'Cliente Nuevo')->sole();
        $this->assertSame([5, 1, 3], $contar($nueva->id));
        $this->assertSame($antes, $contar($this->empresaDefault->id));
        $this->assertTrue(Filament::getTenant()->is($this->empresaDefault));
    }
}
