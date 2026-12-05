<?php

namespace Tests\Feature;

use App\Enums\EstadoEntrega;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Filament\Pages\Delivery;
use App\Filament\Pages\PuntoDeVenta;
use App\Models\Empresa;
use App\Models\EntregaDelivery;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\TurnoDelivery;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\DeliveryService;
use App\Services\RolesEmpresaService;
use App\Services\VentaService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $cajera;

    private User $motorista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        setPermissionsTeamId($this->empresaDefault->id);

        $this->admin = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        app(RolesEmpresaService::class)->asignarAdministrador($this->admin, $this->empresaDefault);

        $this->cajera = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $this->cajera->assignRole('Vendedor');

        $this->motorista = User::factory()->create(['empresa_id' => $this->empresaDefault->id, 'es_motorista' => true, 'name' => 'Juan Motor']);

        foreach ([[TipoComprobante::FACTURA_CONSUMO, 'E32'], [TipoComprobante::NOTA_CREDITO, 'E34']] as [$tipo, $prefijo]) {
            SecuenciaNcf::firstOrCreate(['empresa_id' => $this->empresaDefault->id, 'tipo_comprobante' => $tipo], [
                'prefijo' => $prefijo, 'secuencia_desde' => 1, 'secuencia_actual' => 1, 'secuencia_hasta' => 1000,
                'vencimiento' => now()->addYear(), 'activa' => true,
            ]);
        }
    }

    private function producto(): Producto
    {
        return Producto::create(['codigo' => 'DL-'.uniqid(), 'nombre' => 'Arroz', 'tipo' => TipoProducto::PRODUCTO, 'costo' => 50, 'precio' => 100,
            'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => false, 'stock' => 0, 'activo' => true]);
    }

    /** Venta de 118.00 (100 + ITBIS) ligada al turno; el cliente paga con $pagaCon. */
    private function ventaDelivery(TurnoDelivery $turno, int $arqueoId, bool $cobraMotorista, string $pagaCon = '118.00'): Venta
    {
        $venta = app(VentaService::class)->registrar([
            'user_id' => $this->admin->id, 'forma_pago' => FormaPago::EFECTIVO, 'arqueo_caja_id' => $arqueoId,
            'monto_efectivo' => $pagaCon, 'vuelto' => bcsub($pagaCon, '118.00', 2) > 0 ? bcsub($pagaCon, '118.00', 2) : null,
            'lineas' => [['producto_id' => $this->producto()->id, 'cantidad' => 1]],
        ], $this->empresaDefault);

        app(DeliveryService::class)->asignar($this->empresaDefault, $venta, [
            'turno_id' => $turno->id, 'direccion' => 'C/ Duarte #5, Los Jardines', 'cobra_motorista' => $cobraMotorista,
        ]);

        return $venta;
    }

    public function test_flujo_completo_fondo_sale_de_la_caja_y_el_cuadre_entra(): void
    {
        $cajaSvc = app(ArqueoCajaService::class);
        $dl = app(DeliveryService::class);
        $arqueo = $cajaSvc->abrir('2000', $this->admin->id, $this->empresaDefault);

        $turno = $dl->abrirTurno($this->empresaDefault, $arqueo, $this->admin, $this->motorista->id, '1000');
        $this->assertEquals('1000.00', $cajaSvc->resumen($arqueo)['efectivo_esperado']); // 2000 − 1000 de fondo

        // Cobra él: paga con 500 → lleva 382 de vuelto. Otra pagada en caja.
        $v1 = $this->ventaDelivery($turno, $arqueo->id, true, '500.00');
        $this->ventaDelivery($turno, $arqueo->id, false);

        // La caja solo suma la que se pagó en caja (118); la del motorista no está en la gaveta.
        $r = $cajaSvc->resumen($arqueo);
        $this->assertEquals('1118.00', $r['efectivo_esperado']);
        $this->assertEquals('118.00', $r['efectivo_en_delivery']);

        foreach (EntregaDelivery::where('turno_delivery_id', $turno->id)->pluck('id') as $id) {
            $dl->cambiarEstado($this->empresaDefault, $id, EstadoEntrega::ENTREGADO, $this->admin);
        }

        $res = $dl->resumen($turno->fresh());
        $this->assertEquals('118.00', $res['efectivo_cobrado']); // 500 recibido − 382 de vuelto
        $this->assertEquals('1118.00', $res['esperado']);         // fondo + cobrado

        // Trae 20 menos: faltante.
        $cerrado = $dl->cerrarTurno($this->empresaDefault, $turno->id, $arqueo, $this->admin, '1098');
        $this->assertSame('cerrado', $cerrado->estado);
        $this->assertEquals(-20, (float) $cerrado->diferencia);
        $this->assertEquals('2216.00', $cajaSvc->resumen($arqueo)['efectivo_esperado']); // 1118 + 1098
        $this->assertNotNull($v1->fresh());
    }

    public function test_no_cierra_con_entregas_pendientes_y_devuelto_anula_la_venta(): void
    {
        $dl = app(DeliveryService::class);
        $arqueo = app(ArqueoCajaService::class)->abrir('2000', $this->admin->id, $this->empresaDefault);
        $turno = $dl->abrirTurno($this->empresaDefault, $arqueo, $this->admin, $this->motorista->id, '500');
        $venta = $this->ventaDelivery($turno, $arqueo->id, true);

        try {
            $dl->cerrarTurno($this->empresaDefault, $turno->id, $arqueo, $this->admin, '500');
            $this->fail('Debió rechazar el cierre con entregas pendientes.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('sin terminar', $e->getMessage());
        }

        $entrega = EntregaDelivery::where('venta_id', $venta->id)->first();
        $dl->cambiarEstado($this->empresaDefault, $entrega->id, EstadoEntrega::DEVUELTO, $this->admin);
        $this->assertSame(EstadoVenta::ANULADA, $venta->fresh()->estado);
        $this->assertEquals('500.00', $dl->resumen($turno->fresh())['esperado']); // solo el fondo

        $cerrado = $dl->cerrarTurno($this->empresaDefault, $turno->id, $arqueo, $this->admin, '500');
        $this->assertEquals(0, (float) $cerrado->diferencia);
    }

    public function test_reglas_al_abrir(): void
    {
        $dl = app(DeliveryService::class);
        $arqueo = app(ArqueoCajaService::class)->abrir('300', $this->admin->id, $this->empresaDefault);

        $rechaza = function (User $quien, int $motoristaId, string $fondo, string $patron) use ($dl, $arqueo) {
            try {
                $dl->abrirTurno($this->empresaDefault, $arqueo, $quien, $motoristaId, $fondo);
                $this->fail("Debió rechazar: {$patron}");
            } catch (RuntimeException $e) {
                $this->assertMatchesRegularExpression($patron, $e->getMessage());
            }
        };

        $rechaza($this->admin, $this->motorista->id, '1000', '/suficiente efectivo/');
        $noMotorista = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $rechaza($this->admin, $noMotorista->id, '100', '/motorista/');
        $rechaza($this->cajera, $this->motorista->id, '100', '/permiso/');

        $dl->abrirTurno($this->empresaDefault, $arqueo, $this->admin, $this->motorista->id, '100');
        $rechaza($this->admin, $this->motorista->id, '100', '/ya tiene/');
    }

    public function test_pos_factura_delivery_con_cargo_de_envio_y_lo_asigna(): void
    {
        $arqueo = app(ArqueoCajaService::class)->abrir('2000', $this->admin->id, $this->empresaDefault);
        $turno = app(DeliveryService::class)->abrirTurno($this->empresaDefault, $arqueo, $this->admin, $this->motorista->id, '0');
        $producto = $this->producto();

        $c = Livewire::actingAs($this->admin)->test(PuntoDeVenta::class)
            ->call('agregarProducto', $producto->id)
            ->set('esDelivery', true)
            ->assertSet('deliveryTurnoId', (string) $turno->id); // un solo motorista: se elige solo

        $envio = Producto::where('empresa_id', $this->empresaDefault->id)->where('codigo', DeliveryService::CODIGO_ENVIO)->first();
        $this->assertNotNull($envio);
        $this->assertTrue(collect($c->get('carrito'))->contains(fn ($l) => (int) $l['producto_id'] === $envio->id));

        // Sin dirección no cobra.
        $c->set('tipoComprobante', TipoComprobante::FACTURA_CONSUMO->value)
            ->set('formaPago', 'efectivo')->set('montoEfectivo', '500')->call('cobrar');
        $this->assertSame(0, EntregaDelivery::count());

        $c->set('deliveryDireccion', 'Pekín, al lado del colmado')->set('deliveryTelefono', '8095551234')->call('cobrar');

        $entrega = EntregaDelivery::with('venta.detalles')->first();
        $this->assertNotNull($entrega, 'La venta debió quedar asignada al motorista.');
        $this->assertSame($turno->id, $entrega->turno_delivery_id);
        $this->assertTrue($entrega->cobra_motorista);
        $this->assertSame('8095551234', $entrega->telefono);
        $this->assertTrue($entrega->venta->detalles->contains('producto_id', $envio->id));
        $c->assertSet('esDelivery', false);
    }

    public function test_la_cajera_en_caja_puede_mandar_una_venta_a_delivery(): void
    {
        $arqueoAdmin = app(ArqueoCajaService::class)->abrir('2000', $this->admin->id, $this->empresaDefault);
        $turno = app(DeliveryService::class)->abrirTurno($this->empresaDefault, $arqueoAdmin, $this->admin, $this->motorista->id, '0');
        app(ArqueoCajaService::class)->abrir('1000', $this->cajera->id, $this->empresaDefault);

        Livewire::actingAs($this->cajera)->test(\App\Filament\Pages\Caja::class)
            ->assertSee('Delivery')
            ->call('agregarProducto', $this->producto()->id)
            ->set('esDelivery', true)
            ->set('deliveryDireccion', 'Los Jardines, casa 4')
            ->set('tipoComprobante', TipoComprobante::FACTURA_CONSUMO->value)
            ->set('formaPago', 'efectivo')->set('montoEfectivo', '500')
            ->call('cobrar');

        $this->assertSame($turno->id, EntregaDelivery::first()?->turno_delivery_id);
    }

    public function test_elegir_entrega_agrega_y_quita_el_cargo_de_envio(): void
    {
        $arqueo = app(ArqueoCajaService::class)->abrir('2000', $this->admin->id, $this->empresaDefault);
        app(DeliveryService::class)->abrirTurno($this->empresaDefault, $arqueo, $this->admin, $this->motorista->id, '0');

        $c = Livewire::actingAs($this->admin)->test(PuntoDeVenta::class)
            ->call('agregarProducto', $this->producto()->id)
            ->call('elegirEntrega', 'delivery')
            ->assertSet('esDelivery', true);
        $this->assertCount(2, $c->get('carrito'));

        $c->call('elegirEntrega', 'ahora')->assertSet('esDelivery', false);
        $this->assertCount(1, $c->get('carrito'));
    }

    public function test_con_rendir_cada_entrega_el_motorista_entrega_el_dinero_al_volver(): void
    {
        $this->empresaDefault->config()->update(['delivery_rendir_cada_entrega' => true]);
        $this->empresaDefault->refresh();
        $servicio = app(DeliveryService::class);

        $arqueo = app(ArqueoCajaService::class)->abrir('2000', $this->admin->id, $this->empresaDefault);
        $turno = $servicio->abrirTurno($this->empresaDefault, $arqueo, $this->admin, $this->motorista->id, '500');

        // Paga con 200 una venta de 118: el motorista lleva 82 de vuelto y debe traer 118.
        $venta = $this->ventaDelivery($turno, $arqueo->id, true, '200.00');
        $entrega = EntregaDelivery::where('venta_id', $venta->id)->first();
        $servicio->cambiarEstado($this->empresaDefault, $entrega->id, EstadoEntrega::ENTREGADO, $this->admin);

        $this->assertSame('118.00', $servicio->efectivoSinRendir($turno->fresh()));

        // Mientras deba, no se le asigna otro delivery.
        try {
            $this->ventaDelivery($turno, $arqueo->id, true);
            $this->fail('Debió negarse a asignar otro delivery.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('debe RD$ 118.00', $e->getMessage());
        }

        $antes = app(ArqueoCajaService::class)->resumen($arqueo->fresh())['efectivo_esperado'];
        $rendida = $servicio->rendirEntrega($this->empresaDefault, $entrega->id, $arqueo->fresh(), $this->admin, '110');
        $this->assertSame('-8.00', (string) $rendida->rendido_diferencia);
        $this->assertSame(bcadd($antes, '110', 2), app(ArqueoCajaService::class)->resumen($arqueo->fresh())['efectivo_esperado']);

        // Al cuadrar ya no se le pide lo rendido: solo el fondo.
        $r = $servicio->resumen($turno->fresh());
        $this->assertSame('500.00', $r['esperado']);
        $this->assertSame('110.00', $r['rendido']);

        // No se rinde dos veces, y ya puede salir otra vez.
        $this->expectException(RuntimeException::class);
        $servicio->rendirEntrega($this->empresaDefault, $entrega->id, $arqueo->fresh(), $this->admin, '118');
    }

    public function test_la_pantalla_delivery_solo_muestra_turnos_de_mi_empresa(): void
    {
        $otra = Empresa::factory()->create();
        $motoOtra = User::factory()->create(['empresa_id' => $otra->id, 'es_motorista' => true, 'name' => 'Pedro Ajeno']);
        TurnoDelivery::create(['empresa_id' => $otra->id, 'motorista_id' => $motoOtra->id, 'abierto_por' => $motoOtra->id,
            'fondo' => 0, 'estado' => 'abierto', 'abierto_en' => now()]);

        $arqueo = app(ArqueoCajaService::class)->abrir('2000', $this->admin->id, $this->empresaDefault);
        app(DeliveryService::class)->abrirTurno($this->empresaDefault, $arqueo, $this->admin, $this->motorista->id, '0');

        Livewire::actingAs($this->admin)->test(Delivery::class)
            ->assertSee('Juan Motor')
            ->assertDontSee('Pedro Ajeno');

        // Ni cambiar el estado de una entrega ajena.
        $this->expectException(RuntimeException::class);
        app(DeliveryService::class)->cambiarEstado($otra, 999999, EstadoEntrega::ENTREGADO, $this->admin);
    }
}
