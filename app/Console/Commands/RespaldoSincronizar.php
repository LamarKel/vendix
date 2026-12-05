<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Respaldo\ImportadorRespaldo;
use Illuminate\Console\Command;

/** PC de respaldo: copia del VPS lo que cambió y aparta NCF. Programado cada minuto. */
class RespaldoSincronizar extends Command
{
    protected $signature = 'respaldo:sincronizar';

    protected $description = 'Copia del VPS los datos para vender sin internet (solo en la PC de respaldo)';

    public function handle(ImportadorRespaldo $importador): int
    {
        try {
            $r = $importador->sincronizar();
        } catch (\Throwable $e) {
            // Sin internet es lo normal en un respaldo: se reintenta al minuto siguiente.
            $this->warn('No se pudo copiar del VPS: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Subidas {$r['subidas']} operación(es) ({$r['errores']} con error). Copia al día: {$r['filas']} fila(s) en {$r['paginas']} página(s); {$r['bloques']} bloque(s) de NCF nuevos.");

        return self::SUCCESS;
    }
}
