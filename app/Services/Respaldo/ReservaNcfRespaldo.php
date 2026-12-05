<?php

declare(strict_types=1);

namespace App\Services\Respaldo;

use App\Enums\TipoComprobante;
use App\Models\BloqueNcfRespaldo;
use App\Models\NodoRespaldo;
use App\Models\SecuenciaNcf;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * VPS: aparta un bloque de números de la secuencia activa para una PC de respaldo. Avanza la
 * secuencia del VPS en la misma transacción (con la fila bloqueada), así el VPS nunca usa un
 * número que tiene el respaldo y dos respaldos nunca reciben el mismo.
 */
class ReservaNcfRespaldo
{
    public function reservar(NodoRespaldo $nodo, TipoComprobante $tipo, int $cantidad): BloqueNcfRespaldo
    {
        $cantidad = max(1, min($cantidad, 1000));

        return DB::transaction(function () use ($nodo, $tipo, $cantidad) {
            $secuencia = SecuenciaNcf::where('empresa_id', $nodo->empresa_id)
                ->where('tipo_comprobante', $tipo->value)
                ->where('activa', true)
                ->lockForUpdate()
                ->first();

            if ($secuencia === null) {
                throw new RuntimeException("No hay una secuencia activa de {$tipo->value} para reservar.");
            }

            if ($secuencia->vencimiento !== null && $secuencia->vencimiento->isPast()) {
                throw new RuntimeException("La secuencia de {$tipo->value} está vencida.");
            }

            $desde = (int) $secuencia->secuencia_actual;
            $quedan = (int) $secuencia->secuencia_hasta - $desde + 1;
            if ($quedan <= 0) {
                throw new RuntimeException("La secuencia de {$tipo->value} está agotada.");
            }

            $cantidad = min($cantidad, $quedan);
            $hasta = $desde + $cantidad - 1;

            $secuencia->secuencia_actual = $hasta + 1;
            $secuencia->save();

            return BloqueNcfRespaldo::create([
                'empresa_id' => $nodo->empresa_id,
                'nodo_respaldo_id' => $nodo->id,
                'tipo_comprobante' => $tipo->value,
                'prefijo' => $secuencia->prefijo,
                'desde' => $desde,
                'hasta' => $hasta,
                'vencimiento' => $secuencia->vencimiento,
                'estado' => 'abierto',
            ]);
        });
    }
}
