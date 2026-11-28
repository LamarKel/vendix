<?php

namespace Tests\Feature;

use App\Models\Role;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SincronizarPermisosTest extends TestCase
{
    use RefreshDatabase;

    public function test_crea_permisos_nuevos_para_el_admin_sin_tocar_otros_roles(): void
    {
        $this->seed(RolePermissionSeeder::class);
        setPermissionsTeamId($this->empresaDefault->id);
        $vendedor = Role::where('empresa_id', $this->empresaDefault->id)->where('name', 'Vendedor')->first();
        $vendedor->syncPermissions(['pos.acceder']);              // ajustado por el cliente
        Permission::where('name', 'productos.crear')->delete();    // simula un permiso nuevo

        $this->artisan('erp:sincronizar-permisos')->assertSuccessful();

        setPermissionsTeamId($this->empresaDefault->id);
        $admin = Role::where('empresa_id', $this->empresaDefault->id)->where('name', 'Administrador')->first();
        $this->assertTrue($admin->fresh()->hasPermissionTo('productos.crear'));
        $this->assertSame(['pos.acceder'], $vendedor->fresh()->permissions->pluck('name')->all());
    }
}
