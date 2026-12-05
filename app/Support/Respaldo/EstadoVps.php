<?php

declare(strict_types=1);

namespace App\Support\Respaldo;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * PC de respaldo: ¿se llega al VPS? Se pregunta a /up con un tiempo corto y la respuesta se
 * recuerda unos segundos, para no preguntar en cada request. Un fallo al pasar una request al VPS
 * lo marca caído de inmediato.
 */
class EstadoVps
{
    private const CLAVE = 'respaldo:vps_en_linea';

    public static function esRespaldo(): bool
    {
        return config('respaldo.modo') === 'respaldo' && filled(config('respaldo.nube_url'));
    }

    public static function enLinea(): bool
    {
        if (! self::esRespaldo()) {
            return true;
        }

        return (bool) Cache::remember(self::CLAVE, (int) config('respaldo.revisar_cada', 10), function (): bool {
            try {
                return Http::timeout((int) config('respaldo.timeout_revision', 2))
                    ->connectTimeout((int) config('respaldo.timeout_revision', 2))
                    ->get(config('respaldo.nube_url').'/up')
                    ->successful();
            } catch (\Throwable) {
                return false;
            }
        });
    }

    public static function marcarCaido(): void
    {
        Cache::put(self::CLAVE, false, (int) config('respaldo.revisar_cada', 10));
    }

    public static function olvidar(): void
    {
        Cache::forget(self::CLAVE);
    }
}
