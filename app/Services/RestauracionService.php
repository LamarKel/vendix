<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\ArchivoEnv;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/** Devuelve un respaldo a una base de datos. La base cambia en una sola transacción: o todo o nada. */
class RestauracionService
{
    /** Deja $base igual que el volcado: lo que tenía se borra. */
    public function base(string $volcado, string $base): void
    {
        $sql = $volcado.'.sql';

        try {
            $this->correr('pg_restore', ['--no-owner', '--no-privileges', '--file='.$sql, $volcado]);
            $this->correr('psql', [
                ...$this->conexion($base), '--no-psqlrc', '--quiet', '--single-transaction', '--set=ON_ERROR_STOP=1', '--output='.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'),
                "--command=SET lock_timeout = '60s'", '--command=SET client_min_messages = warning',
                '--command=DROP SCHEMA IF EXISTS public CASCADE', '--command=CREATE SCHEMA public', '--file='.$sql,
            ]);
        } finally {
            @unlink($sql);
        }
    }

    /** @return array<string, string> lo que hay en la base, para compararlo a simple vista */
    public function resumen(string $base): array
    {
        $c = $this->servidor();
        $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$base}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $uno = fn (string $sql): string => (string) $pdo->query($sql)->fetchColumn();

        return [
            'Empresas' => $uno('select count(*) from empresas'),
            'Usuarios' => $uno('select count(*) from users'),
            'Productos' => $uno('select count(*) from productos'),
            'Ventas' => $uno('select count(*) from ventas'),
            'Última venta' => $uno("select coalesce(to_char(max(created_at), 'DD/MM/YYYY HH12:MI AM'), 'ninguna') from ventas"),
        ];
    }

    /** Fotos, logos y certificados. Solo lo que va dentro de storage/app. @return int cuántos */
    public function archivos(string $zip, string $destino): int
    {
        return $this->conZip($zip, function (ZipArchive $z) use ($destino): int {
            $cuantos = 0;

            for ($i = 0; $i < $z->numFiles; $i++) {
                $nombre = (string) $z->getNameIndex($i);

                if (preg_match('#^storage/app/(public|private)/.+[^/]$#', $nombre) !== 1 || in_array('..', explode('/', $nombre), true)) {
                    continue;
                }

                $ruta = $destino.'/'.$nombre;
                File::ensureDirectoryExists(dirname($ruta));
                File::put($ruta, (string) $z->getFromIndex($i));
                $cuantos++;
            }

            return $cuantos;
        });
    }

    /** La APP_KEY del servidor que se respaldó: sin ella no se leen las claves cifradas (e-CF, correo). */
    public function claveDeLaApp(string $zip): ?string
    {
        return $this->conZip($zip, fn (ZipArchive $z): ?string => ArchivoEnv::leer((string) $z->getFromName('.env'), 'APP_KEY'));
    }

    private function conZip(string $ruta, callable $trabajo): mixed
    {
        $zip = new ZipArchive;

        if ($zip->open($ruta) !== true) {
            throw new RuntimeException('El zip de archivos no se puede abrir.');
        }

        try {
            return $trabajo($zip);
        } finally {
            $zip->close();
        }
    }

    /** @param list<string> $argumentos */
    private function correr(string $programa, array $argumentos): void
    {
        // pg_restore y psql viven al lado de pg_dump.
        $pgDump = (string) config('instalacion.respaldo.pg_dump', 'pg_dump');
        $ruta = str_contains($pgDump, '/') || str_contains($pgDump, '\\') ? dirname($pgDump).DIRECTORY_SEPARATOR.$programa : $programa;

        $proceso = new Process([$ruta, ...$argumentos], env: ['PGPASSWORD' => (string) $this->servidor()['password']], timeout: 3600);
        $proceso->run();

        if (! $proceso->isSuccessful()) {
            throw new RuntimeException("{$programa} falló: ".(trim($proceso->getErrorOutput()) ?: 'sin salida'));
        }
    }

    /** @return list<string> */
    private function conexion(string $base): array
    {
        $c = $this->servidor();

        return ['--host='.$c['host'], '--port='.$c['port'], '--username='.$c['username'], '--dbname='.$base];
    }

    /** @return array<string, mixed> */
    private function servidor(): array
    {
        return (array) config('database.connections.'.config('database.default'));
    }
}
