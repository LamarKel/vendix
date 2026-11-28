<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EstadoCotizacion;
use App\Models\Cotizacion;
use App\Enums\OrigenVenta;
use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\EmpresaConfiguracion;
use App\Models\Producto;
use App\Models\User;
use App\Services\CotizacionService;
use App\Services\RolesEmpresaService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class CotizacionTest extends TestCase
{
    use RefreshDatabase;

    private CotizacionService $service;

    private Empresa $empresa;

    private User $admin;

    private Producto $producto;

    private ?Cliente $cliente = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->empresa = $this->empresaDefault;
        $this->admin = User::factory()->create(['empresa_id' => $this->empresa->id]);
        app(RolesEmpresaService::class)->asignarAdministrador($this->admin, $this->empresa);
        $this->actingAs($this->admin);

        $this->producto = Producto::create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PROD-001',
            'nombre' => 'Producto Test',
            'tipo' => TipoProducto::PRODUCTO,
            'costo' => 80,
            'precio' => 150,
            'tasa_itbis' => TasaItbis::DIECIOCHO,
            'controla_stock' => true,
            'stock' => 50,
            'activo' => true,
        ]);

        $this->cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nombre' => 'Cliente Test',
            'activo' => true,
        ]);

        $this->service = app(CotizacionService::class);
    }

    private function datosCotizacion(array $override = []): array
    {
        return array_merge([
            'cliente_id' => $this->cliente->id,
            'fecha' => now()->toDateString(),
            'dias_vigencia' => 15,
            'condiciones_pago' => 'Contado',
            'notas' => null,
            'lineas' => [
                [
                    'producto_id' => $this->producto->id,
                    'cantidad' => 5,
                    'precio_unitario' => 150,
                    'descuento' => 0,
                ],
            ],
        ], $override);
    }

    public function test_crear_cotizacion_con_detalles(): void
    {
        $cotizacion = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $this->assertDatabaseHas('cotizaciones', [
            'id' => $cotizacion->id,
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $this->cliente->id,
            'estado' => 'vigente',
        ]);

        $this->assertCount(1, $cotizacion->detalles);
        $this->assertEquals('750.00', $cotizacion->subtotal);
        $this->assertEquals('135.00', $cotizacion->itbis);
        $this->assertEquals('885.00', $cotizacion->total);
    }

    public function test_numero_correlativo_por_empresa(): void
    {
        $cot1 = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cot2 = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $this->assertEquals('COT-00001', $cot1->numero);
        $this->assertEquals('COT-00002', $cot2->numero);
    }

    /** Borrar la última cotización no debe hacer que la siguiente repita su número (el índice único incluye las borradas). */
    public function test_el_numero_no_se_repite_si_la_ultima_cotizacion_se_borro(): void
    {
        $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cot2 = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cot2->delete();

        $cot3 = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $this->assertEquals('COT-00003', $cot3->numero);
    }

    public function test_cotizacion_no_descuenta_stock(): void
    {
        $stockAntes = (float) $this->producto->stock;

        $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $this->producto->refresh();
        $this->assertEquals($stockAntes, (float) $this->producto->stock);
    }

    public function test_cotizacion_no_consume_ncf(): void
    {
        $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $this->assertDatabaseMissing('ventas', [
            'empresa_id' => $this->empresa->id,
        ]);
    }

    public function test_convertir_cotizacion_aprobada_a_venta(): void
    {
        EmpresaConfiguracion::updateOrCreate(
            ['empresa_id' => $this->empresa->id],
            ['permite_ventas_sin_comprobante' => true],
        );

        $cotizacion = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cotizacion->update([
            'estado' => EstadoCotizacion::APROBADA,
            'aprobado_por' => $this->admin->id,
            'aprobado_en' => now(),
        ]);

        $venta = $this->service->convertirAVenta($cotizacion, $this->empresa, [
            'sin_comprobante' => true,
        ]);

        $this->assertNotNull($venta->id);
        $cotizacion->refresh();
        $this->assertEquals(EstadoCotizacion::FACTURADA, $cotizacion->estado);
        $this->assertEquals($venta->id, $cotizacion->venta_id);
        $this->assertSame(OrigenVenta::COTIZACION, $venta->origen);
    }

    public function test_no_convertir_si_no_aprobada(): void
    {
        $cotizacion = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('debe estar aprobada');

        $this->service->convertirAVenta($cotizacion, $this->empresa);
    }

    public function test_no_convertir_si_ya_facturada(): void
    {
        EmpresaConfiguracion::updateOrCreate(
            ['empresa_id' => $this->empresa->id],
            ['permite_ventas_sin_comprobante' => true],
        );

        $cotizacion = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cotizacion->update(['estado' => EstadoCotizacion::APROBADA]);

        $this->service->convertirAVenta($cotizacion, $this->empresa, ['sin_comprobante' => true]);

        $cotizacion->refresh();
        $this->expectException(RuntimeException::class);
        $this->service->convertirAVenta($cotizacion, $this->empresa, ['sin_comprobante' => true]);
    }

    public function test_venta_creada_tiene_mismos_productos(): void
    {
        EmpresaConfiguracion::updateOrCreate(
            ['empresa_id' => $this->empresa->id],
            ['permite_ventas_sin_comprobante' => true],
        );

        $cotizacion = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cotizacion->update(['estado' => EstadoCotizacion::APROBADA]);

        $venta = $this->service->convertirAVenta($cotizacion, $this->empresa, ['sin_comprobante' => true]);
        $venta->load('detalles');

        $this->assertCount(1, $venta->detalles);
        $this->assertEquals($this->producto->id, $venta->detalles->first()->producto_id);
    }

    public function test_cotizacion_se_vence_automaticamente(): void
    {
        $cotizacion = $this->service->crear(
            $this->datosCotizacion(['dias_vigencia' => 1, 'fecha' => now()->subDays(5)->toDateString()]),
            $this->admin->id,
            $this->empresa,
        );

        $this->assertEquals(EstadoCotizacion::VIGENTE, $cotizacion->estado);

        $vencidas = $this->service->vencerExpiradas();

        $this->assertEquals(1, $vencidas);
        $cotizacion->refresh();
        $this->assertEquals(EstadoCotizacion::VENCIDA, $cotizacion->estado);
    }

    public function test_duplicar_cotizacion(): void
    {
        $original = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $duplicada = $this->service->duplicar($original, $this->empresa);

        $this->assertNotEquals($original->id, $duplicada->id);
        $this->assertNotEquals($original->numero, $duplicada->numero);
        $this->assertEquals(EstadoCotizacion::VIGENTE, $duplicada->estado);
        $this->assertCount(1, $duplicada->detalles);
        $this->assertEquals($original->detalles->first()->producto_id, $duplicada->detalles->first()->producto_id);
    }

    public function test_aislamiento_empresa_id(): void
    {
        $cotizacion = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);

        $otraEmpresa = Empresa::factory()->create();
        app(RolesEmpresaService::class)->sembrarRolesBase($otraEmpresa);

        $this->assertEquals($this->empresa->id, $cotizacion->empresa_id);

        $this->expectException(RuntimeException::class);
        $this->service->convertirAVenta($cotizacion, $otraEmpresa);
    }

    public function test_crear_sin_lineas_lanza_excepcion(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('al menos una línea');

        $this->service->crear($this->datosCotizacion(['lineas' => []]), $this->admin->id, $this->empresa);
    }

    public function test_fecha_vencimiento_se_calcula(): void
    {
        $cotizacion = $this->service->crear(
            $this->datosCotizacion(['dias_vigencia' => 30]),
            $this->admin->id,
            $this->empresa,
        );

        $esperada = now()->addDays(30)->toDateString();
        $this->assertEquals($esperada, $cotizacion->fecha_vencimiento->toDateString());
    }

    /** El buscador agrega la línea (o suma 1 si ya está) y la cotización se crea con ella. */
    public function test_el_buscador_de_productos_agrega_lineas_a_la_tabla(): void
    {
        \Filament\Facades\Filament::setTenant($this->empresa);

        $pagina = \Livewire\Livewire::test(\App\Filament\Resources\CotizacionResource\Pages\CreateCotizacion::class)
            ->fillForm(['buscar_producto' => $this->producto->id])
            ->fillForm(['buscar_producto' => $this->producto->id]);

        $lineas = array_values($pagina->get('data.lineas'));
        $this->assertCount(1, $lineas);
        $this->assertEquals(2, $lineas[0]['cantidad']);
        $this->assertEquals(150, (float) $lineas[0]['precio_unitario']);
        $this->assertNull($pagina->get('data.buscar_producto'));

        $pagina->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('detalle_cotizaciones', ['producto_id' => $this->producto->id]);
    }

    /** Al crear se va a la cotización con el modal de imprimir abierto. */
    public function test_al_crear_redirige_a_la_cotizacion_y_abre_el_modal_de_imprimir(): void
    {
        \Filament\Facades\Filament::setTenant($this->empresa);

        \Livewire\Livewire::test(\App\Filament\Resources\CotizacionResource\Pages\CreateCotizacion::class)
            ->fillForm(['buscar_producto' => $this->producto->id])
            ->call('create')
            ->assertHasNoFormErrors();

        $cotizacion = Cotizacion::latest('id')->first();

        \Livewire\Livewire::test(\App\Filament\Resources\CotizacionResource\Pages\ViewCotizacion::class, ['record' => $cotizacion->getKey()])
            ->assertSet('defaultAction', 'imprimirTrasCrear');

        // Solo la primera vez: al volver a entrar no se abre.
        \Livewire\Livewire::test(\App\Filament\Resources\CotizacionResource\Pages\ViewCotizacion::class, ['record' => $cotizacion->getKey()])
            ->assertSet('defaultAction', null);
    }


    private function descuento(bool $enCotizaciones = true, string $porcentaje = '10'): \App\Models\Descuento
    {
        return \App\Models\Descuento::create([
            'empresa_id' => $this->empresa->id, 'nombre' => 'Desc '.$porcentaje.($enCotizaciones ? ' cot' : ' pos'),
            'porcentaje' => $porcentaje, 'en_pos' => ! $enCotizaciones, 'en_cotizaciones' => $enCotizaciones, 'activo' => true,
        ]);
    }

    /** Descuento general: se aplica al subtotal y el ITBIS se calcula sobre la base descontada. */
    public function test_descuento_general_de_cotizaciones(): void
    {
        $d = $this->descuento();
        $cot = $this->service->crear($this->datosCotizacion(['descuento_id' => $d->id]), $this->admin->id, $this->empresa);

        $this->assertEquals('750.00', $cot->subtotal);     // 5 × 150
        $this->assertEquals('75.00', $cot->descuento);     // 10 %
        $this->assertEquals('121.50', $cot->itbis);        // 18 % de 675
        $this->assertEquals('796.50', $cot->total);
        $this->assertEquals('10.00', $cot->descuento_porcentaje);
    }

    public function test_no_acepta_un_descuento_que_no_es_de_cotizaciones(): void
    {
        $d = $this->descuento(enCotizaciones: false);

        $this->expectException(RuntimeException::class);
        $this->service->crear($this->datosCotizacion(['descuento_id' => $d->id]), $this->admin->id, $this->empresa);
    }

    public function test_editar_recalcula_y_anular_la_cierra(): void
    {
        $cot = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cot = $this->service->actualizar($cot, $this->datosCotizacion(['lineas' => [
            ['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 100],
        ]]), $this->empresa);

        $this->assertCount(1, $cot->detalles);
        $this->assertEquals('200.00', $cot->subtotal);

        $this->service->anular($cot, $this->empresa);
        $this->assertSame(EstadoCotizacion::ANULADA, $cot->fresh()->estado);
    }

    public function test_volver_a_cotizar_usa_el_precio_de_hoy(): void
    {
        $cot = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);   // a 150
        $this->producto->update(['precio' => 175]);

        $nueva = $this->service->duplicar($cot, $this->empresa);

        $this->assertEquals('175.00', $nueva->detalles->first()->precio_unitario);
    }

    /** La caja hala la cotización: precios y descuento cotizados sin PIN; al cobrar queda facturada. */
    public function test_la_caja_hala_la_cotizacion_y_la_cobra(): void
    {
        \App\Models\SecuenciaNcf::create([
            'empresa_id' => $this->empresa->id, 'tipo_comprobante' => \App\Enums\TipoComprobante::FACTURA_CONSUMO_FISICA,
            'prefijo' => 'B02', 'secuencia_desde' => 1, 'secuencia_actual' => 1, 'secuencia_hasta' => 100,
            'vencimiento' => now()->addYear(), 'activa' => true,
        ]);
        $d = $this->descuento();
        $cot = $this->service->crear($this->datosCotizacion(['descuento_id' => $d->id, 'lineas' => [
            ['producto_id' => $this->producto->id, 'cantidad' => 2, 'precio_unitario' => 120],   // precio normal 150
        ]]), $this->admin->id, $this->empresa);
        app(\App\Services\ArqueoCajaService::class)->abrir('0', $this->admin->id, $this->empresa);

        \Livewire\Livewire::test(\App\Filament\Pages\PuntoDeVenta::class)
            ->set('busquedaCotizacion', (string) (int) substr($cot->numero, 4))
            ->assertSee($cot->numero)
            ->call('cargarCotizacion', $cot->id)
            ->assertSet('cotizacionId', $cot->id)
            ->assertSet('clienteId', $this->cliente->id)
            ->assertSet('descuentoId', (string) $d->id)
            ->set('carrito.0.precio_unitario', '1')   // manipulado: vale el cotizado
            ->set('tipoComprobante', \App\Enums\TipoComprobante::FACTURA_CONSUMO_FISICA->value)
            ->set('formaPago', 'efectivo')
            ->set('montoEfectivo', '1000')
            ->call('cobrar')
            ->assertSet('cotizacionId', null);

        $cot->refresh();
        $this->assertSame(EstadoCotizacion::FACTURADA, $cot->estado);
        $this->assertEquals(216, (float) $cot->venta->subtotalNeto());   // 240 − 10 %
        $this->assertNotNull($cot->venta->arqueo_caja_id);
    }

    public function test_la_caja_no_carga_una_cotizacion_vencida(): void
    {
        $cot = $this->service->crear($this->datosCotizacion(), $this->admin->id, $this->empresa);
        $cot->update(['fecha_vencimiento' => now()->subDay()]);
        app(\App\Services\ArqueoCajaService::class)->abrir('0', $this->admin->id, $this->empresa);

        \Livewire\Livewire::test(\App\Filament\Pages\PuntoDeVenta::class)
            ->call('cargarCotizacion', $cot->id)
            ->assertSet('cotizacionId', null)
            ->assertSet('carrito', [])
            ->assertNotified("Cotización {$cot->numero} vencida");
    }
}
