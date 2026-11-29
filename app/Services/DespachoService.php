<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EstadoDespacho;
use App\Enums\EstadoVenta;
use App\Enums\TipoProducto;
use App\Models\Despacho;
use App\Models\Empresa;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Despacho (ferretería): la venta ya está cobrada y el inventario ya bajó al facturar; aquí solo
 * se controla QUÉ salió físicamente, cuándo y con quién, con un conduce por salida. Lo pendiente
 * es mercancía vendida que todavía está en el patio (no se puede volver a vender).
 */
class DespachoService
{
    /**
     * Líneas de la venta con lo vendido, lo despachado y lo pendiente (los servicios no se despachan).
     *
     * @return Collection<int, array{detalle_id: int, descripcion: string, vendido: string, despachado: string, pendiente: string}>
     */
    public function lineas(Venta $venta): Collection
    {
        $despachado = DB::table('detalle_despachos as dd')
            ->join('despachos as d', 'd.id', '=', 'dd.despacho_id')
            ->where('d.venta_id', $venta->id)
            ->groupBy('dd.detalle_venta_id')
            ->selectRaw('dd.detalle_venta_id, SUM(dd.cantidad) as total')
            ->pluck('total', 'detalle_venta_id');

        return $venta->detalles()->with('producto:id,tipo')->orderBy('id')->get()
            ->reject(fn ($d) => $d->producto?->tipo === TipoProducto::SERVICIO)
            ->map(function ($d) use ($despachado) {
                $vendido = bcadd((string) $d->cantidad, '0', 3);
                $salio = bcadd((string) ($despachado[$d->id] ?? '0'), '0', 3);

                return [
                    'detalle_id' => $d->id,
                    'descripcion' => (string) $d->descripcion,
                    'vendido' => $vendido,
                    'despachado' => $salio,
                    'pendiente' => bcsub($vendido, $salio, 3),
                ];
            })->values();
    }

    /** Una venta hecha sin marcar "se despacha después" se puede mandar a despacho mientras no tenga conduces. */
    public function marcarParaDespacho(Empresa $empresa, int $ventaId, User $usuario): Venta
    {
        if (! $usuario->can('despachos.despachar')) {
            throw new RuntimeException('No tienes permiso para despachar.');
        }

        return DB::transaction(function () use ($empresa, $ventaId) {
            $venta = Venta::where('empresa_id', $empresa->id)->lockForUpdate()->find($ventaId);
            if ($venta === null || $venta->estado === EstadoVenta::ANULADA || $venta->venta_modificada_id !== null) {
                throw new RuntimeException('Esa factura no se puede despachar.');
            }
            if ($venta->estado_despacho !== null) {
                throw new RuntimeException('Esa factura ya está en despacho.');
            }
            if ($this->lineas($venta)->isEmpty()) {
                throw new RuntimeException('Esa factura no tiene mercancía que despachar.');
            }
            $venta->update(['estado_despacho' => EstadoDespacho::PENDIENTE]);

            return $venta;
        });
    }

    /**
     * @param  array<int|string, string|int|float|null>  $cantidades  detalle_venta_id => cantidad a despachar ahora
     * @param  array{tipo?: string, recibe?: ?string, chofer?: ?string, vehiculo?: ?string, direccion?: ?string, notas?: ?string}  $datos
     */
    public function despachar(Empresa $empresa, int $ventaId, array $cantidades, array $datos, User $usuario): Despacho
    {
        if (! $usuario->can('despachos.despachar')) {
            throw new RuntimeException('No tienes permiso para despachar.');
        }

        $tipo = ($datos['tipo'] ?? 'retiro') === 'envio' ? 'envio' : 'retiro';
        if ($tipo === 'envio' && mb_strlen(trim((string) ($datos['direccion'] ?? ''))) < 3) {
            throw new RuntimeException('Para un envío escribe la dirección.');
        }

        return DB::transaction(function () use ($empresa, $ventaId, $cantidades, $datos, $usuario, $tipo) {
            $venta = Venta::where('empresa_id', $empresa->id)->lockForUpdate()->find($ventaId);
            if ($venta === null || $venta->estado_despacho === null) {
                throw new RuntimeException('Esa factura no está en despacho.');
            }
            if ($venta->estado === EstadoVenta::ANULADA) {
                throw new RuntimeException('Esa factura está anulada: no se despacha.');
            }
            if ($venta->estado_despacho === EstadoDespacho::COMPLETO) {
                throw new RuntimeException('Esa factura ya se entregó completa.');
            }

            $lineas = $this->lineas($venta)->keyBy('detalle_id');
            $aDespachar = [];
            foreach ($cantidades as $detalleId => $cantidad) {
                $cantidad = is_numeric($cantidad) ? bcadd((string) $cantidad, '0', 3) : '0.000';
                if (bccomp($cantidad, '0', 3) === 0) {
                    continue;
                }
                $linea = $lineas->get((int) $detalleId);
                if ($linea === null) {
                    throw new RuntimeException('Una de las líneas no pertenece a esa factura.');
                }
                if (bccomp($cantidad, '0', 3) < 0 || bccomp($cantidad, $linea['pendiente'], 3) > 0) {
                    throw new RuntimeException("«{$linea['descripcion']}»: solo quedan ".rtrim(rtrim($linea['pendiente'], '0'), '.').' por entregar.');
                }
                $aDespachar[(int) $detalleId] = $cantidad;
            }

            if ($aDespachar === []) {
                throw new RuntimeException('Pon la cantidad que sale en al menos una línea.');
            }

            // Numeración por empresa sin huecos: se serializa bloqueando la fila de la empresa.
            Empresa::whereKey($empresa->id)->lockForUpdate()->first();
            $secuencia = (int) Despacho::where('empresa_id', $empresa->id)->max('secuencia') + 1;
            $limpio = fn (string $k, int $max) => mb_substr(trim((string) ($datos[$k] ?? '')), 0, $max) ?: null;

            $despacho = Despacho::create([
                'empresa_id' => $empresa->id,
                'venta_id' => $venta->id,
                'secuencia' => $secuencia,
                'tipo' => $tipo,
                'recibe' => $limpio('recibe', 150),
                'chofer' => $limpio('chofer', 150),
                'vehiculo' => $limpio('vehiculo', 100),
                'direccion' => $limpio('direccion', 255),
                'notas' => $limpio('notas', 1000),
                'user_id' => $usuario->id,
            ]);

            foreach ($aDespachar as $detalleId => $cantidad) {
                $despacho->detalles()->create(['detalle_venta_id' => $detalleId, 'cantidad' => $cantidad]);
            }

            $quedan = $this->lineas($venta)->contains(fn ($l) => bccomp($l['pendiente'], '0', 3) > 0);
            $venta->update(['estado_despacho' => $quedan ? EstadoDespacho::PARCIAL : EstadoDespacho::COMPLETO]);

            return $despacho;
        });
    }
}
