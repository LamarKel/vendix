<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RespaldoNubeService;
use App\Services\RespaldoService;
use App\Services\RestauracionService;
use App\Support\ArchivoEnv;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Trae un respaldo de la nube (o uno de este servidor) y lo restaura. Se usa por medio de
 * scripts/probar-respaldo.sh (en una base aparte, sin tocar nada) y scripts/restaurar-respaldo.sh.
 */
class RestaurarRespaldoCommand extends Command
{
    protected $signature = 'erp:restaurar
        {--base= : Restaurar en otra base de datos ya creada, solo para probar}
        {--respaldo= : Nombre del respaldo (erp-AAAAMMDD-HHMMSS); sin esto pregunta, o usa el último al probar}
        {--local : Usar los respaldos de este servidor en vez de los de la nube}
        {--listar : Solo enseñar los que hay}';

    protected $description = 'Restaura un respaldo de la nube o de este servidor';

    public function handle(RespaldoNubeService $nube, RespaldoService $respaldos, RestauracionService $restauracion): int
    {
        $temporal = $respaldos->directorio().DIRECTORY_SEPARATOR.'restaurar-'.bin2hex(random_bytes(4));

        $cambio = false;

        try {
            $hay = $this->option('local') ? $this->locales($respaldos->directorio()) : $this->deLaNube($nube);

            if ($hay === []) {
                $this->error('No hay respaldos.');

                return self::FAILURE;
            }

            if ($this->option('listar')) {
                $this->table(['Respaldo', 'Fecha', 'Tamaño'], array_map(fn (string $n, array $r) => [$n, ...$r], array_keys($hay), $hay));

                return self::SUCCESS;
            }

            $propia = (string) DB::connection()->getDatabaseName();
            $base = (string) ($this->option('base') ?: $propia);
            $real = $base === $propia;
            $nombre = $this->option('respaldo') ?? ($real
                ? $this->choice('¿Cuál?', array_map(fn (string $n, array $r) => "{$n}  ({$r[0]}, {$r[1]})", array_keys($hay), $hay), 0)
                : array_key_first($hay));
            $nombre = explode(' ', (string) $nombre)[0];

            if (! isset($hay[$nombre])) {
                $this->error("No hay un respaldo «{$nombre}». Véalos con --listar.");

                return self::FAILURE;
            }

            if ($real) {
                $this->warn("Se va a REEMPLAZAR todo lo que tiene este servidor por el respaldo del {$hay[$nombre][0]}.");
                $this->warn('Lo vendido después de esa hora no estará.');

                if ($this->ask('Escriba RESTAURAR para seguir') !== 'RESTAURAR') {
                    $this->line('No se hizo nada.');

                    return self::FAILURE;
                }

                $this->guardarLoDeAhora($respaldos);
            }

            $this->line('Trayendo el respaldo...');
            $archivos = $this->option('local') ? $this->abrirLocal($respaldos->directorio(), $nombre) : $nube->bajar($nombre, $temporal);

            $this->line('Restaurando la base de datos...');
            $restauracion->base($archivos['base'], $base);
            $cambio = $real;
            $clave = $archivos['archivos'] === null ? null : $restauracion->claveDeLaApp($archivos['archivos']);

            if ($real) {
                if ($archivos['archivos'] !== null) {
                    $this->info('Archivos recuperados: '.$restauracion->archivos($archivos['archivos'], base_path()));
                }

                if ($clave !== null) {
                    ArchivoEnv::escribir(base_path('.env'), ['APP_KEY' => $clave]);
                }
            }

            if ($clave === null) {
                $this->warn('El respaldo no trae la APP_KEY: las claves del e-CF y del correo habrá que escribirlas de nuevo.');
            }

            $this->table(['Lo que tiene el respaldo', ''], collect($restauracion->resumen($base))->map(fn ($v, $k) => [$k, $v])->values()->all());
            $this->info($real ? 'Restaurado.' : "El respaldo del {$hay[$nombre][0]} abre y se restaura bien.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            $this->line($cambio ? 'La base de datos SÍ se restauró; faltó lo que dice el error.' : 'Los datos no cambiaron.');

            return self::FAILURE;
        } finally {
            File::deleteDirectory($temporal);
        }
    }

    /** Por si se restauró el que no era. */
    private function guardarLoDeAhora(RespaldoService $respaldos): void
    {
        try {
            $this->info('Antes de empezar, lo de ahora quedó en '.$respaldos->crear()['base']);
        } catch (Throwable $e) {
            if (! $this->confirm('No se pudo guardar lo que hay ahora ('.$e->getMessage().'). ¿Seguir de todos modos?')) {
                throw $e;
            }
        }
    }

    /** @return array<string, array{string, string}> nombre => [fecha, tamaño] */
    private function deLaNube(RespaldoNubeService $nube): array
    {
        if (! $nube->configurado()) {
            throw new \RuntimeException('La nube no está configurada: corra scripts/configurar-respaldo.sh, o use --local.');
        }

        return array_map(fn (array $r) => [$r['fecha']->format('d/m/Y h:i A'), self::tamano($r['tamano'])], $nube->listar());
    }

    /** @return array<string, array{string, string}> */
    private function locales(string $directorio): array
    {
        $hay = [];
        foreach (glob($directorio.DIRECTORY_SEPARATOR.'erp-*.dump') ?: [] as $volcado) {
            $hay[basename($volcado, '.dump')] = [date('d/m/Y h:i A', (int) filemtime($volcado)), self::tamano((int) filesize($volcado))];
        }
        krsort($hay);

        return $hay;
    }

    /** @return array{base: string, archivos: ?string} */
    private function abrirLocal(string $directorio, string $nombre): array
    {
        $zip = $directorio.DIRECTORY_SEPARATOR.$nombre.'-archivos.zip';

        return ['base' => $directorio.DIRECTORY_SEPARATOR.$nombre.'.dump', 'archivos' => is_file($zip) ? $zip : null];
    }

    private static function tamano(int $bytes): string
    {
        return $bytes < 1048576 ? max(1, intdiv($bytes, 1024)).' KB' : number_format($bytes / 1048576, 1).' MB';
    }
}
