<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TrabajoImpresion;
use App\Services\Impresion\ColaImpresionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * API de la app de la tablet (app-tablet/). Texto plano y no JSON: un papel por línea, campos separados
 * por un espacio (id, ip, puerto, nombre de la impresora en base64, papel en base64).
 */
class ImpresionTabletController extends Controller
{
    public function trabajos(Request $request, ColaImpresionService $cola): Response
    {
        $lineas = $cola->tomar($request->attributes->get('tablet_impresion'))->map(fn (TrabajoImpresion $t): string => implode(' ', [
            $t->id, $t->impresora->ip ?: '-', $t->impresora->puerto ?? 9100, base64_encode($t->impresora->nombre), $t->datos,
        ]));

        return response($lineas->implode("\n"), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public function resultado(Request $request, int $trabajo, ColaImpresionService $cola): Response
    {
        $error = $request->input('error');
        $cola->anotarResultado($request->attributes->get('tablet_impresion'), $trabajo, $request->input('ok') === '1', is_string($error) ? $error : null);

        return response('ok', 200, ['Content-Type' => 'text/plain']);
    }
}
