<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\AlmacenS3;
use App\Support\CifradoArchivo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Respaldo FUERA del servidor (Cloudflare R2 o cualquier S3). Los archivos salen cifrados con
 * RESPALDO_CLAVE, que también debe estar guardada en otro lado: sin ella no se pueden abrir.
 */
class RespaldoNubeService
{
    private const EXTENSION = '.cifrado';

    /** Aunque estén vencidos, estos nunca se borran: si el respaldo lleva meses fallando, es lo único que hay. */
    private const MINIMO_QUE_QUEDA = 3;

    public function __construct(private readonly RespaldoService $respaldos) {}

    public function configurado(): bool
    {
        $c = $this->config();

        return filled($c['endpoint']) && filled($c['bucket']) && filled($c['llave']) && filled($c['secreto']) && filled($c['clave']);
    }

    /**
     * @param  array<string>  $archivos  volcado y zip que dejó RespaldoService
     *
     * @throws RuntimeException si no subió todo (queda anotado en el estado)
     */
    public function subir(array $archivos): void
    {
        try {
            // El volcado de último: si está en la nube, el respaldo está entero.
            usort($archivos, fn (string $a, string $b) => str_ends_with($a, '.dump') <=> str_ends_with($b, '.dump'));

            foreach ($archivos as $archivo) {
                $cifrado = $archivo.self::EXTENSION;

                try {
                    CifradoArchivo::cifrar($archivo, $cifrado, (string) $this->config()['clave']);
                    $this->almacen()->subir($this->carpeta().basename($cifrado), $cifrado);
                } finally {
                    @unlink($cifrado);
                }
            }
        } catch (Throwable $e) {
            $this->anotar(['fallo_en' => now()->toIso8601String(), 'error' => $e->getMessage(), 'pendientes' => array_map(basename(...), $archivos)]);

            throw new RuntimeException($e->getMessage(), previous: $e);
        }

        $this->anotar(['subido_en' => now()->toIso8601String(), 'fallo_en' => null, 'error' => null, 'pendientes' => []]);
    }

    /** Vuelve a intentar lo que no subió. @return bool si había algo que subir */
    public function reintentar(): bool
    {
        $pendientes = array_filter(
            array_map(fn (string $n) => $this->respaldos->directorio().DIRECTORY_SEPARATOR.basename($n), $this->estado()['pendientes']),
            is_file(...),
        );

        if (! $this->configurado() || $pendientes === []) {
            return false;
        }

        $this->subir(array_values($pendientes));

        return true;
    }

    /** @return array<string, array{fecha: CarbonImmutable, tamano: int, base: string, archivos: ?string}> del más nuevo al más viejo */
    public function listar(): array
    {
        $objetos = $this->almacen()->listar($this->carpeta());
        $respaldos = [];

        foreach ($objetos as $clave => $tamano) {
            if (preg_match('#/(erp-(\d{8}-\d{6}))\.dump\.cifrado$#', $clave, $m) !== 1) {
                continue;
            }

            $zip = substr($clave, 0, -strlen('.dump'.self::EXTENSION)).'-archivos.zip'.self::EXTENSION;
            $respaldos[$m[1]] = [
                'fecha' => CarbonImmutable::createFromFormat('Ymd-His', $m[2], config('app.timezone')),
                'tamano' => $tamano + ($objetos[$zip] ?? 0),
                'base' => $clave,
                'archivos' => isset($objetos[$zip]) ? $zip : null,
            ];
        }

        krsort($respaldos);

        return $respaldos;
    }

    /**
     * Baja y descifra un respaldo.
     *
     * @return array{base: string, archivos: ?string}
     */
    public function bajar(string $nombre, string $directorio): array
    {
        $respaldo = $this->listar()[$nombre] ?? throw new RuntimeException("No hay un respaldo «{$nombre}» en la nube.");
        File::ensureDirectoryExists($directorio, 0700);

        $traer = function (string $clave) use ($directorio): string {
            $cifrado = $directorio.DIRECTORY_SEPARATOR.basename($clave);
            $abierto = substr($cifrado, 0, -strlen(self::EXTENSION));

            try {
                $this->almacen()->bajar($clave, $cifrado);
                CifradoArchivo::descifrar($cifrado, $abierto, (string) $this->config()['clave']);
            } finally {
                @unlink($cifrado);
            }

            return $abierto;
        };

        return ['base' => $traer($respaldo['base']), 'archivos' => $respaldo['archivos'] === null ? null : $traer($respaldo['archivos'])];
    }

