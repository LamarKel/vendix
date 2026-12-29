<?php

namespace Tests\Feature;

use App\Enums\EstadoFiscal;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Filament\Resources\VentaResource\Pages\ListVentas;
use App\Filament\Widgets\AlertasWidget;
use App\Jobs\EnviarEcfJob;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\User;
use App\Models\Venta;
use App\Services\VentaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VentaEcfActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'ventas.ver', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'ecf.gestionar', 'guard_name' => 'web']);
    }

    private function usuarioConPermisos(array $permisos): User
    {
        $rol = Role::firstOrCreate(['name' => 'Rol-ecf-'.implode('-', $permisos), 'guard_name' => 'web']);
        $rol->syncPermissions($permisos);

        $usuario = User::factory()->create();
        $usuario->assignRole($rol);

        return $usuario;
    }

    /** El FakeGateway (cola 'sync' en pruebas) acepta la venta automáticamente al cobrar. */
    private function crearVentaAceptada(): Venta
    {
        SecuenciaNcf::create([
            'tipo_comprobante' => TipoComprobante::FACTURA_CONSUMO,
            'prefijo' => 'E32',
            'secuencia_desde' => 1,
            'secuencia_actual' => 1,
            'secuencia_hasta' => 100,
            'vencimiento' => now()->addYear(),
            'activa' => true,
        ]);

        $producto = Producto::create([
            'codigo' => 'ECF-ACT-1',
            'nombre' => 'Producto acciones ecf',
            'tipo' => TipoProducto::PRODUCTO,
            'costo' => 50,
            'precio' => 100,
            'tasa_itbis' => TasaItbis::DIECIOCHO,
            'controla_stock' => true,
            'stock' => 10,
            'stock_minimo' => 1,
            'activo' => true,
        ]);

        $cliente = Cliente::create(['nombre' => 'Cliente acciones ecf', 'activo' => true]);

        return app(VentaService::class)->registrar([
            'cliente_id' => $cliente->id,
            'lineas' => [['producto_id' => $producto->id, 'cantidad' => 1]],
        ], $this->empresaDefault)->refresh();
    }

    public function test_refrescar_estado_no_es_visible_sin_el_permiso_ecf_gestionar(): void
    {
        $venta = $this->crearVentaAceptada();

        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver']))
            ->test(ListVentas::class)
            ->assertTableActionHidden('refrescarEstado', $venta);
    }

    public function test_refrescar_estado_actualiza_el_estado_fiscal_desde_el_pac(): void
    {
        $venta = $this->crearVentaAceptada();

        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver', 'ecf.gestionar']))
            ->test(ListVentas::class)
            ->callTableAction('refrescarEstado', $venta)
            ->assertHasNoTableActionErrors();

        $venta->refresh();
        $this->assertSame(EstadoFiscal::ACEPTADO, $venta->estado_fiscal);
        // consultarTrack (FakeGateway) agrega un evento TRACK_STATUS más al historial.
        $this->assertCount(4, data_get($venta->ecf_respuesta, 'eventos'));
    }

    public function test_refrescar_estado_no_visible_si_la_venta_no_se_ha_enviado_al_pac(): void
    {
        $venta = $this->crearVentaAceptada();
        $venta->update(['pac_id' => null]);

        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver', 'ecf.gestionar']))
            ->test(ListVentas::class)
            ->assertTableActionHidden('refrescarEstado', $venta);
    }

    public function test_reintentar_envio_visible_solo_si_esta_pendiente_o_hubo_error(): void
    {
        $venta = $this->crearVentaAceptada();

        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver', 'ecf.gestionar']))
            ->test(ListVentas::class)
            ->assertTableActionHidden('reintentarEnvio', $venta);

        $venta->update(['estado_fiscal' => EstadoFiscal::PENDIENTE]);

        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver', 'ecf.gestionar']))
            ->test(ListVentas::class)
            ->assertTableActionVisible('reintentarEnvio', $venta->refresh());
    }

    public function test_reintentar_envio_despacha_el_job_a_la_cola_ecf(): void
    {
        $venta = $this->crearVentaAceptada();
        $venta->update(['estado_fiscal' => EstadoFiscal::PENDIENTE]);

        Queue::fake();

        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver', 'ecf.gestionar']))
            ->test(ListVentas::class)
            ->callTableAction('reintentarEnvio', $venta->refresh())
            ->assertHasNoTableActionErrors();

        Queue::assertPushedOn('ecf', EnviarEcfJob::class, fn (EnviarEcfJob $job) => $job->venta->is($venta));
    }

    public function test_un_rechazado_por_la_dgii_se_emite_con_otro_numero_desde_la_lista(): void
    {
        $venta = $this->crearVentaAceptada();
        $viejo = $venta->ncf;
        $usuario = $this->usuarioConPermisos(['ventas.ver', 'ecf.gestionar']);

        Livewire::actingAs($usuario)->test(ListVentas::class)->assertTableActionHidden('reemitirRechazada', $venta);

        $venta->update(['estado_fiscal' => EstadoFiscal::RECHAZADO, 'pac_id' => 'track-1']);

        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver']))->test(ListVentas::class)->assertTableActionHidden('reemitirRechazada', $venta);
        Livewire::actingAs($usuario)->test(ListVentas::class)
            ->assertTableActionHidden('reintentarEnvio', $venta)
            ->callTableAction('reemitirRechazada', $venta)
            ->assertHasNoTableActionErrors();

        $venta->refresh();
        $this->assertNotSame($viejo, $venta->ncf);
        $this->assertSame($viejo, $venta->ncf_rechazados[0]['ncf']);
        $this->assertSame(EstadoFiscal::ACEPTADO, $venta->estado_fiscal);
    }

    public function test_avisa_de_un_ecf_que_no_ha_salido(): void
    {
        $venta = $this->crearVentaAceptada();
        $venta->forceFill(['estado_fiscal' => EstadoFiscal::PENDIENTE, 'ecf_enviado_en' => null, 'created_at' => now()->subDays(2), 'fecha' => now()->subDays(2)])->saveQuietly();

        $alertas = (new \ReflectionMethod(AlertasWidget::class, 'alertasEcfSinEnviar'))->invoke(app(AlertasWidget::class));
        $this->assertCount(1, $alertas);
        $this->assertStringContainsString('72', json_encode($alertas));
    }

    public function test_se_anota_la_aprobacion_despues_de_cobrar(): void
    {
        $venta = $this->crearVentaAceptada();
        $usuario = $this->usuarioConPermisos(['ventas.ver', 'ventas.anular']);
        Livewire::actingAs($usuario)->test(ListVentas::class)->assertTableActionHidden('aprobacionTarjeta', $venta);

        $venta->update(['forma_pago' => 'tarjeta']);
        Livewire::actingAs($this->usuarioConPermisos(['ventas.ver']))->test(ListVentas::class)->assertTableActionHidden('aprobacionTarjeta', $venta);
        $pantalla = Livewire::actingAs($usuario)->test(ListVentas::class);
        $pantalla->callTableAction('aprobacionTarjeta', $venta, ['aprobacion' => '4111111111111111']);
        $this->assertNull($venta->fresh()->aprobacion_tarjeta);
        $pantalla->callTableAction('aprobacionTarjeta', $venta, ['aprobacion' => '55501']);
        $this->assertSame('55501', $venta->fresh()->aprobacion_tarjeta);
    }
}
