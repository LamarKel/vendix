<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente mínimo del protocolo S3 (Cloudflare R2, DigitalOcean Spaces, Backblaze...): subir, bajar,
 * listar y borrar en UN bucket, con firma AWS Signature V4. Evita traer el SDK de Amazon completo.
 */
final class AlmacenS3
{
    private const VACIO = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function __construct(
        private readonly string $endpoint,
        private readonly string $bucket,
        private readonly string $llave,
        #[\SensitiveParameter] private readonly string $secreto,
        private readonly string $region = 'auto',
    ) {}

    public function subir(string $clave, string $archivo): void
    {
        $flujo = fopen($archivo, 'rb') ?: throw new RuntimeException('No se pudo leer '.basename($archivo).'.');

        try {
            $this->pedir('PUT', $clave, hash: (string) hash_file('sha256', $archivo), cuerpo: $flujo, largo: (int) filesize($archivo));
        } finally {
            is_resource($flujo) && fclose($flujo);
        }
    }

    public function bajar(string $clave, string $destino): void
    {
        try {
            $this->pedir('GET', $clave, destino: $destino);
        } catch (RuntimeException $e) {
            @unlink($destino);

            throw $e;
        }
    }

    public function borrar(string $clave): void
    {
        $this->pedir('DELETE', $clave);
    }

    /** @return array<string, int> clave => tamaño en bytes */
    public function listar(string $prefijo): array
    {
        $todo = [];
        $sigue = null;

        do {
            $xml = simplexml_load_string($this->pedir('GET', '', array_filter([
                'continuation-token' => $sigue,
                'list-type' => '2',
                'prefix' => $prefijo,
            ], filled(...)))->body());

            if ($xml === false) {
                throw new RuntimeException('El almacenamiento respondió algo que no se entiende.');
            }

            foreach ($xml->Contents as $objeto) {
                $todo[(string) $objeto->Key] = (int) $objeto->Size;
            }

            $sigue = (string) $xml->IsTruncated === 'true' ? (string) $xml->NextContinuationToken : null;
        } while (filled($sigue));

        return $todo;
    }

    /**
     * Cabeceras firmadas. Pública para poder compararla con los ejemplos de Amazon.
     *
     * @param  array<string, string>  $consulta
     * @return array<string, string>
     */
    public function firmar(string $metodo, string $ruta, array $consulta, string $hash, CarbonImmutable $momento): array
    {
        $fecha = $momento->utc()->format('Ymd\THis\Z');
        $dia = substr($fecha, 0, 8);
        $alcance = "{$dia}/{$this->region}/s3/aws4_request";
        $cabeceras = ['host' => $this->host(), 'x-amz-content-sha256' => $hash, 'x-amz-date' => $fecha];
        $nombres = implode(';', array_keys($cabeceras));

        $canonica = implode("\n", [
            $metodo,
            $ruta,
            self::consulta($consulta),
            implode('', array_map(fn (string $n, string $v) => "{$n}:{$v}\n", array_keys($cabeceras), $cabeceras)),
            $nombres,
            $hash,
        ]);

        $clave = 'AWS4'.$this->secreto;
        foreach ([$dia, $this->region, 's3', 'aws4_request'] as $parte) {
            $clave = hash_hmac('sha256', $parte, $clave, true);
        }

        $firma = hash_hmac('sha256', "AWS4-HMAC-SHA256\n{$fecha}\n{$alcance}\n".hash('sha256', $canonica), $clave);

        return [
            'x-amz-content-sha256' => $hash,
            'x-amz-date' => $fecha,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$this->llave}/{$alcance}, SignedHeaders={$nombres}, Signature={$firma}",
        ];
    }

    /**
     * @param  array<string, string>  $consulta
     * @param  resource|null  $cuerpo
     */
    private function pedir(string $metodo, string $clave, array $consulta = [], string $hash = self::VACIO, $cuerpo = null, int $largo = 0, ?string $destino = null): Response
    {
        $ruta = '/'.rawurlencode($this->bucket).($clave === '' ? '' : '/'.implode('/', array_map(rawurlencode(...), explode('/', $clave))));
        $url = rtrim($this->endpoint, '/').$ruta.($consulta === [] ? '' : '?'.self::consulta($consulta));

        $peticion = Http::withHeaders($this->firmar($metodo, $ruta, $consulta, $hash, CarbonImmutable::now()))
            ->connectTimeout(15)->timeout(1800);

        if ($cuerpo !== null) {
            $peticion = $peticion->withHeaders(['Content-Length' => (string) $largo])->withBody(Utils::streamFor($cuerpo), 'application/octet-stream');
        }

        if ($destino !== null) {
            $peticion = $peticion->sink($destino);
        }

        try {
            $respuesta = $peticion->send($metodo, $url);
        } catch (ConnectionException) {
            throw new RuntimeException('No se pudo conectar con el almacenamiento. Revise la dirección y el internet del servidor.');
        }

        if ($respuesta->failed()) {
            throw new RuntimeException(match ($respuesta->status()) {
                401, 403 => 'El almacenamiento no aceptó la llave: revise el Access Key ID, el Secret y que la llave tenga permiso de leer y escribir en ese bucket.',
                404 => $clave === '' || $metodo === 'PUT' ? "No existe el bucket «{$this->bucket}» en esa cuenta." : 'Ese archivo ya no está en el almacenamiento.',
                default => 'El almacenamiento respondió con error '.$respuesta->status().'.',
            });
        }

        return $respuesta;
    }

    private function host(): string
    {
        $partes = parse_url($this->endpoint);

        return ($partes['host'] ?? '').(isset($partes['port']) ? ':'.$partes['port'] : '');
    }

    /** @param array<string, string> $consulta */
    private static function consulta(array $consulta): string
    {
        ksort($consulta);

        return implode('&', array_map(fn (string $n, string $v) => rawurlencode($n).'='.rawurlencode($v), array_keys($consulta), $consulta));
    }
}
