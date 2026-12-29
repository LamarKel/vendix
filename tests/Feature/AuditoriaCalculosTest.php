<?php

namespace Tests\Feature;

use App\Enums\EstadoCotizacion;
use App\Enums\EstadoFiscal;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Exceptions\VentaInvalidaException;
use App\Models\Cotizacion;
use App\Models\Descuento;
use App\Models\EmpresaConfiguracion;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\User;
use App\Services\CompraService;
use App\Services\CotizacionService;
use App\Services\Dgii\EcfBuilder;
use App\Services\RolesEmpresaService;
use App\Services\VentaService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Casos que encontró la auditoría de cálculos (dic. 2026): cada uno daba un monto distinto al
 * que da la cuenta a mano o al que exige la DGII.
 */
class AuditoriaCalculosTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        app(RolesEmpresaService::class)->asignarAdministrador($this->admin, $this->empresaDefault);
        $this->actingAs($this->admin);
    }

    private function configurar(array $valores): void
    {
        EmpresaConfiguracion::updateOrCreate(['empresa_id' => $this->empresaDefault->id], $valores);
        $this->empresaDefault->unsetRelation('configuracion');
    }

    private function producto(string $precio = '100', TasaItbis $tasa = TasaItbis::DIECIOCHO): Producto
    {
        return Producto::create([
            'codigo' => 'AUD-'.uniqid(), 'nombre' => 'Producto auditoría', 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 10, 'precio' => $precio, 'tasa_itbis' => $tasa,
            'controla_stock' => false, 'stock' => 0, 'stock_minimo' => 0, 'activo' => true,
        ]);
    }

    private function secuencia(TipoComprobante $tipo, string $prefijo): void
    {
        SecuenciaNcf::create([
            'tipo_comprobante' => $tipo, 'prefijo' => $prefijo, 'secuencia_desde' => 1, 'secuencia_actual' => 1,
            'secuencia_hasta' => 100, 'vencimiento' => now()->addYear(), 'activa' => true,
        ]);
    }

    // ── e-CF con precios que incluyen ITBIS ──────────────────────────────────────────────

    public function test_ecf_con_itbis_incluido_manda_monto_item_con_itbis(): void
    {
        $this->configurar(['aplica_itbis' => true, 'precio_incluye_itbis' => true]);
        $this->secuencia(TipoComprobante::FACTURA_CONSUMO, 'E32');

        $venta = app(VentaService::class)->registrar([
            'tipo_comprobante' => '32',
            'lineas' => [['producto_id' => $this->producto('100')->id, 'cantidad' => 3, 'descuento' => '10.00']],
        ], $this->empresaDefault)->refresh();

        $ecf = app(EcfBuilder::class)->construir($venta)['ECF'];
        $item = $ecf['DetallesItems']['Item'][0];
        $totales = $ecf['Encabezado']['Totales'];

        // DGII: MontoItem = precio × cantidad − descuento, con el ITBIS dentro (indicador = 1).
        $this->assertSame('1', $ecf['Encabezado']['IdDoc']['IndicadorMontoGravado']);
        $this->assertSame('290.00', $item['MontoItem']);
        // Los totales siguen sin ITBIS: 290 ÷ 1.18 = 245.76.
        $this->assertSame('245.76', $totales['MontoGravadoI1']);
        $this->assertSame('44.24', $totales['TotalITBIS']);
        $this->assertSame('290.00', $totales['MontoTotal']);
    }

    // ── Pago ─────────────────────────────────────────────────────────────────────────────

    public function test_rechaza_monto_de_efectivo_negativo(): void
    {
        $this->configurar(['permite_ventas_sin_comprobante' => true]);
        $this->expectException(VentaInvalidaException::class);

        app(VentaService::class)->registrar([
            'sin_comprobante' => true,
            'lineas' => [['producto_id' => $this->producto('100', TasaItbis::EXENTO)->id, 'cantidad' => 1]],
            'forma_pago' => 'mixto', 'monto_tarjeta' => '150.00', 'monto_efectivo' => '-50.00',
        ], $this->empresaDefault);
    }

    public function test_rechaza_tarjeta_por_mas_del_total(): void
    {
        $this->configurar(['permite_ventas_sin_comprobante' => true]);
        $this->expectException(VentaInvalidaException::class);

        app(VentaService::class)->registrar([
            'sin_comprobante' => true,
            'lineas' => [['producto_id' => $this->producto('100', TasaItbis::EXENTO)->id, 'cantidad' => 1]],
            'forma_pago' => 'tarjeta', 'monto_tarjeta' => '500.00',
        ], $this->empresaDefault);
    }

    public function test_tarjeta_por_el_total_exacto_se_acepta(): void
    {
        $this->configurar(['permite_ventas_sin_comprobante' => true]);

        $venta = app(VentaService::class)->registrar([
            'sin_comprobante' => true,
            'lineas' => [['producto_id' => $this->producto('100', TasaItbis::EXENTO)->id, 'cantidad' => 1]],
            'forma_pago' => 'tarjeta', 'monto_tarjeta' => '100.00',
        ], $this->empresaDefault);

        $this->assertSame('100.00', (string) $venta->total);
    }

    // ── Compras ──────────────────────────────────────────────────────────────────────────

    public function test_compra_con_itbis_incluido_da_el_total_de_la_factura(): void
    {
        $servicio = app(CompraService::class);
        $lineas = $servicio->calcularLineas([['producto_id' => $this->producto()->id, 'cantidad' => '10', 'costo_unitario' => '125.50']], true, $this->empresaDefault);
        $totales = $servicio->calcularTotales($lineas);

        $this->assertSame('1063.56', (string) $lineas[0]['subtotal']);
        $this->assertSame('191.44', (string) $lineas[0]['itbis_monto']);
        $this->assertSame('1255.00', $totales['total']);
    }

    public function test_itbis_de_compra_se_redondea_no_se_trunca(): void
    {
        $servicio = app(CompraService::class);
        $lineas = $servicio->calcularLineas([['producto_id' => $this->producto()->id, 'cantidad' => '1', 'costo_unitario' => '10.55']], false, $this->empresaDefault);

        // 18 % de 10.55 = 1.899 → 1.90 (antes 1.89).
        $this->assertSame('1.90', (string) $lineas[0]['itbis_monto']);
        $this->assertSame('12.45', $servicio->calcularTotales($lineas)['total']);
    }

    // ── Cotizaciones ─────────────────────────────────────────────────────────────────────

    private function descuentoDiez(): Descuento
    {
        return Descuento::create(['empresa_id' => $this->empresaDefault->id, 'nombre' => 'Diez', 'porcentaje' => 10, 'activo' => true, 'en_cotizaciones' => true]);
    }

    private function cotizar(Producto $producto): Cotizacion
    {
        return app(CotizacionService::class)->crear([
            'fecha' => now()->toDateString(), 'cliente_id' => null, 'condiciones_pago' => null, 'notas' => null,
            'lineas' => [['producto_id' => $producto->id, 'cantidad' => 3, 'precio_unitario' => '100']],
            'descuento_id' => $this->descuentoDiez()->id,
        ], $this->admin->id, $this->empresaDefault);
    }

    public function test_cotizacion_de_empresa_sin_itbis_no_suma_itbis(): void
    {
        $this->configurar(['aplica_itbis' => false, 'precio_incluye_itbis' => false]);

        $cotizacion = $this->cotizar($this->producto());

        $this->assertSame('0.00', (string) $cotizacion->itbis);
        $this->assertSame('270.00', (string) $cotizacion->total);
    }

    public function test_cotizacion_con_itbis_incluido_lo_desglosa_sin_sumarlo(): void
    {
        $this->configurar(['aplica_itbis' => true, 'precio_incluye_itbis' => true]);

        $cotizacion = $this->cotizar($this->producto());

        // 300 − 10 % = 270 con ITBIS dentro: 228.81 + 41.19.
        $this->assertSame('254.24', (string) $cotizacion->subtotal);
        $this->assertSame('25.43', (string) $cotizacion->descuento);
        $this->assertSame('41.19', (string) $cotizacion->itbis);
        $this->assertSame('270.00', (string) $cotizacion->total);
    }

    public function test_la_venta_de_una_cotizacion_conserva_el_descuento(): void
    {
        $this->configurar(['aplica_itbis' => true, 'precio_incluye_itbis' => false, 'permite_ventas_sin_comprobante' => true]);

        $cotizacion = $this->cotizar($this->producto());
        $cotizacion->update(['estado' => EstadoCotizacion::APROBADA]);

        $venta = app(CotizacionService::class)->convertirAVenta($cotizacion->fresh(), $this->empresaDefault, ['sin_comprobante' => true]);

        // (300 − 30) × 1.18 = 318.60, lo mismo que se cotizó.
        $this->assertSame((string) $cotizacion->total, (string) $venta->total);
        $this->assertSame('318.60', (string) $venta->total);
    }

    // ── Nota de débito ───────────────────────────────────────────────────────────────────

    public function test_itbis_de_nota_de_debito_se_redondea(): void
    {
        $this->configurar(['aplica_itbis' => true, 'precio_incluye_itbis' => false]);
        $this->secuencia(TipoComprobante::FACTURA_CONSUMO, 'E32');
        $this->secuencia(TipoComprobante::NOTA_DEBITO, 'E33');
        $producto = $this->producto();

        $venta = app(VentaService::class)->registrar([
            'tipo_comprobante' => '32',
            'lineas' => [['producto_id' => $producto->id, 'cantidad' => 1]],
        ], $this->empresaDefault);
        $venta->update(['estado_fiscal' => EstadoFiscal::ACEPTADO]);

        $nd = app(VentaService::class)->emitirNotaDebito($venta->refresh(), $this->empresaDefault, [['producto_id' => $producto->id, 'cantidad' => 1, 'monto' => '10.55']], 'Cargo');

        $this->assertSame('1.90', (string) $nd->total_itbis);
        $this->assertSame('12.45', (string) $nd->total);
    }
}
