<?php

namespace App\Services\Dgii;

use App\Enums\AmbienteEcf;
use App\Enums\CanalRecepcionEcf;
use App\Exceptions\DgiiGatewayException;
use App\Models\Empresa;
use App\Models\EmpresaConfiguracion;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Implementación real: habla con el PAC configurado en la EmpresaConfiguracion de UNA empresa
 * concreta (dgii_api_key/dgii_base_url) — nunca se resuelve como singleton del contenedor, la
 * construye DgiiGatewayFactory::make() para la empresa correcta en cada caso. Recibe la Empresa
 * completa (no solo su EmpresaConfiguracion) porque reenviarXml() necesita el RNC, que vive en
 * Empresa, no en su configuración fiscal. Los errores de red NO se lanzan aquí para enviar/
 * consultarEstado/consultarTrack: se devuelven como RespuestaEcf con exito=false para que el job
 * que orquesta el envío decida si reintenta. descargarXml y buscarContribuyente no tienen un
 * "exito" tipado en su contrato, así que ahí sí se propaga un error (DgiiGatewayException) o se
 * devuelve null, respectivamente.
 */
final class EcfPlatformGateway implements DgiiGatewayInterface
{
    private readonly EmpresaConfiguracion $configuracion;

    public function __construct(private readonly Empresa $empresa)
    {
        $this->configuracion = $empresa->config();
    }

    public function enviar(array $ecf): RespuestaEcf
    {
        $respuesta = $this->peticion(fn (PendingRequest $cliente) => $cliente->post('/ecf/send', $ecf));

        if ($respuesta->exito || $respuesta->datosInvalidos) {
            return $respuesta;
        }

        return $this->yaRecibido($ecf) ?? $respuesta;
    }

    /**
     * El envío falló, pero el proveedor puede tener ya ese e-NCF (se cortó el internet esperando la respuesta, o es un
     * reintento). Se busca por e-NCF para no mandarlo dos veces; si lo tiene y no pudo entregarlo a la DGII, se le pide
     * que lo reprocese con el mismo número. Null = no lo tiene: vale el error original.
     */
    private function yaRecibido(array $ecf): ?RespuestaEcf
    {
        $encf = (string) data_get($ecf, 'ECF.Encabezado.IdDoc.eNCF');

        if ($encf === '') {
            return null;
        }

        $previo = $this->peticion(fn (PendingRequest $cliente) => $cliente->get("/ecf/by-encf/{$encf}"));

        // Mismo e-NCF pero de las pruebas (TesteCF) no cuenta como enviado en producción.
        if (! $previo->exito || $previo->pacId === null || $previo->encf !== $encf || $previo->ambiente !== $this->configuracion->dgii_ambiente) {
            return null;
        }

        // El proveedor numera por su cuenta: ese e-NCF puede ser de otra factura. Tiene que cuadrar el total.
        if ($previo->montoTotal === null || bccomp($previo->montoTotal, (string) data_get($ecf, 'ECF.Encabezado.Totales.MontoTotal'), 2) !== 0) {
            return null;
        }

        if (! str_starts_with((string) $previo->estado, 'ERROR_AL_ENVIAR')) {
            return $previo;
        }

        $reproceso = $this->peticion(fn (PendingRequest $cliente) => $cliente->post("/ecf/{$previo->pacId}/reprocesar"));

        return $reproceso->exito && $reproceso->pacId !== null ? $reproceso : $previo;
    }

    public function consultarEstado(string $pacId): RespuestaEcf
    {
        return $this->peticion(fn (PendingRequest $cliente) => $cliente->get("/ecf/{$pacId}/status"));
    }

    public function consultarTrack(string $pacId): RespuestaEcf
    {
        return $this->peticion(fn (PendingRequest $cliente) => $cliente->get("/ecf/{$pacId}/track"));
    }

    public function descargarXml(string $pacId): string
    {
        try {
            $response = $this->cliente()->get("/ecf/{$pacId}/xml");
        } catch (Throwable $e) {
            $this->registrarFallo('descargarXml', $e);

            throw new DgiiGatewayException('No se pudo conectar con el PAC de DGII para descargar el XML del e-CF.');
        }

        if ($response->failed()) {
            throw new DgiiGatewayException("El PAC de DGII no pudo entregar el XML del e-CF {$pacId}.");
        }

        return $response->body();
    }

    public function buscarContribuyente(string $valor): ?array
    {
        try {
            $response = $this->cliente()->get('/dgii/rnc', ['value' => $valor]);
        } catch (Throwable $e) {
            $this->registrarFallo('buscarContribuyente', $e);

            return null;
        }

        return $response->successful() ? $response->json() : null;
    }

    public function buscarCedulaJce(string $cedula): ?array
    {
        try {
            $response = $this->cliente()->get('/dgii/jce', ['cedula' => $cedula]);
        } catch (Throwable $e) {
            $this->registrarFallo('buscarCedulaJce', $e);

            return null;
        }

        return $response->successful() ? $response->json() : null;
    }

    public function reenviarRecepcion(string $xml): RespuestaEcf
    {
        return $this->reenviarXml(CanalRecepcionEcf::RECEPCION, $xml);
    }

    public function reenviarAprobacionComercial(string $xml): RespuestaEcf
    {
        return $this->reenviarXml(CanalRecepcionEcf::APROBACION_COMERCIAL, $xml);
    }

