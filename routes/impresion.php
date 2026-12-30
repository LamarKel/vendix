<?php

use App\Http\Controllers\Api\ImpresionTabletController;
use App\Http\Middleware\AutenticarTabletImpresion;
use Illuminate\Support\Facades\Route;

// API de la app de la tablet que imprime sin diálogo (app-tablet/). Sin sesión ni CSRF: token de la tablet.
Route::prefix('api/impresion/v1')
    ->middleware(['throttle:impresion', AutenticarTabletImpresion::class])
    ->group(function () {
        Route::post('trabajos', [ImpresionTabletController::class, 'trabajos'])->name('impresion.trabajos');
        Route::post('trabajos/{trabajo}', [ImpresionTabletController::class, 'resultado'])->whereNumber('trabajo')->name('impresion.resultado');
    });
