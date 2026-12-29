<?php

namespace Tests\Feature;

use App\Enums\AnchoPapel;
use App\Enums\EstadoFiscal;
use App\Enums\EstadoVenta;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoDocumentoCliente;
use App\Enums\TipoProducto;
use App\Models\Cliente;
use App\Models\DetalleVenta;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\Impresion\ImpresionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Tests\TestCase;

class VentaTicketControllerTest extends TestCase
{
    use RefreshDatabase;

    private function crearVentaConDetalle(array $overrides = []): Venta
    {
        $cliente = Cliente::create([
            'tipo_documento' => TipoDocumentoCliente::CEDULA,
            'documento' => '00112345678',
            'nombre' => 'Cliente ticket',
            'activo' => true,
        ]);

        $producto = Producto::create([
            'codigo' => 'P-900',
            'nombre' => 'Producto ticket',
            'tipo' => TipoProducto::PRODUCTO,
            'costo' => '10.00',
            'precio' => '50.00',
            'tasa_itbis' => TasaItbis::DIECIOCHO,
            'controla_stock' => false,
            'stock' => '0.000',
            'stock_minimo' => '0.000',
            'activo' => true,
        ]);

        $venta = Venta::create(array_merge([
            'cliente_id' => $cliente->id,
            'tipo_comprobante' => TipoComprobante::FACTURA_CONSUMO,
            'ncf' => 'E320000000051',
            'fecha' => now(),
            'subtotal' => '50.00',
            'total_itbis' => '9.00',
            'total' => '59.00',
            'estado' => EstadoVenta::EMITIDA,
            'estado_fiscal' => EstadoFiscal::NO_APLICA,
        ], $overrides));

        DetalleVenta::create([
            'venta_id' => $venta->id,
            'producto_id' => $producto->id,
            'descripcion' => $producto->nombre,
            'cantidad' => '1.000',
            'precio_unitario' => '50.00',
            'tasa_itbis' => TasaItbis::DIECIOCHO,
            'itbis_monto' => '9.00',
            'subtotal' => '50.00',
        ]);

        return $venta;
    }

    private function usuarioConPermiso(): User
    {
        $this->seed(RolePermissionSeeder::class);

        $usuario = User::factory()->create();
        $usuario->assignRole('Vendedor');

        return $usuario;
    }

    public function test_el_ticket_usa_el_pie_por_defecto_si_no_se_configuro(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertSee('¡Gracias por su compra!');
    }

    public function test_el_ticket_imprime_el_pie_configurado_por_la_empresa(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();
        $this->empresaDefault->config()->update(['textos_documentos' => [
            'venta_ticket' => ['pie' => "Cambios solo con este ticket.\nVálido por 30 días."],
        ]]);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertSee('Cambios solo con este ticket.<br />', false)
            ->assertSee('Válido por 30 días.')
            ->assertDontSee('¡Gracias por su compra!');
    }

    public function test_el_ticket_no_imprime_pie_si_la_empresa_lo_dejo_en_blanco(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();
        $this->empresaDefault->config()->update(['textos_documentos' => ['venta_ticket' => ['pie' => null]]]);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertDontSee('¡Gracias por su compra!');
    }