    /** Borra de la nube lo más viejo que la retención. Nunca los últimos. */
    public function depurar(): int
    {
        $limite = now()->subDays(max(1, (int) $this->config()['retencion_dias']));
        $viejos = array_filter(array_slice($this->listar(), self::MINIMO_QUE_QUEDA), fn (array $r) => $r['fecha']->lessThan($limite));

        foreach ($viejos as $r) {
            foreach (array_filter([$r['base'], $r['archivos']]) as $clave) {
                $this->almacen()->borrar($clave);
            }
        }

        return count($viejos);
    }

    /** Sube, lee y borra un archivito, para saber si la llave sirve antes de confiarse. */
    public function probar(): void
    {
        $prueba = (string) tempnam(sys_get_temp_dir(), 'vdx');
        $vuelta = $prueba.'.vuelta';
        $clave = $this->carpeta().'prueba-'.bin2hex(random_bytes(4)).'.txt';
        file_put_contents($prueba, $texto = 'Prueba de Vendix '.now()->toDateTimeString());

        try {
            $this->almacen()->subir($clave, $prueba);
            $this->almacen()->bajar($clave, $vuelta);

            if (file_get_contents($vuelta) !== $texto) {
                throw new RuntimeException('Lo que se bajó no es igual a lo que se subió.');
            }

            $this->almacen()->borrar($clave);
        } finally {
            @unlink($prueba);
            @unlink($vuelta);
        }
    }

    /** @return array{subido_en: ?string, fallo_en: ?string, error: ?string, pendientes: list<string>} */
    public function estado(): array
    {
        $guardado = is_file($this->archivoDeEstado()) ? json_decode((string) file_get_contents($this->archivoDeEstado()), true) : null;

        return [...['subido_en' => null, 'fallo_en' => null, 'error' => null, 'pendientes' => []], ...(is_array($guardado) ? $guardado : [])];
    }

    /** Lo que hay que decirle al super-admin; null si todo va bien. */
    public function alerta(): ?string
    {
        if (config('respaldo.modo') === 'respaldo' || ! config('instalacion.respaldo.activo')) {
            return null;
        }

        if (! $this->configurado()) {
            return app()->isProduction() && blank(config('instalacion.respaldo.copia_directorio'))
                ? 'El respaldo se guarda solo en este servidor: si se pierde, se pierde todo. Corra scripts/configurar-respaldo.sh.' : null;
        }

        $estado = $this->estado();
        $ultimo = $estado['subido_en'] === null ? null : CarbonImmutable::parse($estado['subido_en']);

        if ($ultimo !== null && $ultimo->greaterThan(now()->subHours(26))) {
            return null;
        }

        return ($ultimo === null ? 'Todavía no ha subido ningún respaldo a la nube.' : 'El último respaldo en la nube es del '.$ultimo->format('d/m/Y h:i A').'.')
            .($estado['error'] ? ' '.$estado['error'] : ' Revise que el servidor esté corriendo el programador (cron).');
    }

    /** @param array<string, mixed> $cambios */
    private function anotar(array $cambios): void
    {
        File::ensureDirectoryExists($this->respaldos->directorio());
        file_put_contents($this->archivoDeEstado(), json_encode([...$this->estado(), ...$cambios], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    private function archivoDeEstado(): string
    {
        return $this->respaldos->directorio().DIRECTORY_SEPARATOR.'nube.json';
    }

    private function carpeta(): string
    {
        return trim((string) ($this->config()['carpeta'] ?: 'vendix'), '/').'/';
    }

    private function almacen(): AlmacenS3
    {
        $c = $this->config();

        return new AlmacenS3((string) $c['endpoint'], (string) $c['bucket'], (string) $c['llave'], (string) $c['secreto'], (string) ($c['region'] ?: 'auto'));
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return (array) config('instalacion.respaldo.nube');
    }
}
