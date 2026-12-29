<?php

namespace Tests\Feature;

use App\Enums\AmbienteEcf;
use App\Models\Empresa;
use App\Services\Dgii\DgiiGatewayFactory;
use App\Services\Dgii\DgiiGatewayInterface;
use App\Services\Dgii\EcfPlatformGateway;
use App\Services\Dgii\FakeGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class DgiiGatewayTest extends TestCase
{
    use RefreshDatabase;

    /** EcfPlatformGateway ya no se resuelve del contenedor: se construye para UNA empresa. */
    private function empresa(array $configuracion = []): Empresa
    {
        $empresa = $this->empresaDefault ?? Empresa::factory()->create();
        $empresa->config()->update($configuracion);

        return $empresa;
    }

    public function test_el_contenedor_resuelve_al_fake_gateway_por_defecto_en_pruebas(): void
    {
        $this->assertInstanceOf(FakeGateway::class, app(DgiiGatewayInterface::class));
    }

    public function test_fake_gateway_acepta_sin_llamar_a_la_red(): void
    {
        Http::preventStrayRequests();

        $respuesta = app(FakeGateway::class)->enviar(['encf' => 'E320000000001']);

        $this->assertTrue($respuesta->exito);
        $this->assertSame('Aceptado', $respuesta->estado);
        $this->assertSame('E320000000001', $respuesta->encf);
        $this->assertNotNull($respuesta->trackId);
        $this->assertNotNull($respuesta->dgiiUrl);
    }

    public function test_ecf_platform_gateway_no_lanza_ante_un_error_de_red_y_no_registra_la_api_key(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));
        Log::spy();

        $empresa = $this->empresa(['dgii_api_key' => 'clave-secreta-de-prueba']);

        $respuesta = (new EcfPlatformGateway($empresa))->enviar(['encf' => 'E320000000001']);

        $this->assertFalse($respuesta->exito);
        $this->assertNotNull($respuesta->errorMessage);

        Log::shouldNotHaveReceived('error', function (string $mensaje, array $contexto = []) {
            return str_contains($mensaje.json_encode($contexto), 'clave-secreta-de-prueba');
        });
    }

    public function test_ecf_platform_gateway_mapea_una_respuesta_exitosa_del_pac(): void
    {
        Http::fake(['*' => Http::response([
            'pacId' => 'PAC-123',
            'encf' => 'E320000000001',
            'estado' => 'Aceptado',
            'trackId' => 'TRACK-1',
            'ambiente' => 'TesteCF',
        ], 200)]);

        $respuesta = (new EcfPlatformGateway($this->empresa()))->enviar(['encf' => 'E320000000001']);

        $this->assertTrue($respuesta->exito);
        $this->assertSame('PAC-123', $respuesta->pacId);
        $this->assertSame('Aceptado', $respuesta->estado);
        $this->assertTrue($respuesta->ambiente->esProduccion() === false);
    }

    public function test_forzar_real_en_local_usa_gateway_real_solo_con_testecf(): void
    {
        app()->detectEnvironment(fn () => 'local');
        config(['dgii.fake' => false, 'dgii.forzar_real' => true]);

        $empresa = $this->empresa(['dgii_ambiente' => AmbienteEcf::TESTECF]);
        $factory = app(DgiiGatewayFactory::class);

        $this->assertInstanceOf(EcfPlatformGateway::class, $factory->make($empresa));
    }

    public function test_forzar_real_en_local_con_ambiente_produccion_sigue_usando_fake(): void
    {
        app()->detectEnvironment(fn () => 'local');
        config(['dgii.fake' => false, 'dgii.forzar_real' => true]);

        $empresa = $this->empresa(['dgii_ambiente' => AmbienteEcf::ECF]);
        $factory = app(DgiiGatewayFactory::class);

        $this->assertInstanceOf(FakeGateway::class, $factory->make($empresa));
    }

    public function test_sin_forzar_real_en_local_siempre_usa_fake(): void
    {
        app()->detectEnvironment(fn () => 'local');
        config(['dgii.fake' => false, 'dgii.forzar_real' => false]);

        $empresa = $this->empresa(['dgii_ambiente' => AmbienteEcf::TESTECF]);
        $factory = app(DgiiGatewayFactory::class);

        $this->assertInstanceOf(FakeGateway::class, $factory->make($empresa));
    }

    private function ecf(): array
    {
        return ['ECF' => ['Encabezado' => ['IdDoc' => ['eNCF' => 'E320000000001'], 'Totales' => ['MontoTotal' => '118.00']]]];
    }

    /** Se cortó la respuesta pero el proveedor sí lo recibió: se toma el suyo, no se da por no enviado. */
    public function test_si_el_envio_falla_busca_si_el_proveedor_ya_tiene_el_e_ncf(): void
    {
        $empresa = $this->empresa(['dgii_ambiente' => AmbienteEcf::TESTECF]);
        Http::fake([
            '*/ecf/send' => Http::response(['error' => 'ya existe'], 409),
            '*/ecf/by-encf/E320000000001' => Http::response(['id' => 77, 'encf' => 'E320000000001', 'requestJson' => json_encode($this->ecf()), 'estado' => 'EN_COLA', 'codigoSeguridad' => 'Ab12Cd']),
        ]);

        $respuesta = (new EcfPlatformGateway($empresa))->enviar($this->ecf());

        $this->assertTrue($respuesta->exito);
        $this->assertSame('77', $respuesta->pacId);
        $this->assertSame('Ab12Cd', $respuesta->codigoSeguridad);
    }

    public function test_lo_que_el_proveedor_no_pudo_entregar_se_reprocesa_con_el_mismo_numero(): void
    {
        $empresa = $this->empresa(['dgii_ambiente' => AmbienteEcf::TESTECF]);
        Http::fake([
            '*/ecf/send' => Http::response(['error' => 'ya existe'], 409),
            '*/ecf/by-encf/*' => Http::response(['id' => 77, 'encf' => 'E320000000001', 'requestJson' => json_encode($this->ecf()), 'estado' => 'ERROR_AL_ENVIAR_A_DGII']),
            '*/ecf/77/reprocesar' => Http::response(['id' => 77, 'encf' => 'E320000000001', 'estado' => 'EN_COLA']),
        ]);

        $this->assertSame('EN_COLA', (new EcfPlatformGateway($empresa))->enviar($this->ecf())->estado);
    }

    public function test_si_no_lo_tiene_o_es_de_pruebas_vale_el_error_original(): void
    {
        $empresa = $this->empresa(['dgii_ambiente' => AmbienteEcf::ECF]);
        Http::fake([
            '*/ecf/send' => Http::response(['message' => 'sin servicio'], 503),
            '*/ecf/by-encf/*' => Http::response(['id' => 5, 'encf' => 'E320000000001', 'estado' => 'Aceptado', 'ambiente' => 'TesteCF']),
        ]);

        $respuesta = (new EcfPlatformGateway($empresa))->enviar($this->ecf());

        $this->assertFalse($respuesta->exito);
        $this->assertSame('sin servicio', $respuesta->errorMessage);
    }

    public function test_consulta_de_rnc_usa_el_parametro_del_proveedor(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'nombre' => 'ACME SRL', 'cedulaRnc' => '101672919'])]);

        (new EcfPlatformGateway($this->empresa()))->buscarContribuyente('101672919');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/dgii/rnc?value=101672919'));
    }

    /** Respuesta copiada de la documentación del proveedor. */
    public function test_lee_la_respuesta_real_del_proveedor(): void
    {
        Http::fake(['*' => Http::response([
            'id' => 'd3d47071-5782-4325-be7e-106c88ddbf14', 'encf' => 'E310000000015', 'estado' => 'Aceptado', 'trackId' => 'T-1',
            'codigoSeguridad' => 'cUdYgj', 'ambiente' => 'TesteCF', 'errorMessage' => null, 'requestJson' => '{}',
            'dgiiUrl' => 'https://ecf.dgii.gov.do/testecf/consultatimbre?rncemisor=1&FechaFirma=27-05-2026%2006:57:03&CodigoSeguridad=cUdYgj',
            'responseJson' => [['timestamp' => '2026-05-27T10:57:00Z', 'status' => 'DOCUMENTO_FIRMADO']],
        ])]);

        $r = (new EcfPlatformGateway($this->empresa()))->enviar($this->ecf());

        $this->assertSame('d3d47071-5782-4325-be7e-106c88ddbf14', $r->pacId);
        $this->assertSame('27-05-2026 06:57:03', $r->fechaFirma);
        $this->assertSame('DOCUMENTO_FIRMADO', $r->responseJson['eventos'][0]['status']);
        $this->assertArrayNotHasKey('requestJson', $r->responseJson);
        $this->assertArrayNotHasKey('error', $r->responseJson);
    }

    public function test_un_400_trae_el_motivo_y_no_se_da_por_error_de_red(): void
    {
        Http::fake(['*' => Http::response(['statusCode' => 400, 'error' => 'Bad Request', 'message' => "The element 'Encabezado' has invalid child", 'documentId' => 'x'], 400)]);

        $r = (new EcfPlatformGateway($this->empresa()))->enviar($this->ecf());

        $this->assertTrue($r->datosInvalidos);
        $this->assertStringContainsString('Encabezado', $r->errorMessage);
        Http::assertSentCount(1);
    }

    public function test_no_toma_el_documento_de_otra_factura_con_el_mismo_numero(): void
    {
        $otro = $this->ecf();
        $otro['ECF']['Encabezado']['Totales']['MontoTotal'] = '999.00';
        Http::fake([
            '*/ecf/send' => Http::response([], 500),
            '*/ecf/by-encf/*' => Http::response(['id' => 9, 'encf' => 'E320000000001', 'estado' => 'Aceptado', 'requestJson' => json_encode($otro)]),
        ]);

        $this->assertFalse((new EcfPlatformGateway($this->empresa()))->enviar($this->ecf())->exito);
    }
}
