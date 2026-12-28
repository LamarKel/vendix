<?php

declare(strict_types=1);

namespace App\Services\Respaldo;

use App\Models\ArqueoCaja;
use App\Models\Caja;
use App\Models\NodoRespaldo;
use App\Models\User;
use App\Services\ArqueoCajaService;
use App\Services\VentaService;
use App\Support\Respaldo\OperacionesRespaldo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * VPS: ejecuta, en orden, lo que una PC de respaldo hizo sin internet, con los mismos servicios
 * de siempre (inventario, caja, cuentas por cobrar, e-CF). Cada operación lleva un uuid: si llega
 * dos veces, la segunda devuelve el resultado de la primera sin repetir nada.
 */
class ReproductorRespaldo
{
    public function __construct(
        private readonly VentaService $ventas,
        private readonly ArqueoCajaService $arqueos,
    ) {}

    /**
     * @param  list<array{uuid: string, tipo: string, payload: array}>  $operaciones
     * @return list<array{uuid: string, ok: bool, id_vps?: int|null, error?: string}>
     */
    public function reproducir(NodoRespaldo $nodo, array $operaciones): array
    {
        $resultados = [];

        foreach ($operaciones as $op) {
            $uuid = (string) ($op['uuid'] ?? '');
            if ($uuid === '') {
                continue;
            }

            $ya = DB::table('respaldo_operaciones_recibidas')->where('uuid', $uuid)->first();
            if ($ya !== null) {
                $resultados[] = ['uuid' => $uuid, 'ok' => true, 'id_vps' => $ya->id_vps];

                continue;
            }

            try {
                $idVps = DB::transaction(function () use ($nodo, $op, $uuid) {
                    $id = match ($op['tipo'] ?? null) {
                        'abrir_caja' => $this->abrirCaja($nodo, (array) $op['payload']),
                        'venta' => $this->venta($nodo, (array) $op['payload']),
                        default => throw new RuntimeException('Operación desconocida.'),
                    };

                    DB::table('respaldo_operaciones_recibidas')->insert([
                        'empresa_id' => $nodo->empresa_id, 'nodo_respaldo_id' => $nodo->id, 'uuid' => $uuid,
                        'tipo' => $op['tipo'], 'id_vps' => $id, 'created_at' => now(), 'updated_at' => now(),
                    ]);

                    return $id;
                });

                $resultados[] = ['uuid' => $uuid, 'ok' => true, 'id_vps' => $idVps];
            } catch (\Throwable $e) {
                report($e);
                $resultados[] = ['uuid' => $uuid, 'ok' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
            }
        }

        return $resultados;
    }

    private function abrirCaja(NodoRespaldo $nodo, array $p): int
    {
        $empresa = $nodo->empresa;
        $userId = $this->usuarioDeLaEmpresa($nodo, (int) ($p['user_id'] ?? 0));
        $caja = filled($p['caja_id'] ?? null) ? Caja::where('empresa_id', $empresa->id)->find($p['caja_id']) : null;

        // Si el cajero ya tenía la caja abierta en el VPS (se fue el internet y la abrió de nuevo
        // en el respaldo), se usa esa misma.
        $arqueo = ArqueoCaja::where('empresa_id', $empresa->id)->where('user_id', $userId)->where('estado', 'abierto')->first()
            ?? $this->arqueos->abrir((string) $p['fondo_inicial'], $userId, $empresa, $caja);

        if (filled($p['abierto_en'] ?? null) && $arqueo->wasRecentlyCreated) {
            $arqueo->forceFill(['abierto_en' => CarbonImmutable::parse($p['abierto_en'])->setTimezone(config('app.timezone'))])->save();
        }

        DB::table('respaldo_ids')->insert([
            'nodo_respaldo_id' => $nodo->id, 'tabla' => 'arqueos_caja',
            'id_local' => (int) $p['arqueo_local_id'], 'id_vps' => $arqueo->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $arqueo->id;
    }

    private function venta(NodoRespaldo $nodo, array $p): int
    {
        $empresa = $nodo->empresa;
        $datos = (array) ($p['datos'] ?? []);
        $datos['user_id'] = $this->usuarioDeLaEmpresa($nodo, (int) ($datos['user_id'] ?? 0));

        // Caja abierta en el respaldo → la que se le abrió en el VPS al subir.
        $arqueoId = (int) ($datos['arqueo_caja_id'] ?? 0);
        if ($arqueoId >= OperacionesRespaldo::ID_LOCAL_DESDE) {
            $arqueoId = (int) DB::table('respaldo_ids')->where('nodo_respaldo_id', $nodo->id)
                ->where('tabla', 'arqueos_caja')->where('id_local', $arqueoId)->value('id_vps');
            if ($arqueoId === 0) {
                throw new RuntimeException('La caja de esta venta todavía no se ha subido.');
            }
        }
        if ($arqueoId > 0 && ! ArqueoCaja::where('empresa_id', $empresa->id)->whereKey($arqueoId)->exists()) {
            throw new RuntimeException('La caja de esta venta no es de la empresa.');
        }
        $datos['arqueo_caja_id'] = $arqueoId > 0 ? $arqueoId : null;
        $datos['origen'] = $datos['origen'] ?? null;

        $venta = $this->ventas->registrarDesdeRespaldo(
            $datos,
            $empresa,
            filled($p['ncf'] ?? null) ? (string) $p['ncf'] : null,
            CarbonImmutable::parse((string) ($p['fecha'] ?? now()->toIso8601String()))->setTimezone(config('app.timezone')),
        );

        return $venta->id;
    }

    private function usuarioDeLaEmpresa(NodoRespaldo $nodo, int $userId): int
    {
        if (! User::where('empresa_id', $nodo->empresa_id)->whereKey($userId)->exists()) {
            throw new RuntimeException('El usuario de la operación no es de la empresa.');
        }

        return $userId;
    }
}
