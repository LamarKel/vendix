<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RespaldoNubeService;
use App\Services\RespaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Respalda la base de datos y los archivos de la instalación y, si está configurada, sube una copia
 * cifrada a la nube. Lo corre el programador a diario (routes/console.php) y se puede lanzar a mano.
 */
class RespaldoCommand extends Command
{
    protected $signature = 'erp:respaldo
        {--local : Solo en este servidor, sin subir a la nube}
        {--reintentar : No hace uno nuevo: sube el que quedó pendiente}';

    protected $description = 'Respalda la base de datos (pg_dump) y los archivos, y sube una copia cifrada a la nube';

    public function handle(RespaldoService $respaldos, RespaldoNubeService $nube): int
    {
        if ($this->option('reintentar')) {
            return $this->reintentar($nube);
        }

        try {
            $resultado = $respaldos->crear();
        } catch (Throwable $e) {
            $this->avisarFallo('No se pudo hacer el respaldo: '.$e->getMessage());
            $this->error('Respaldo fallido: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Base de datos: '.$resultado['base']);

        if ($resultado['archivos'] !== null) {
            $this->info('Archivos:      '.$resultado['archivos']);
        }

        if ($resultado['copia'] !== null) {
            $this->info('Copia en:      '.$resultado['copia']);
        }

        if ($nube->configurado() && ! $this->option('local')) {
            $this->subir($nube, array_values(array_filter([$resultado['archivos'], $resultado['base']])));
        }

        foreach ($resultado['avisos'] as $aviso) {
            $this->warn('Aviso: '.$aviso);
        }

        if ($resultado['eliminados'] > 0) {
            $this->line("Respaldos antiguos eliminados: {$resultado['eliminados']}");
        }

        return self::SUCCESS;
    }

    /**
     * Que falle la nube no es un fallo del comando: el respaldo local está hecho y una actualización del
     * servidor no debe detenerse por eso. Queda pendiente, se avisa y se reintenta cada hora.
     *
     * @param  list<string>  $archivos
     */
    private function subir(RespaldoNubeService $nube, array $archivos): void
    {
        try {
            $nube->subir($archivos);
            $this->info('Nube:          subido y cifrado');
        } catch (Throwable $e) {
            $this->avisarFallo('El respaldo no subió a la nube: '.$e->getMessage().' Se intentará otra vez cada hora.');
            $this->warn('Aviso: el respaldo NO subió a la nube. '.$e->getMessage());

            return;
        }

        try {
            $borrados = $nube->depurar();
            $borrados > 0 && $this->line("Respaldos antiguos eliminados de la nube: {$borrados}");
        } catch (Throwable $e) {
            Log::warning('No se pudieron borrar respaldos viejos de la nube: '.$e->getMessage());
        }
    }

    private function reintentar(RespaldoNubeService $nube): int
    {
        try {
            $this->info($nube->reintentar() ? 'Subido el respaldo pendiente.' : 'No hay nada pendiente.');
        } catch (Throwable $e) {
            // Ya se avisó cuando falló la primera vez.
            $this->warn('Sigue sin subir: '.$e->getMessage());
        }

        return self::SUCCESS;
    }

    /** Al log siempre, y por correo a los super-admin si el servidor tiene correo configurado. */
    private function avisarFallo(string $texto): void
    {
        Log::error($texto);

        if (in_array(config('mail.default'), ['log', 'array', null], true) && ! app()->runningUnitTests()) {
            return;
        }

        try {
            $correos = User::where('es_super_admin', true)->pluck('email')->filter()->all();
            $correos === [] || Mail::raw($texto."\n\nServidor: ".config('app.url'), fn ($m) => $m->to($correos)->subject('Vendix: falló el respaldo'));
        } catch (Throwable $e) {
            Log::error('No se pudo avisar por correo: '.$e->getMessage());
        }
    }
}
