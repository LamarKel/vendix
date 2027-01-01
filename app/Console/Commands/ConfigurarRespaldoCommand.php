<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\RespaldoNubeService;
use App\Support\ArchivoEnv;
use App\Support\CifradoArchivo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Pregunta los datos de Cloudflare R2, los prueba y los deja en el .env. Lo llama
 * scripts/configurar-respaldo.sh, que después refresca la configuración y hace el primer respaldo.
 */
class ConfigurarRespaldoCommand extends Command
{
    /** Ya había respaldos en esa carpeta: no se debe subir encima uno de un servidor recién instalado. */
    public const YA_HABIA = 3;

    protected $signature = 'erp:configurar-respaldo';

    protected $description = 'Configura la copia cifrada del respaldo en Cloudflare R2 (o cualquier S3)';

    public function handle(): int
    {
        $actual = (array) config('instalacion.respaldo.nube');
        $this->line('Los datos salen de Cloudflare → R2 → Overview → API Tokens → Manage. Lo que escriba en «Secret» no se ve.');

        $endpoint = self::endpoint((string) $this->ask('Dirección S3 (o el Account ID de Cloudflare)', $actual['endpoint']));
        if ($endpoint === null) {
            $this->error('Eso no parece un Account ID (32 letras y números) ni una dirección https.');

            return self::FAILURE;
        }

        $datos = [
            'endpoint' => $endpoint,
            'bucket' => trim((string) $this->ask('Nombre del bucket', $actual['bucket'])),
            'llave' => trim((string) $this->ask('Access Key ID', $actual['llave'])),
            'secreto' => trim((string) $this->secret('Secret Access Key')) ?: (string) $actual['secreto'],
            'carpeta' => trim((string) $this->ask('Carpeta de este servidor dentro del bucket',
                $actual['bucket'] ? $actual['carpeta'] : (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'vendix')), '/ '),
        ];

        if (in_array('', $datos, true)) {
            $this->error('Faltan datos. No se cambió nada.');

            return self::FAILURE;
        }

        config(['instalacion.respaldo.nube' => [...$actual, ...$datos]]);
        $nube = app(RespaldoNubeService::class);

        try {
            $this->line('Probando...');
            $nube->probar();
            $existentes = $nube->listar();
        } catch (Throwable $e) {
            $this->error($e->getMessage().' No se cambió nada.');

            return self::FAILURE;
        }

        $this->info('La llave funciona: subió, leyó y borró un archivo de prueba.');
        $clave = (string) $actual['clave'];

        if ($existentes !== []) {
            $ultimo = (string) array_key_first($existentes);
            $this->warn('En esa carpeta ya hay '.count($existentes).' respaldo(s). El último es del '.$existentes[$ultimo]['fecha']->format('d/m/Y h:i A').'.');

            if (! CifradoArchivo::claveValida($clave)) {
                $clave = trim((string) $this->secret('Escriba la clave de respaldo que guardó'));
            }

            config(['instalacion.respaldo.nube.clave' => $clave]);
            $temporal = storage_path('app/respaldos/prueba-'.bin2hex(random_bytes(4)));

            try {
                $nube->bajar($ultimo, $temporal);
            } catch (Throwable $e) {
                $this->error($e->getMessage().' No se cambió nada. Si ya no tiene la clave, use otra carpeta.');

                return self::FAILURE;
            } finally {
                File::deleteDirectory($temporal);
            }

            $this->info('La clave abre el último respaldo.');
        } elseif (! CifradoArchivo::claveValida($clave)) {
            $clave = CifradoArchivo::claveNueva();
        }

        ArchivoEnv::escribir(base_path('.env'), array_filter([
            'RESPALDO_NUBE_ENDPOINT' => $datos['endpoint'],
            'RESPALDO_NUBE_BUCKET' => $datos['bucket'],
            'RESPALDO_NUBE_LLAVE' => $datos['llave'],
            'RESPALDO_NUBE_SECRETO' => $datos['secreto'],
            'RESPALDO_NUBE_CARPETA' => $datos['carpeta'],
            'RESPALDO_CLAVE' => $clave,
            // La hora de fábrica es para una PC que de noche está apagada; un servidor respalda después del cierre.
            'RESPALDO_HORA' => config('instalacion.respaldo.hora') === '12:30' ? '04:30' : null,
        ]));

        $this->newLine();
        $this->warn('CLAVE DEL RESPALDO. Guárdela FUERA de este servidor (gestor de contraseñas o papel):');
        $this->line('    '.$clave);
        $this->warn('Sin ella nadie puede abrir los respaldos. Ni usted. No la mande por chat.');

        return $existentes === [] ? self::SUCCESS : self::YA_HABIA;
    }

    /** Acepta el Account ID solo, o la dirección con o sin el bucket al final. */
    public static function endpoint(string $texto): ?string
    {
        $texto = trim($texto);

        if (preg_match('/^[0-9a-f]{32}$/i', $texto) === 1) {
            return 'https://'.strtolower($texto).'.r2.cloudflarestorage.com';
        }

        $p = parse_url($texto);
        $local = in_array($p['host'] ?? '', ['localhost', '127.0.0.1'], true);

        return isset($p['scheme'], $p['host']) && ($p['scheme'] === 'https' || $local)
            ? $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '') : null;
    }
}
