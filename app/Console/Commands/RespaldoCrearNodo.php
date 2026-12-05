<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\NodoRespaldo;
use Illuminate\Console\Command;

/** VPS: registra la PC de respaldo de una tienda y muestra su token (una sola vez). */
class RespaldoCrearNodo extends Command
{
    protected $signature = 'respaldo:crear-nodo {empresa : slug o id de la empresa} {nombre : p. ej. "Caja Santiago"} {--sucursal= : id de la sucursal}';

    protected $description = 'Registra una PC de respaldo para una tienda y muestra su token';

    public function handle(): int
    {
        $arg = (string) $this->argument('empresa');
        $empresa = Empresa::where('slug', $arg)->orWhere('id', ctype_digit($arg) ? (int) $arg : 0)->first();

        if ($empresa === null) {
            $this->error('No existe esa empresa.');

            return self::FAILURE;
        }

        $sucursalId = $this->option('sucursal') ? (int) $this->option('sucursal') : null;
        if ($sucursalId !== null && ! $empresa->sucursales()->whereKey($sucursalId)->exists()) {
            $this->error('Esa sucursal no es de la empresa.');

            return self::FAILURE;
        }

        [$nodo, $token] = NodoRespaldo::registrar($empresa, (string) $this->argument('nombre'), $sucursalId);

        $this->info("Nodo #{$nodo->id} creado para {$empresa->nombre_comercial}.");
        $this->line('Pon esto en el .env de la PC de respaldo (el token no se vuelve a mostrar):');
        $this->line('');
        $this->line('VENDIX_MODO=respaldo');
        $this->line('VENDIX_NUBE_URL='.rtrim((string) config('app.url'), '/'));
        $this->line('VENDIX_NODO_TOKEN='.$token);

        return self::SUCCESS;
    }
}