    public function test_el_pie_configurado_se_escapa(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();
        $this->empresaDefault->config()->update(['textos_documentos' => [
            'venta_ticket' => ['pie' => '<script>alert(1)</script>'],
        ]]);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_el_ticket_muestra_ncf_cliente_lineas_y_totales(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertSee('E320000000051')
            ->assertSee('Producto ticket')
            ->assertSee('59.00')
            ->assertSee('width: 80mm', false);
    }

    /** Cada línea gravada muestra su ITBIS (total de la línea); una exenta no; el total se mantiene. */
    public function test_el_ticket_muestra_el_itbis_por_linea_y_omite_los_exentos(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle(['subtotal' => '80.00', 'total' => '89.00']);

        DetalleVenta::create([
            'venta_id' => $venta->id,
            'producto_id' => $venta->detalles()->value('producto_id'),
            'descripcion' => 'Producto exento',
            'cantidad' => '1.000',
            'precio_unitario' => '30.00',
            'tasa_itbis' => TasaItbis::CERO,
            'itbis_monto' => '0.00',
            'subtotal' => '30.00',
        ]);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertSee('ITBIS 18%')
            ->assertSeeInOrder(['Producto ticket', 'ITBIS 18%', '9.00', 'Producto exento'])
            ->assertDontSee('ITBIS 0%')
            ->assertSee('min-height: 280px', false);
    }

    /** Con descuento global, el ticket lo muestra para que Subtotal - Descuento + ITBIS = TOTAL. */
    /**
     * Con descuento global (prorrateado en las líneas antes del ITBIS, como lo guarda
     * VentaService): la línea muestra su descuento, el subtotal es NETO (= suma de líneas) y
     * subtotal + ITBIS = TOTAL.
     */
    public function test_el_ticket_con_descuento_suma_lineas_subtotal_itbis_y_total(): void
    {
        $usuario = $this->usuarioConPermiso();
        // Bruto 50, 10% de descuento = 5, base neta 45, ITBIS 18% = 8.10, total 53.10.
        $conDescuento = $this->crearVentaConDetalle(['descuento' => '5.00', 'total_itbis' => '8.10', 'total' => '53.10']);
        $conDescuento->detalles()->update(['descuento' => '5.00', 'subtotal' => '45.00', 'itbis_monto' => '8.10']);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $conDescuento))
            ->assertOk()
            ->assertSeeInOrder(['Producto ticket', '45.00', 'Desc.', '-5.00', 'ITBIS 18%', '8.10', 'Monto bruto', '50.00', 'Descuento', '-5.00', 'Subtotal', '45.00', 'ITBIS', '8.10', 'TOTAL', '53.10']);

