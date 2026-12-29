<?php

namespace Tests\Feature;

use App\Enums\AnchoPapel;
use App\Enums\EstadoFiscal;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\Venta;
use App\Services\Dgii\EcfBuilder;
use App\Services\VentaService;
use App\Support\FacturaImpresa;
use App\Support\RepresentacionImpresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Representación impresa del e-CF según el Informe Técnico e-CF de la DGII (sección 18). */
class RepresentacionImpresaTest extends TestCase
{
    use RefreshDatabase;

    private function secuencia(TipoComprobante $tipo): void
    {
        SecuenciaNcf::create([
            'tipo_comprobante' => $tipo, 'prefijo' => 'E'.$tipo->value,
            'secuencia_desde' => 1, 'secuencia_actual' => 1, 'secuencia_hasta' => 100,
            'vencimiento' => '2027-12-31', 'activa' => true,
        ]);
    }

    private function venta(TipoComprobante $tipo, TasaItbis $tasa = TasaItbis::DIECIOCHO): Venta
    {
        Queue::fake();
        $this->secuencia($tipo);

        $producto = Producto::create([
            'codigo' => 'RI-1', 'nombre' => 'Producto RI', 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 50, 'precio' => 100, 'tasa_itbis' => $tasa, 'controla_stock' => false,
            'stock' => 0, 'stock_minimo' => 0, 'activo' => true,
        ]);
        $cliente = Cliente::create(['nombre' => 'Comprador RI SRL', 'documento' => '101672919', 'activo' => true]);

        return app(VentaService::class)->registrar([
            'tipo_comprobante' => $tipo->value, 'cliente_id' => $cliente->id,
            'lineas' => [['producto_id' => $producto->id, 'cantidad' => 1]],
        ], $this->empresaDefault)->refresh();
    }

    public function test_el_pdf_y_el_ticket_llevan_lo_que_pide_la_dgii(): void
    {
        $this->empresaDefault->update(['municipio' => 'Santiago de los Caballeros', 'provincia' => 'Santiago']);
        $venta = $this->venta(TipoComprobante::FACTURA_CREDITO_FISCAL, TasaItbis::EXENTO);
        $venta->update(['codigo_seguridad' => 'Xy34Zw', 'dgii_url' => 'https://ecf.dgii.gov.do/x', 'ecf_fecha_firma' => '2026-11-25 08:09:10', 'estado_fiscal' => EstadoFiscal::ACEPTADO]);
        $venta = $venta->fresh()->load('detalles.producto', 'cliente');

        foreach (['ventas.comprobante', 'ventas.ticket'] as $vista) {
            $html = view($vista, ['venta' => $venta, 'empresa' => $venta->empresa, 'qrTimbre' => RepresentacionImpresa::qrSrc($venta), 'logo' => null, 'anchoPapel' => AnchoPapel::MM80])->render();

            foreach (['Factura de Crédito Fiscal Electrónica', $venta->ncf, '31-12-2027', 'Santiago de los Caballeros, Santiago',
                'E Producto RI', 'Subtotal exento', 'Total ITBIS', 'Xy34Zw', '25-11-2026 08:09:10', 'data:image/'] as $esperado) {
                $this->assertStringContainsStringIgnoringCase($esperado, $html, "{$vista}: {$esperado}");
            }
        }
    }

    public function test_la_nota_de_credito_dice_que_modifica_y_no_lleva_formas_de_pago(): void
    {
        $original = $this->venta(TipoComprobante::FACTURA_CREDITO_FISCAL);
        $original->update(['estado_fiscal' => EstadoFiscal::ACEPTADO]);
        $this->secuencia(TipoComprobante::NOTA_CREDITO);

        app(VentaService::class)->anular($original->refresh(), 'Devolución total');
        $nota = Venta::where('venta_modificada_id', $original->id)->firstOrFail();

        $this->assertSame('Nota de Crédito Electrónica', FacturaImpresa::titulo($nota));
        $datos = FacturaImpresa::datos($nota);
        $this->assertSame($original->ncf, $datos['e-NCF modificado']);
        $this->assertSame('Anula el NCF modificado', $datos['Motivo']);
        $this->assertArrayNotHasKey('Fecha vencimiento', array_filter($datos));
        $this->assertArrayNotHasKey('TablaFormasPago', app(EcfBuilder::class)->construir($nota)['ECF']['Encabezado']['IdDoc']);
    }

    public function test_sin_firma_avisa_y_no_lleva_qr(): void
    {
        $venta = $this->venta(TipoComprobante::FACTURA_CONSUMO);

        $this->assertNull(RepresentacionImpresa::qrSrc($venta));
        $this->assertSame(RepresentacionImpresa::LEYENDA_SIN_FIRMA, RepresentacionImpresa::leyenda($venta));
    }

    public function test_el_impreso_espera_a_que_el_ecf_quede_firmado(): void
    {
        $venta = $this->venta(TipoComprobante::FACTURA_CONSUMO);

        $inicio = microtime(true);
        RepresentacionImpresa::esperarFirma($venta, 0.5);
        $this->assertNull($venta->codigo_seguridad);
        $this->assertLessThan(2, microtime(true) - $inicio);

        Venta::whereKey($venta->id)->update(['codigo_seguridad' => 'Qw12Er', 'dgii_url' => 'https://ecf.dgii.gov.do/x']);
        RepresentacionImpresa::esperarFirma($venta, 0.5);
        $this->assertSame('Qw12Er', $venta->codigo_seguridad);
    }
}
