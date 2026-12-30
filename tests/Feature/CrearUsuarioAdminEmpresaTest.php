<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\EmpresaResource\Pages\ListEmpresas;
use App\Models\Empresa;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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
        Filament::setTenant($this->empresaDefault);

        $datos = ['name' => 'Dueño', 'email' => 'dueno@cliente.test', 'password' => 'claveLarga123'];
        $pantalla = Livewire::test(ListEmpresas::class);
        $pantalla->callTableAction('crearUsuarioAdmin', $empresa, [...$datos, 'email' => 'yo@softplez.test'])->assertHasTableActionErrors(['email']);
        Livewire::test(ListEmpresas::class)->callTableAction('crearUsuarioAdmin', $empresa, $datos)->assertHasNoTableActionErrors();

        $dueno = User::where('email', 'dueno@cliente.test')->sole();
        $this->assertSame($empresa->id, $dueno->empresa_id);
        setPermissionsTeamId($empresa->id);
        $this->assertTrue($dueno->fresh()->hasRole('Administrador'));
    }
}
