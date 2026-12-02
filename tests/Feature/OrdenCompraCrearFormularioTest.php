<?php
namespace Tests\Feature;
use App\Filament\Resources\OrdenCompraResource\Pages\CreateOrdenCompra;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Database\Seeders\FerreteriaDemoSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;
/** Regresión: guardar una OC desde el formulario fallaba por el select "Crear desde OC anterior". */
class OrdenCompraCrearFormularioTest extends TestCase
{
    use RefreshDatabase;
    public function test_crear_orden_de_compra_desde_el_formulario(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FerreteriaDemoSeeder::class);
        $e = Empresa::where('slug', 'demo-ferreteria')->first();
        $u = User::where('email', 'admin@ferreteria.test')->first();
        setPermissionsTeamId($e->id);
        $this->actingAs($u); Filament::setTenant($e);
        $prov = Proveedor::where('empresa_id', $e->id)->first() ?? Proveedor::create(['empresa_id' => $e->id, 'rnc' => '101000001', 'nombre' => 'Prov Prueba', 'activo' => true]);
        $p = Producto::where('empresa_id', $e->id)->first();
        $c = Livewire::actingAs($u)->test(CreateOrdenCompra::class)
            ->fillForm(['proveedor_id' => $prov?->id, 'fecha' => now()->toDateString(),
                'lineas' => [['producto_id' => $p->id, 'cantidad_solicitada' => 5, 'precio_unitario' => 100]]])
            ->call('create');
        $c->assertHasNoFormErrors();
        $this->assertSame(1, \App\Models\OrdenCompra::where('empresa_id', $e->id)->count());
    }
}