    public function registrarAprobacionComercial(array $datos): RespuestaEcf
    {
        return $this->peticion(fn (PendingRequest $cliente) => $cliente->post('/aprobacion-comercial', $datos));
    }

    /** El XML se reenvía tal cual, sin transformarlo: el cuerpo del POST es el XML recibido. */
    private function reenviarXml(CanalRecepcionEcf $canal, string $xml): RespuestaEcf
    {
        return $this->peticion(fn (PendingRequest $cliente) => $cliente
            ->withBody($xml, 'application/xml')
            ->post("/{$this->empresa->rnc}/fe/{$canal->segmentoPac()}/api/ecf"));
    }

    private function peticion(\Closure $llamada): RespuestaEcf
    {
        try {
            return $this->mapearRespuesta($llamada($this->cliente()));
        } catch (Throwable $e) {
            $this->registrarFallo('peticion', $e);

            return new RespuestaEcf(
                exito: false,
                ambiente: $this->configuracion->dgii_ambiente,
                errorMessage: 'No se pudo conectar con el PAC de DGII. Se reintentará automáticamente.',
            );
        }
    }

    private function cliente(): PendingRequest
    {
        return Http::withHeaders(['X-API-Key' => $this->configuracion->dgii_api_key])
            ->baseUrl((string) $this->configuracion->dgii_base_url)
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(30);
    }

    private function mapearRespuesta(Response $response): RespuestaEcf
    {
        $json = $this->normalizar($response->json() ?? []);

        return new RespuestaEcf(
            exito: $response->successful(),
            pacId: ($id = $json['pacId'] ?? $json['id'] ?? null) === null ? null : (string) $id,
            encf: $json['encf'] ?? null,
            estado: $json['estado'] ?? null,
            trackId: $json['trackId'] ?? null,
            codigoSeguridad: $json['codigoSeguridad'] ?? null,
            dgiiUrl: $json['dgiiUrl'] ?? null,
            xmlUrl: $json['xmlUrl'] ?? null,
            ambiente: isset($json['ambiente']) ? AmbienteEcf::tryFrom($json['ambiente']) : $this->configuracion->dgii_ambiente,
            fechaFirma: $json['fechaFirma'] ?? $this->fechaFirmaDeUrl($json['dgiiUrl'] ?? null) ?? $this->extraerFechaFirmaDeEventos($json),
            errorMessage: $response->successful() ? null : ($json['error'] ?? 'El PAC de DGII rechazó la solicitud.'),
            responseJson: $json,
            datosInvalidos: in_array($response->status(), [400, 422], true),
            montoTotal: $this->montoEnviado($response->json('requestJson')),
        );
    }

    /**
     * Forma real del proveedor: el historial viene en `responseJson` y el error en `errorMessage` (documento) o `message`
     * (400). Aquí se dejan como `eventos` y `error`, que es lo que leen la venta y los avisos; `requestJson` no se guarda.
     */
    private function normalizar(array $json): array
    {
        $eventos = $json['responseJson'] ?? null;
        $eventos = is_string($eventos) ? json_decode($eventos, true) : $eventos;

        if (is_array($eventos) && ! isset($json['eventos'])) {
            $json['eventos'] = $eventos;
        }

        $error = $json['error'] ?? null;

        // En los errores HTTP `error` es genérico ("Bad Request"); el motivo está en `message`.
        foreach ([$json['errorMessage'] ?? null, $json['message'] ?? null] as $detalle) {
            if (filled($detalle)) {
                $error = is_array($detalle) ? implode('. ', array_filter($detalle, 'is_string')) : (string) $detalle;
                break;
            }
        }

        unset($json['responseJson'], $json['requestJson'], $json['error']);

        return filled($error) ? $json + ['error' => $error] : $json;
    }

    /** Total del documento que el proveedor tiene guardado (`requestJson`, texto o arreglo). */
    private function montoEnviado(mixed $enviado): ?string
    {
        $enviado = is_string($enviado) ? json_decode($enviado, true) : $enviado;
        $monto = data_get($enviado, 'ECF.Encabezado.Totales.MontoTotal');

        return is_numeric($monto) ? (string) $monto : null;
    }

    /** La fecha exacta de la firma va en el enlace del timbre; la hora del evento puede diferir en segundos. */
    private function fechaFirmaDeUrl(?string $url): ?string
    {
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $parametros);
        $fecha = array_change_key_case($parametros)['fechafirma'] ?? '';

        return is_string($fecha) && preg_match('/^\d{2}-\d{2}-\d{4} \d{2}:\d{2}:\d{2}$/', $fecha) ? $fecha : null;
    }

    private function extraerFechaFirmaDeEventos(array $json): ?string
    {
        foreach ($json['eventos'] ?? [] as $evento) {
            if (($evento['status'] ?? '') === 'DOCUMENTO_FIRMADO' && isset($evento['timestamp'])) {
                return $evento['timestamp'];
            }
        }

        return null;
    }

    /** Nunca registra la API Key: solo el nombre de la operación y la clase de la excepción. */
    private function registrarFallo(string $operacion, Throwable $e): void
    {
        Log::error('Fallo de conexión con el PAC de DGII.', [
            'operacion' => $operacion,
            'excepcion' => $e::class,
        ]);
    }
}
