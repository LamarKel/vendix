<?php

use App\Http\Controllers\Api\RespaldoController;
use App\Http\Middleware\AutenticarNodoRespaldo;
use Illuminate\Support\Facades\Route;

// API que usan las PC de respaldo de las tiendas (VENDIX_MODO=respaldo) para copiar del VPS.
// Sin sesión ni CSRF: se autentican con el token del nodo.
Route::prefix('api/respaldo/v1')
    ->middleware([AutenticarNodoRespaldo::class, 'throttle:respaldo'])
    ->group(function () {
        Route::get('estado', [RespaldoController::class, 'estado'])->name('respaldo.estado');
        Route::post('datos', [RespaldoController::class, 'datos'])->name('respaldo.datos');
        Route::post('bloques-ncf', [RespaldoController::class, 'reservarNcf'])->name('respaldo.bloques-ncf');
        Route::post('operaciones', [RespaldoController::class, 'operaciones'])->name('respaldo.operaciones');
    });