        $sinDescuento = $conDescuento;
        $sinDescuento->update(['descuento' => '0.00', 'total_itbis' => '9.00', 'total' => '59.00']);
        $sinDescuento->detalles()->update(['descuento' => '0.00', 'subtotal' => '50.00', 'itbis_monto' => '9.00']);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $sinDescuento))
            ->assertOk()
            ->assertDontSee('Desc.')
            ->assertDontSee('Descuento')
            ->assertSeeInOrder(['Monto bruto', '50.00', 'ITBIS', '9.00', 'TOTAL', 'RD$ 59.00']);
    }

    /** El papel de la caja, el del navegador y el PDF dicen lo mismo. */
    public function test_la_factura_lleva_todos_los_datos_en_ticket_y_en_termica(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('logos/l.png', UploadedFile::fake()->image('l.png', 600, 300)->getContent());
        $this->empresaDefault->update(['telefono' => '809-555-0100', 'whatsapp' => '829-555-0101', 'direccion' => 'Calle 1', 'logo' => 'logos/l.png', 'nombre_comercial' => 'Sabor Express']);
        $venta = $this->crearVentaConDetalle(['numero' => 123, 'itbis_18' => '9.00', 'monto_gravado_18' => '50.00', 'forma_pago' => 'efectivo', 'monto_efectivo' => '100.00', 'vuelto' => '41.00']);
        $venta = $venta->fresh();

        $debe = ['Sabor Express', 'Calle 1', 'Tel: 809-555-0100', 'WhatsApp: 829-555-0101', '000123', 'E320000000051', 'Contado', 'Peso dominicano (RD$)',
            'Monto bruto', '50.00', 'ITBIS 18%', '9.00', 'TOTAL', 'RD$ 59.00', 'Recibido', 'RD$ 100.00', 'Devuelta', 'RD$ 41.00'];
        $this->actingAs($this->usuarioConPermiso())->get(route('ventas.ticket', $venta))->assertOk()
            ->assertSeeInOrder($debe)->assertSee('class="logo"', false);

        $servicio = app(ImpresionService::class);
        $bytes = $servicio->bytesTicket($venta, AnchoPapel::MM80);
        foreach ($debe as $texto) {
            $this->assertStringContainsString($texto, $bytes);
        }
        $this->assertStringContainsString("\x1dv0", $bytes, 'Lleva el logo (GS v 0).');

        // Un archivo dañado no impide imprimir.
        Storage::disk('public')->put('logos/l.png', 'no es una imagen');
        $bytes = $servicio->bytesTicket($venta->fresh(), AnchoPapel::MM58);
        $this->assertStringNotContainsString("\x1dv0", $bytes);
        $this->assertStringContainsString('Sabor Express', $bytes);
    }

    public function test_cada_empresa_numera_sus_facturas_desde_el_uno(): void
    {
        $otra = Empresa::factory()->create();
        $nueva = fn (int $empresa) => Venta::create(['empresa_id' => $empresa, 'fecha' => now(), 'subtotal' => 1, 'total' => 1, 'estado' => EstadoVenta::EMITIDA, 'estado_fiscal' => EstadoFiscal::NO_APLICA]);

        $this->assertSame([1, 2, 1, 3], [$nueva($this->empresaDefault->id)->numero, $nueva($this->empresaDefault->id)->numero, $nueva($otra->id)->numero, $nueva($this->empresaDefault->id)->numero]);
        $this->assertSame('No. 000003', Venta::where('empresa_id', $this->empresaDefault->id)->latest('id')->first()->referencia());

        config(['respaldo.modo' => 'respaldo']);
        $this->assertNull($nueva($otra->id)->numero, 'Sin internet no numera: lo hace el VPS.');
    }

    public function test_una_venta_sin_comprobante_tambien_es_una_factura_numerada(): void
    {
        $venta = $this->crearVentaConDetalle(['tipo_comprobante' => null, 'ncf' => null, 'numero' => 7]);
        $this->empresaDefault->update(['rnc' => null]);

        $this->actingAs($this->usuarioConPermiso())->get(route('ventas.ticket', $venta))->assertOk()
            ->assertSeeInOrder(['Factura', '000007', 'Sin comprobante fiscal'])->assertDontSee('RNC:');
    }

    public function test_el_ticket_respeta_el_ancho_58mm_por_query_param(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta).'?ancho=58')
            ->assertOk()
            ->assertSee('width: 58mm', false);
    }

    public function test_el_ticket_de_una_venta_anulada_muestra_el_aviso(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle(['estado' => EstadoVenta::ANULADA]);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertSee('COMPROBANTE ANULADO');
    }

    public function test_usuario_sin_permiso_no_puede_ver_el_ticket(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $usuario = User::factory()->create();
        $usuario->assignRole('Almacenista');

        $venta = $this->crearVentaConDetalle();

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertForbidden();
    }

    /** Un e-CF firmado que la DGII aún no aceptó sale con QR y la leyenda de contingencia. */
    public function test_el_ticket_de_un_ecf_no_aceptado_lleva_qr_y_leyenda_de_contingencia(): void
    {
        QrCode::shouldReceive('format->size->margin->generate')
            ->once()->with('https://dgii.test/timbre/1')->andReturn('png');

        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();
        $venta->update(['estado_fiscal' => EstadoFiscal::PENDIENTE, 'dgii_url' => 'https://dgii.test/timbre/1', 'codigo_seguridad' => 'AbC123']);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertSee('modalidad de Contingencia')
            ->assertSee('QR del timbre fiscal');
    }

    /** Un e-CF rechazado no lleva QR. */
    public function test_el_ticket_de_un_ecf_rechazado_no_lleva_qr(): void
    {
        $usuario = $this->usuarioConPermiso();
        $venta = $this->crearVentaConDetalle();
        $venta->update(['estado_fiscal' => EstadoFiscal::RECHAZADO, 'dgii_url' => 'https://dgii.test/timbre/1', 'codigo_seguridad' => 'AbC123']);

        $this->actingAs($usuario)
            ->get(route('ventas.ticket', $venta))
            ->assertOk()
            ->assertSee('RECHAZADO')
            ->assertDontSee('QR del timbre fiscal');
    }
}
