<?php

namespace Tests\Feature;

use App\Enums\EstadoDespacho;
use App\Enums\FormaPago;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Exceptions\VentaInvalidaException;
use App\Filament\Pages\Despachos;
use App\Filament\Pages\PuntoDeVenta;
use App\Models\Despacho;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\DespachoService;
use App\Services\RolesEmpresaService;
use App\Services\VentaService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DespachoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        setPermissionsTeamId($this->empresaDefault->id);

        $this->admin = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        app(RolesEmpresaService::class)->asignarAdministrador($this->admin, $this->empresaDefault);
        $this->vendedor = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $this->vendedor->assignRole('Vendedor');

        foreach ([[TipoComprobante::FACTURA_CONSUMO, 'E32'], [TipoComprobante::NOTA_CREDITO, 'E34']] as [$tipo, $prefijo]) {
            SecuenciaNcf::firstOrCreate(['empresa_id' => $this->empresaDefault->id, 'tipo_comprobante' => $tipo], [
                'prefijo' => $prefijo, 'secuencia_desde' => 1, 'secuencia_actual' => 1, 'secuencia_hasta' => 1000,
                'vencimiento' => now()->addYear(), 'activa' => true,
            ]);
        }
    }

    private function producto(string $nombre, TipoProducto $tipo = TipoProducto::PRODUCTO): Producto
    {
        return Producto::create(['codigo' => 'DS-'.uniqid(), 'nombre' => $nombre, 'tipo' => $tipo, 'costo' => 10, 'precio' => 30,
            'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => false, 'stock' => 0, 'activo' => true]);
    }

    /** Factura de 500 blocks + 10 fundas de cemento + un flete (servicio), en despacho. */
    private function ventaEnDespacho(): Venta
    {
        $venta = app(VentaService::class)->registrar([
            'user_id' => $this->admin->id, 'forma_pago' => FormaPago::EFECTIVO,
            'lineas' => [
                ['producto_id' => $this->producto('Block 6"')->id, 'cantidad' => 500],
                ['producto_id' => $this->producto('Cemento gris')->id, 'cantidad' => 10],
                ['producto_id' => $this->producto('Flete', TipoProducto::SERVICIO)->id, 'cantidad' => 1],
            ],
        ], $this->empresaDefault);
        $venta->update(['estado_despacho' => EstadoDespacho::PENDIENTE]);

        return $venta;
    }

    public function test_entregas_por_partes_hasta_completar(): void
    {
        $svc = app(DespachoService::class);
        $venta = $this->ventaEnDespacho();
        $lineas = $svc->lineas($venta);
        $this->assertCount(2, $lineas); // el flete (servicio) no se despacha
        [$block, $cemento] = [$lineas[0]['detalle_id'], $lineas[1]['detalle_id']];

        $d1 = $svc->despachar($this->empresaDefault, $venta->id, [$block => '200', $cemento => '10'], ['recibe' => 'Pedro'], $this->admin);
        $this->assertSame('CD-000001', $d1->numero());
        $this->assertSame(EstadoDespacho::PARCIAL, $venta->fresh()->estado_despacho);
        $this->assertEquals('300.000', $svc->lineas($venta)[0]['pendiente']);

        // No sale más de lo que queda.
        try {
            $svc->despachar($this->empresaDefault, $venta->id, [$block => '301'], [], $this->admin);
            $this->fail('Debió rechazar más de lo pendiente.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('solo quedan 300', $e->getMessage());
        }

        $d2 = $svc->despachar($this->empresaDefault, $venta->id, [$block => '300'], ['tipo' => 'envio', 'direccion' => 'Gurabo, C/ 3', 'chofer' => 'Luis'], $this->admin);
        $this->assertSame('CD-000002', $d2->numero());
        $this->assertSame(EstadoDespacho::COMPLETO, $venta->fresh()->estado_despacho);

        try {
            $svc->despachar($this->empresaDefault, $venta->id, [$block => '1'], [], $this->admin);
            $this->fail('Debió rechazar: ya está completa.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('completa', $e->getMessage());
        }
    }

    public function test_reglas(): void
    {
        $svc = app(DespachoService::class);
        $venta = $this->ventaEnDespacho();
        $block = $svc->lineas($venta)[0]['detalle_id'];

        $rechaza = function (callable $f, string $patron) {
            try {
                $f();
                $this->fail("Debió rechazar: {$patron}");
            } catch (RuntimeException $e) {
                $this->assertMatchesRegularExpression($patron, $e->getMessage());
            }
        };

        $rechaza(fn () => $svc->despachar($this->empresaDefault, $venta->id, [$block => '1'], [], $this->vendedor), '/permiso/');
        $rechaza(fn () => $svc->despachar($this->empresaDefault, $venta->id, [], [], $this->admin), '/al menos una/');
        $rechaza(fn () => $svc->despachar($this->empresaDefault, $venta->id, [$block => '1'], ['tipo' => 'envio'], $this->admin), '/dirección/');
        $rechaza(fn () => $svc->despachar($this->empresaDefault, $venta->id, [999999 => '1'], [], $this->admin), '/no pertenece/');

        // Otra empresa no puede despachar mi factura.
        $otra = Empresa::factory()->create();
        $rechaza(fn () => $svc->despachar($otra, $venta->id, [$block => '1'], [], $this->admin), '/no está en despacho/');

        // Con mercancía ya despachada, la factura no se anula (se hace devolución).
        $svc->despachar($this->empresaDefault, $venta->id, [$block => '5'], [], $this->admin);
        $this->expectException(VentaInvalidaException::class);
        app(VentaService::class)->anular($venta, 'Cliente se arrepintió', $this->admin->id);
    }

    public function test_pos_marca_se_despacha_despues_y_el_conduce_se_imprime_solo_en_su_empresa(): void
    {
        app(ArqueoCajaService::class)->abrir('1000', $this->admin->id, $this->empresaDefault);
        $p = $this->producto('Varilla 3/8');

        Livewire::actingAs($this->admin)->test(PuntoDeVenta::class)
            ->call('agregarProducto', $p->id)
            ->set('despachoPosterior', true)
            ->set('tipoComprobante', TipoComprobante::FACTURA_CONSUMO->value)
            ->set('formaPago', 'efectivo')->set('montoEfectivo', '1000')
            ->call('cobrar')
            ->assertSet('despachoPosterior', false);

        $venta = Venta::latest('id')->first();
        $this->assertSame(EstadoDespacho::PENDIENTE, $venta->estado_despacho);

        $c = Livewire::actingAs($this->admin)->test(Despachos::class)
            ->assertSee($venta->ncf)
            ->call('seleccionar', $venta->id)
            ->call('todoLoPendiente')
            ->call('despachar')
            ->assertDispatched('abrir-conduce');

        $despacho = Despacho::first();
        $this->assertSame(EstadoDespacho::COMPLETO, $venta->fresh()->estado_despacho);

        $this->actingAs($this->admin)->get(route('despachos.pdf', $despacho))->assertOk();

        $ajeno = User::factory()->create(['empresa_id' => Empresa::factory()->create()->id]);
        $this->actingAs($ajeno)->get(route('despachos.pdf', $despacho))->assertForbidden();
    }

    public function test_mandar_a_despacho_una_factura_ya_hecha(): void
    {
        $venta = app(VentaService::class)->registrar([
            'user_id' => $this->admin->id, 'forma_pago' => FormaPago::EFECTIVO,
            'lineas' => [['producto_id' => $this->producto('Arena')->id, 'cantidad' => 3]],
        ], $this->empresaDefault);

        Livewire::actingAs($this->admin)->test(Despachos::class)
            ->set('ncfParaDespacho', (string) $venta->ncf)
            ->call('mandarADespacho')
            ->assertSet('ventaId', $venta->id);

        $this->assertSame(EstadoDespacho::PENDIENTE, $venta->fresh()->estado_despacho);
    }
}
