<?php

namespace Tests\Feature;

use App\Enums\EstadoFiscal;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Jobs\EnviarEcfJob;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\Venta;
use App\Services\Dgii\DgiiGatewayInterface;
use App\Services\Dgii\EnvioEcfService;
use App\Services\Dgii\RespuestaEcf;
use App\Services\VentaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class EnvioEcfServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * VentaObserver despacha EnviarEcfJob al crear la venta y, en pruebas, la cola es 'sync'
     * (se ejecutaría de inmediato con el gateway por defecto). Estas pruebas quieren controlar
     * ellas mismas qué gateway responde qué, así que se captura el job sin dejarlo correr.
     */
    private function crearVenta(TipoComprobante $tipo = TipoComprobante::FACTURA_CONSUMO, ?string $documentoCliente = null): Venta
    {
        Queue::fake();

        SecuenciaNcf::create([
            'tipo_comprobante' => $tipo,
            'prefijo' => 'E'.$tipo->value,
            'secuencia_desde' => 1,
            'secuencia_actual' => 1,
            'secuencia_hasta' => 1000,
            'vencimiento' => now()->addYear(),
            'activa' => true,
        ]);

        $producto = Producto::create([
            'codigo' => 'ENV-'.$tipo->value,
            'nombre' => 'Producto envío',
            'tipo' => TipoProducto::PRODUCTO,
            'costo' => 50,
            'precio' => 100,
            'tasa_itbis' => TasaItbis::DIECIOCHO,
            'controla_stock' => true,
            'stock' => 10,
            'stock_minimo' => 1,
            'activo' => true,
        ]);

        $cliente = Cliente::create([
            'nombre' => 'Cliente envío',
            'documento' => $documentoCliente,
            'activo' => true,
        ]);

        return app(VentaService::class)->registrar([
            'cliente_id' => $cliente->id,
            'tipo_comprobante' => $tipo->value,
            'lineas' => [['producto_id' => $producto->id, 'cantidad' => 1]],
        ], $this->empresaDefault)->refresh();
    }

    /** Sustituye el gateway por uno que devuelve siempre la misma RespuestaEcf dada. */
    private function conGateway(RespuestaEcf $respuesta): void
    {
        $this->app->bind(DgiiGatewayInterface::class, fn () => new class($respuesta) implements DgiiGatewayInterface
        {
            public function __construct(private readonly RespuestaEcf $respuesta) {}

            public function enviar(array $ecf): RespuestaEcf
            {
                return $this->respuesta;
            }

            public function consultarEstado(string $pacId): RespuestaEcf
            {
                return $this->respuesta;
            }

            public function consultarTrack(string $pacId): RespuestaEcf
            {
                return $this->respuesta;
            }

            public function descargarXml(string $pacId): string
            {
                return '';
            }

            public function buscarContribuyente(string $valor): ?array
            {
                return null;
            }

            public function buscarCedulaJce(string $cedula): ?array
            {
                return null;
            }

            public function reenviarRecepcion(string $xml): RespuestaEcf
            {
                return $this->respuesta;
            }

            public function reenviarAprobacionComercial(string $xml): RespuestaEcf
            {
                return $this->respuesta;
            }

            public function registrarAprobacionComercial(array $datos): RespuestaEcf
            {
                return $this->respuesta;
            }
        });
    }

    public function test_respuesta_aceptada_actualiza_la_venta_con_los_datos_del_pac(): void
    {
        $venta = $this->crearVenta(documentoCliente: null);

        $this->conGateway(new RespuestaEcf(
            exito: true,
            pacId: 'PAC-1',
            estado: 'Aceptado',
            trackId: 'TRACK-1',
            codigoSeguridad: 'ABC123',
            dgiiUrl: 'https://dgii.test/timbre/1',
            xmlUrl: 'https://dgii.test/xml/1',
            responseJson: ['estado' => 'Aceptado'],
        ));

        app(EnvioEcfService::class)->enviar($venta);
        $venta->refresh();

        $this->assertSame(EstadoFiscal::ACEPTADO, $venta->estado_fiscal);
        $this->assertSame('PAC-1', $venta->pac_id);
        $this->assertSame('TRACK-1', $venta->ecf_track_id);
        $this->assertSame('ABC123', $venta->codigo_seguridad);
        $this->assertSame('https://dgii.test/timbre/1', $venta->dgii_url);
        $this->assertSame('https://dgii.test/xml/1', $venta->xml_url);
        $this->assertNotNull($venta->ecf_enviado_en);
    }

    public function test_respuesta_aceptada_guarda_fecha_firma(): void
    {
        $venta = $this->crearVenta(documentoCliente: null);

        $this->conGateway(new RespuestaEcf(
            exito: true,
            pacId: 'PAC-FF',
            estado: 'Aceptado',
            fechaFirma: '2026-11-11T10:30:00-04:00',
            responseJson: ['estado' => 'Aceptado'],
        ));

        app(EnvioEcfService::class)->enviar($venta);
        $venta->refresh();

        $this->assertNotNull($venta->ecf_fecha_firma);
        $this->assertSame('11/11/2026', $venta->ecf_fecha_firma->format('d/m/Y'));
    }

    public function test_respuesta_rechazada_del_pac_marca_la_venta_como_rechazada(): void
    {
        $venta = $this->crearVenta(documentoCliente: null);

        $this->conGateway(new RespuestaEcf(exito: true, estado: 'Rechazado', errorMessage: 'RNC inválido'));

        app(EnvioEcfService::class)->enviar($venta);

        $this->assertSame(EstadoFiscal::RECHAZADO, $venta->refresh()->estado_fiscal);
    }

    public function test_respuesta_en_proceso_del_pac_deja_la_venta_en_proceso(): void
    {
        $venta = $this->crearVenta(documentoCliente: null);

        $this->conGateway(new RespuestaEcf(exito: true, estado: 'En Proceso'));

        app(EnvioEcfService::class)->enviar($venta);

        $this->assertSame(EstadoFiscal::EN_PROCESO, $venta->refresh()->estado_fiscal);
    }

    /** Consumo (32) por debajo del umbral: el PAC lo convierte a RFCE — es una aceptación, no un error. */
    public function test_respuesta_rfce_del_pac_se_mapea_como_estado_final_de_aceptacion(): void
    {
        $venta = $this->crearVenta(documentoCliente: null);

        $this->conGateway(new RespuestaEcf(exito: true, estado: 'RFCE'));

        $respuesta = app(EnvioEcfService::class)->enviar($venta);
        $venta->refresh();

        $this->assertTrue($respuesta->exito);
        $this->assertSame(EstadoFiscal::RFCE, $venta->estado_fiscal);
    }

    public function test_error_de_red_deja_la_venta_pendiente_con_el_motivo_guardado(): void
    {
        $venta = $this->crearVenta(documentoCliente: null);

        $this->conGateway(new RespuestaEcf(exito: false, errorMessage: 'No se pudo conectar con el PAC.'));

        $respuesta = app(EnvioEcfService::class)->enviar($venta);
        $venta->refresh();

        $this->assertFalse($respuesta->exito);
        $this->assertSame(EstadoFiscal::PENDIENTE, $venta->estado_fiscal);
        $this->assertSame('No se pudo conectar con el PAC.', $venta->ecf_respuesta['error']);
    }

    public function test_sin_dgii_base_url_rechaza_con_motivo_claro(): void
    {
        $this->empresaDefault->config()->update(['dgii_base_url' => '']);

        $venta = $this->crearVenta(documentoCliente: null);

        $respuesta = app(EnvioEcfService::class)->enviar($venta);

        $this->assertFalse($respuesta->exito);
        $this->assertSame(EstadoFiscal::RECHAZADO, $venta->refresh()->estado_fiscal);
        $this->assertStringContainsString('URL del PAC', $respuesta->errorMessage);
    }

    public function test_falta_de_rnc_en_credito_fiscal_rechaza_sin_llamar_al_gateway(): void
    {
        // VentaService::registrar() ya exige RNC para el 31 al cobrar; se crea con uno válido y
        // se le quita después, para probar la defensa "en profundidad" del builder ante una
        // venta que de algún modo (edición posterior del cliente, dato legado) llega sin RNC.
        $venta = $this->crearVenta(TipoComprobante::FACTURA_CREDITO_FISCAL, documentoCliente: '130000000');
        $venta->cliente->update(['documento' => null]);

        $this->app->bind(DgiiGatewayInterface::class, fn () => new class implements DgiiGatewayInterface
        {
            public function enviar(array $ecf): RespuestaEcf
            {
                throw new \RuntimeException('No debería llamarse al gateway si el e-CF es inválido.');
            }

            public function consultarEstado(string $pacId): RespuestaEcf
            {
                throw new \RuntimeException('no usado');
            }

            public function consultarTrack(string $pacId): RespuestaEcf
            {
                throw new \RuntimeException('no usado');
            }

            public function descargarXml(string $pacId): string
            {
                throw new \RuntimeException('no usado');
            }

            public function buscarContribuyente(string $valor): ?array
            {
                throw new \RuntimeException('no usado');
            }

            public function buscarCedulaJce(string $cedula): ?array
            {
                throw new \RuntimeException('no usado');
            }

            public function reenviarRecepcion(string $xml): RespuestaEcf
            {
                throw new \RuntimeException('no usado');
            }

            public function reenviarAprobacionComercial(string $xml): RespuestaEcf
            {
                throw new \RuntimeException('no usado');
            }

            public function registrarAprobacionComercial(array $datos): RespuestaEcf
            {
                throw new \RuntimeException('no usado');
            }
        });

        app(EnvioEcfService::class)->enviar($venta);

        $venta->refresh();
        $this->assertSame(EstadoFiscal::RECHAZADO, $venta->estado_fiscal);
        $this->assertStringContainsString('RNC', $venta->ecf_respuesta['error']);
    }

    public function test_sin_api_key_del_pac_rechaza_con_motivo_claro(): void
    {
        $this->empresaDefault->config()->update(['dgii_api_key' => null]);

        $venta = $this->crearVenta(documentoCliente: null);

        $respuesta = app(EnvioEcfService::class)->enviar($venta);

        $this->assertFalse($respuesta->exito);
        $this->assertSame(EstadoFiscal::RECHAZADO, $venta->refresh()->estado_fiscal);
        $this->assertStringContainsString('API Key del PAC', $respuesta->errorMessage);
    }

    #[TestWith(['EN_COLA'])]
    #[TestWith(['ENVIANDO_A_DGII'])]
    #[TestWith(['REINTENTO_EN_COLA'])]
    #[TestWith(['PENDIENTE_ENVIO_AL_SERVICIO_DGII'])]
    public function test_en_cola_del_proveedor_se_consulta_y_no_se_reenvia(string $estado): void
    {
        $venta = $this->crearVenta();
        $this->conGateway(new RespuestaEcf(exito: true, pacId: '77', estado: $estado));

        app(EnvioEcfService::class)->enviar($venta);

        $this->assertSame(EstadoFiscal::EN_PROCESO, $venta->refresh()->estado_fiscal);
        $this->assertFalse(EnviarEcfJob::puedeEnviarse($venta));
    }

    /** Refrescar sin internet volvía PENDIENTE una factura aceptada y se mandaba otra vez. */
    public function test_un_fallo_al_consultar_no_cambia_el_estado(): void
    {
        $venta = $this->crearVenta();
        $venta->update(['estado_fiscal' => EstadoFiscal::ACEPTADO, 'pac_id' => '77', 'ecf_respuesta' => ['estado' => 'Aceptado']]);
        $this->conGateway(new RespuestaEcf(exito: false, errorMessage: 'No se pudo conectar con el PAC.'));

        app(EnvioEcfService::class)->refrescarEstado($venta);

        $this->assertSame(EstadoFiscal::ACEPTADO, $venta->refresh()->estado_fiscal);
        $this->assertSame(['estado' => 'Aceptado'], $venta->ecf_respuesta);
    }

    public function test_datos_no_aceptados_quedan_rechazados_y_se_pueden_corregir(): void
    {
        $venta = $this->crearVenta();
        $this->conGateway(new RespuestaEcf(exito: false, errorMessage: 'RNC inválido', datosInvalidos: true));

        app(EnvioEcfService::class)->enviar($venta);

        $this->assertSame(EstadoFiscal::RECHAZADO, $venta->refresh()->estado_fiscal);
        $this->assertSame('RNC inválido', $venta->ecf_respuesta['error']);
        $this->assertTrue(EnviarEcfJob::puedeEnviarse($venta));
    }

    /** El proveedor numera él: la venta queda con el e-NCF que se firmó, e intercambia con la que aún no ha salido. */
    public function test_la_venta_toma_el_e_ncf_que_firmo_el_proveedor(): void
    {
        $primera = $this->crearVenta();
        $segunda = app(VentaService::class)->registrar([
            'tipo_comprobante' => '32', 'lineas' => [['producto_id' => Producto::sole()->id, 'cantidad' => 1]],
        ], $this->empresaDefault)->refresh();
        [$n1, $n2] = [$primera->ncf, $segunda->ncf];

        $this->conGateway(new RespuestaEcf(exito: true, pacId: 'b', encf: $n1, estado: 'Aceptado'));
        app(EnvioEcfService::class)->enviar($segunda);
        $this->assertSame([$n2, $n1], [$primera->refresh()->ncf, $segunda->refresh()->ncf]);

        // Un número que nadie tiene: se toma tal cual.
        $this->conGateway(new RespuestaEcf(exito: true, pacId: 'a', encf: 'E320000000077', estado: 'Aceptado'));
        app(EnvioEcfService::class)->enviar($primera);
        $this->assertSame('E320000000077', $primera->refresh()->ncf);
        $this->assertEquals(78, SecuenciaNcf::sole()->secuencia_actual);
    }

    public function test_no_quita_el_numero_a_una_venta_ya_enviada(): void
    {
        $primera = $this->crearVenta();
        $primera->update(['pac_id' => 'a']);
        $segunda = app(VentaService::class)->registrar([
            'tipo_comprobante' => '32', 'lineas' => [['producto_id' => Producto::sole()->id, 'cantidad' => 1]],
        ], $this->empresaDefault)->refresh();
        [$n1, $n2] = [$primera->ncf, $segunda->ncf];

        $this->conGateway(new RespuestaEcf(exito: true, pacId: 'b', encf: $n1, estado: 'Aceptado'));
        app(EnvioEcfService::class)->enviar($segunda);

        $this->assertSame([$n1, $n2], [$primera->refresh()->ncf, $segunda->refresh()->ncf]);
    }
}
