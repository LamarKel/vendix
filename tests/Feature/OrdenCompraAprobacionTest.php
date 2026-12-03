<?php

namespace Tests\Feature;

use App\Enums\EstadoOrdenCompra;
use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Enums\TipoProveedor;
use App\Filament\Resources\OrdenCompraResource\Pages\ViewOrdenCompra;
use App\Mail\OrdenCompraEnviada;
use App\Models\OrdenCompra;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\OrdenCompraService;
use App\Services\RolesEmpresaService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Quien no puede aprobar no manda la OC al proveedor; el aprobador la aprueba y la envía por correo. */
class OrdenCompraAprobacionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $comprador;

    private OrdenCompra $orden;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        setPermissionsTeamId($this->empresaDefault->id);

        $this->admin = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        app(RolesEmpresaService::class)->asignarAdministrador($this->admin, $this->empresaDefault);

        // Un almacenista al que le dieron permiso de crear OC, pero NO de aprobar.
        $rol = Role::where('empresa_id', $this->empresaDefault->id)->where('name', 'Almacenista')->first();
        $rol->givePermissionTo(['ordenes_compra.ver', 'ordenes_compra.crear']);
        $this->comprador = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $this->comprador->assignRole($rol);

        $prov = Proveedor::create(['empresa_id' => $this->empresaDefault->id, 'nombre' => 'Distribuidora Cibao', 'tipo' => TipoProveedor::FORMAL,
            'rnc' => '130000001', 'email' => 'ventas@cibao.test', 'activo' => true]);
        $p = Producto::create(['empresa_id' => $this->empresaDefault->id, 'codigo' => 'CEM', 'nombre' => 'Cemento', 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 400, 'precio' => 500, 'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => true, 'stock' => 0, 'activo' => true]);

        $this->orden = app(OrdenCompraService::class)->crear([
            'proveedor_id' => $prov->id, 'fecha' => now()->toDateString(),
            'lineas' => [['producto_id' => $p->id, 'cantidad_solicitada' => 50, 'precio_unitario' => 400]],
        ], $this->comprador->id, $this->empresaDefault);
    }

    public function test_sin_permiso_de_aprobar_solo_puede_enviarla_a_aprobacion(): void
    {
        $this->actingAs($this->comprador);

        Livewire::test(ViewOrdenCompra::class, ['record' => $this->orden->getKey()])
            ->assertActionVisible('solicitarAprobacion')
            ->assertActionHidden('aprobar')
            ->callAction('solicitarAprobacion');

        $this->assertSame(EstadoOrdenCompra::POR_APROBAR, $this->orden->fresh()->estado);
        $this->assertSame($this->comprador->id, $this->orden->fresh()->solicitada_por);

        $this->expectException(RuntimeException::class);
        app(OrdenCompraService::class)->aprobar($this->orden->fresh(), $this->comprador);
    }

    public function test_el_aprobador_la_aprueba_y_la_envia_por_correo_con_el_pdf(): void
    {
        Mail::fake();
        app(OrdenCompraService::class)->solicitarAprobacion($this->orden, $this->comprador);
        $this->actingAs($this->admin);

        Livewire::test(ViewOrdenCompra::class, ['record' => $this->orden->getKey()])
            ->assertActionVisible('aprobar')
            ->callAction('aprobar', ['enviar_correo' => true, 'para' => 'ventas@cibao.test', 'copia' => 'compras@ferre.test', 'mensaje' => ''])
            ->assertHasNoActionErrors();

        $o = $this->orden->fresh();
        $this->assertSame(EstadoOrdenCompra::ENVIADA, $o->estado);
        $this->assertSame($this->admin->id, $o->aprobado_por);
        $this->assertSame('ventas@cibao.test, compras@ferre.test', $o->enviada_a);

        Mail::assertSent(OrdenCompraEnviada::class, function (OrdenCompraEnviada $m) {
            return $m->hasTo('ventas@cibao.test') && $m->hasCc('compras@ferre.test')
                && count($m->attachments()) === 1;
        });
    }

    public function test_aprobar_sin_correo_no_manda_nada(): void
    {
        Mail::fake();
        $this->actingAs($this->admin);

        Livewire::test(ViewOrdenCompra::class, ['record' => $this->orden->getKey()])
            ->callAction('aprobar', ['enviar_correo' => false]);

        $this->assertSame(EstadoOrdenCompra::ENVIADA, $this->orden->fresh()->estado);
        Mail::assertNothingSent();
    }
}
