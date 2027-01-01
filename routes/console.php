<?php

use App\Services\CotizacionService;
use App\Services\Impresion\ColaImpresionService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(fn () => app(CotizacionService::class)->vencerExpiradas())
    ->dailyAt('00:00')
    ->description('Vencer cotizaciones expiradas');

// Alertas de inventario: mercancía olvidada en recepción y resumen antirrobo del día anterior.
Schedule::command('inventario:alertas')
    ->dailyAt('07:30')
    ->withoutOverlapping()
    ->description('Alertas diarias de inventario y control');

Schedule::command('license:refresh')
    ->everyFourHours()
    ->description('Revalidar licencias de todas las empresas');

// Red de seguridad del envío de e-CF: reencola los pendientes y consulta los "en proceso".
// withoutOverlapping: si una corrida tarda (PAC lento), la siguiente no arranca encima.
// El respaldo no tiene las claves del PAC: sus e-CF los envía el VPS cuando suben.
if (config('respaldo.modo') !== 'respaldo') {
    Schedule::command('ecf:procesar-pendientes')
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->description('Reintentar e-CF pendientes y refrescar los que están en proceso');
}

// Respaldo diario de la base de datos y los archivos (logos, certificados). La hora por defecto
// es a mediodía porque la PC de un negocio suele estar apagada de madrugada.
if (config('instalacion.respaldo.activo')) {
    Schedule::command('erp:respaldo')
        ->dailyAt((string) config('instalacion.respaldo.hora', '12:30'))
        ->withoutOverlapping()
        ->description('Respaldo de la base de datos y archivos');

    // Si la nube falló (sin internet, caída del proveedor), se intenta otra vez cada hora.
    Schedule::command('erp:respaldo --reintentar')
        ->hourlyAt(50)
        ->withoutOverlapping()
        ->description('Subir a la nube el respaldo que quedó pendiente');
}

// PC de respaldo de la tienda (VENDIX_MODO=respaldo): copia del VPS cada minuto lo necesario para
// vender sin internet y aparta NCF. En el VPS no corre.
if (config('respaldo.modo') === 'respaldo') {
    Schedule::command('respaldo:sincronizar')
        ->everyMinute()
        ->withoutOverlapping(5)
        ->description('Copiar del VPS los datos para vender sin internet');
}

// Cola de impresión de la tablet: los papeles viejos no se guardan.
Schedule::call(fn () => app(ColaImpresionService::class)->limpiar())
    ->dailyAt('04:10')
    ->description('Limpiar la cola de impresión');
