<?php

namespace Tests\Feature;

use App\Enums\AnchoPapel;
use App\Enums\ModuloImpresion;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoConexionImpresora;
use App\Enums\TipoProducto;
use App\Filament\Pages\PuntoDeVenta;
use App\Models\Impresora;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\User;
use App\Services\Impresion\GavetaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PuntoDeVentaImpresionTest extends TestCase
{
    use RefreshDatabase;

    private function vendedor(): User
    {
        Permission::firstOrCreate(['name' => 'pos.acceder', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'facturacion.acceder', 'guard_name' => 'web']);
        $rol = Role::firstOrCreate(['name' => 'Vendedor', 'guard_name' => 'web']);
        $rol->syncPermissions(['pos.acceder', 'facturacion.acceder']);

        $usuario = User::factory()->create();
        $usuario->assignRole('Vendedor');

        return $usuario;
    }

    private function habilitarSecuenciaNcfDeConsumo(): void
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
    }

    private function producto(): Producto
    {
        return Producto::create([
            'codigo' => 'POS-IMP',
            'nombre' => 'Producto POS impresión',
            'tipo' => TipoProducto::PRODUCTO,
            'costo' => 50,
            'precio' => 100,
            'tasa_itbis' => TasaItbis::DIECIOCHO,
            'controla_stock' => true,
            'stock' => 5,
            'stock_minimo' => 1,
            'activo' => true,
        ]);
    }

    public function test_cobrar_sin_impresora_configurada_dispara_abrir_ticket_y_notifica(): void
    {
        $this->habilitarSecuenciaNcfDeConsumo();
        $producto = $this->producto();

        Livewire::actingAs($this->vendedor())
            ->test(PuntoDeVenta::class)
            ->call('agregarProducto', $producto->id)
            ->call('abrirCaja', '500.00')
            ->call('cobrar')
            ->assertDispatched('abrir-ticket')
            ->assertNotified();
    }

    public function test_cobrar_con_impresora_navegador_predeterminada_dispara_abrir_ticket_con_su_ancho(): void
    {
        Impresora::create([
            'nombre' => 'Mostrador',
            'tipo_conexion' => TipoConexionImpresora::NAVEGADOR,
            'modulo' => ModuloImpresion::FACTURACION,
            'ancho_papel' => AnchoPapel::MM58,
            'predeterminada' => true,
        ]);

        $this->habilitarSecuenciaNcfDeConsumo();
        $producto = $this->producto();

        Livewire::actingAs($this->vendedor())
            ->test(PuntoDeVenta::class)
            ->call('agregarProducto', $producto->id)
            ->call('abrirCaja', '500.00')
            ->call('cobrar')
            ->assertDispatched('abrir-ticket', function (string $name, array $params) {
                return str_contains($params['url'], 'ancho=58');
            });
    }

    public function test_cobrar_con_impresora_de_agente_local_manda_los_bytes_al_navegador_sin_abrir_ticket(): void
    {
        Impresora::create([
            'nombre' => 'Caja USB',
            'tipo_conexion' => TipoConexionImpresora::AGENTE,
            'nombre_sistema' => 'POS-80C',
            'modulo' => ModuloImpresion::FACTURACION,
            'predeterminada' => true,
        ]);

        $this->habilitarSecuenciaNcfDeConsumo();
        $producto = $this->producto();

        Livewire::actingAs($this->vendedor())
            ->test(PuntoDeVenta::class)
            ->call('agregarProducto', $producto->id)
            ->call('abrirCaja', '500.00')
            ->call('cobrar')
            ->assertNotDispatched('abrir-ticket')
            ->assertDispatched('imprimir-agente', function (string $name, array $params) {
                return $params['impresora'] === 'POS-80C'
                    && str_starts_with(base64_decode($params['datos']), "\x1b@")
                    && str_contains($params['url'], '/ticket');
            });
    }

    public function test_cobrar_con_impresora_red_inalcanzable_no_revierte_la_venta_y_notifica_el_error(): void
    {
        Impresora::create([
            'nombre' => 'Cocina',
            'tipo_conexion' => TipoConexionImpresora::RED,
            'ip' => '127.0.0.1',
            'puerto' => 1,
            'modulo' => ModuloImpresion::FACTURACION,
            'predeterminada' => true,
        ]);

        $this->habilitarSecuenciaNcfDeConsumo();
        $producto = $this->producto();

        Livewire::actingAs($this->vendedor())
            ->test(PuntoDeVenta::class)
            ->call('agregarProducto', $producto->id)
            ->call('abrirCaja', '500.00')
            ->call('cobrar')
            ->assertNotDispatched('abrir-ticket')
            ->assertNotified();

        // La venta se registró igual: un fallo de impresión nunca la afecta.
        $this->assertDatabaseCount('ventas', 1);
        $this->assertSame('4.000', $producto->fresh()->stock);
    }

    public function test_en_facturacion_la_gaveta_abre_al_abrir_caja_y_al_cobrar_en_efectivo(): void
    {
        Impresora::create(['nombre' => 'Caja USB', 'tipo_conexion' => TipoConexionImpresora::AGENTE, 'nombre_sistema' => 'POS-80C',
            'modulo' => ModuloImpresion::FACTURACION, 'predeterminada' => true, 'abre_gaveta' => true]);
        $this->habilitarSecuenciaNcfDeConsumo();
        $pulso = fn (string $n, array $p) => base64_decode($p['datos']) === GavetaService::PULSO && $p['silencioso'];

        $pantalla = Livewire::actingAs($this->vendedor())->test(PuntoDeVenta::class)
            ->call('agregarProducto', $this->producto()->id)
            ->call('abrirCaja', '500.00')->assertDispatched('imprimir-agente', $pulso)
            ->call('cobrar')->assertDispatched('imprimir-agente', $pulso);

        $eventos = collect($pantalla->effects['dispatches'])->where('name', 'imprimir-agente')->values();
        $this->assertCount(2, $eventos, 'Gaveta y ticket.');
        $this->assertStringContainsString('/ticket', $eventos[1]['params']['url']);
    }
}
