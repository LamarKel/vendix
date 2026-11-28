<?php

namespace Tests\Feature;

use App\Enums\FormaPago;
use App\Enums\MotivoMovimientoCaja;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Filament\Pages\PuntoDeVenta;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\User;
use App\Services\ArqueoCajaService;
use App\Services\RolesEmpresaService;
use App\Services\VentaService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class MovimientosCajaTest extends TestCase
{
    use RefreshDatabase;

    private User $cajera;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        setPermissionsTeamId($this->empresaDefault->id);

        $this->cajera = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $this->cajera->assignRole('Vendedor');

        $this->supervisor = User::factory()->create(['empresa_id' => $this->empresaDefault->id, 'pin_autorizacion' => Hash::make('4321')]);
        app(RolesEmpresaService::class)->asignarAdministrador($this->supervisor, $this->empresaDefault);
    }

    private function venderEfectivo(int $arqueoId): void
    {
        SecuenciaNcf::firstOrCreate(['empresa_id' => $this->empresaDefault->id, 'tipo_comprobante' => TipoComprobante::FACTURA_CONSUMO], [
            'prefijo' => 'E32', 'secuencia_desde' => 1, 'secuencia_actual' => 1, 'secuencia_hasta' => 1000,
            'vencimiento' => now()->addYear(), 'activa' => true,
        ]);
        $p = Producto::create(['codigo' => 'MC-'.uniqid(), 'nombre' => 'P', 'tipo' => TipoProducto::PRODUCTO, 'costo' => 50, 'precio' => 100,
            'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => false, 'stock' => 0, 'activo' => true]);
        app(VentaService::class)->registrar([
            'user_id' => $this->cajera->id, 'forma_pago' => FormaPago::EFECTIVO, 'arqueo_caja_id' => $arqueoId,
            'lineas' => [['producto_id' => $p->id, 'cantidad' => 1]],
        ], $this->empresaDefault);   // 118.00
    }

    public function test_entradas_y_salidas_cambian_el_efectivo_esperado_del_cierre(): void
    {
        $s = app(ArqueoCajaService::class);
        $arqueo = $s->abrir('1000', $this->cajera->id, $this->empresaDefault);
        $this->venderEfectivo($arqueo->id);

        $s->registrarMovimiento($arqueo, $this->empresaDefault, $this->cajera, 'entrada', MotivoMovimientoCaja::CAMBIO, '200', 'Sencillo del banco');
        $s->registrarMovimiento($arqueo, $this->empresaDefault, $this->cajera, 'salida', MotivoMovimientoCaja::PAGO_SUPLIDOR, '300', 'Camión del agua', $this->supervisor);

        $this->assertEquals('1018.00', $s->resumen($arqueo)['efectivo_esperado']);   // 1000 + 118 + 200 − 300

        $cerrado = $s->cerrar($arqueo, '0', null, $this->cajera->id, false, [1000 => 1, 10 => 1, 5 => 1, 1 => 3]);
        $this->assertEquals(1018, (float) $cerrado->efectivo_contado);
        $this->assertEquals(0, (float) $cerrado->diferencia);
        $this->assertEquals(200, (float) $cerrado->total_entradas_efectivo);
        $this->assertEquals(300, (float) $cerrado->total_salidas_efectivo);
        $this->assertSame(['1000' => 1, '10' => 1, '5' => 1, '1' => 3], $cerrado->conteo_billetes);
    }

    public function test_una_salida_sin_supervisor_o_mayor_que_la_caja_se_rechaza(): void
    {
        $s = app(ArqueoCajaService::class);
        $arqueo = $s->abrir('500', $this->cajera->id, $this->empresaDefault);

        try {
            $s->registrarMovimiento($arqueo, $this->empresaDefault, $this->cajera, 'salida', MotivoMovimientoCaja::GASTO, '50', 'Café');
            $this->fail('Debió pedir supervisor.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('PIN', $e->getMessage());
        }

        $this->expectExceptionMessage('No hay tanto efectivo');
        $s->registrarMovimiento($arqueo, $this->empresaDefault, $this->cajera, 'salida', MotivoMovimientoCaja::RETIRO, '600', 'Retiro', $this->supervisor);
    }

    public function test_no_registra_en_caja_cerrada_ni_en_la_de_otro(): void
    {
        $s = app(ArqueoCajaService::class);
        $arqueo = $s->abrir('500', $this->cajera->id, $this->empresaDefault);
        $otro = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $otro->assignRole('Vendedor');

        try {
            $s->registrarMovimiento($arqueo, $this->empresaDefault, $otro, 'entrada', MotivoMovimientoCaja::CAMBIO, '10', 'Sencillo');
            $this->fail('No debió dejar.');
        } catch (RuntimeException) {
        }

        $s->cerrar($arqueo, '500', null, $this->cajera->id);
        $this->expectExceptionMessage('cerrada');
        $s->registrarMovimiento($arqueo->fresh(), $this->empresaDefault, $this->cajera, 'entrada', MotivoMovimientoCaja::CAMBIO, '10', 'Sencillo');
    }

    public function test_desde_el_pos_la_cajera_registra_una_salida_con_pin(): void
    {
        $arqueo = app(ArqueoCajaService::class)->abrir('500', $this->cajera->id, $this->empresaDefault);

        Livewire::actingAs($this->cajera)
            ->test(PuntoDeVenta::class)
            ->callAction('movimientoCaja', data: ['tipo' => 'salida', 'motivo' => 'gasto', 'monto' => '75', 'concepto' => 'Botellón de agua', 'pin' => '0000'])
            ->assertNotified('PIN de supervisor incorrecto o sin permiso para autorizar.');

        $this->assertSame(0, $arqueo->movimientos()->count());

        Livewire::actingAs($this->cajera)
            ->test(PuntoDeVenta::class)
            ->callAction('movimientoCaja', data: ['tipo' => 'salida', 'motivo' => 'gasto', 'monto' => '75', 'concepto' => 'Botellón de agua', 'pin' => '4321'])
            ->assertHasNoActionErrors();

        $mov = $arqueo->movimientos()->first();
        $this->assertEquals(75, (float) $mov->monto);
        $this->assertSame($this->supervisor->id, $mov->autorizado_por);
    }
}
