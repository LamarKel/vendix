<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\TipoComprobante;
use App\Http\Controllers\Controller;
use App\Models\NodoRespaldo;
use App\Services\Respaldo\ExportadorRespaldo;
use App\Services\Respaldo\ReservaNcfRespaldo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class RespaldoController extends Controller
{
    public function estado(Request $request): JsonResponse
    {
        $nodo = $this->nodo($request);

        return response()->json([
            'nodo' => ['id' => $nodo->id, 'nombre' => $nodo->nombre, 'empresa_id' => $nodo->empresa_id, 'sucursal_id' => $nodo->sucursal_id],
            'hora' => now()->toIso8601String(),
        ]);
    }

    public function datos(Request $request, ExportadorRespaldo $exportador): JsonResponse
    {
        $nodo = $this->nodo($request);
        $cursores = array_map(fn ($c) => is_string($c) ? $c : null, (array) $request->input('cursores', []));

        return response()->json([
            'empresa_id' => $nodo->empresa_id,
            'tablas' => $exportador->exportar($nodo, $cursores),
        ]);
    }

    public function reservarNcf(Request $request, ReservaNcfRespaldo $reserva): JsonResponse
    {
        $nodo = $this->nodo($request);
        $tipo = TipoComprobante::tryFrom((string) $request->input('tipo'));

        if ($tipo === null) {
            return response()->json(['error' => 'Tipo de comprobante no válido.'], 422);
        }

        try {
            $bloque = $reserva->reservar($nodo, $tipo, (int) $request->input('cantidad', config('respaldo.bloque_ncf', 200)));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['bloque' => $bloque->only(['id', 'empresa_id', 'nodo_respaldo_id', 'tipo_comprobante', 'prefijo', 'desde', 'hasta', 'usado_hasta', 'vencimiento', 'estado', 'created_at', 'updated_at'])]);
    }

    /** Lo que el respaldo hizo sin internet, en orden: se ejecuta aquí una sola vez por uuid. */
    public function operaciones(Request $request, \App\Services\Respaldo\ReproductorRespaldo $reproductor): JsonResponse
    {
        $operaciones = array_slice((array) $request->input('operaciones', []), 0, 50);

        return response()->json(['resultados' => $reproductor->reproducir($this->nodo($request), array_values($operaciones))]);
    }

    private function nodo(Request $request): NodoRespaldo
    {
        return $request->attributes->get('nodo_respaldo');
    }
}
