<?php

declare(strict_types=1);

namespace App\Support\Respaldo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PC de respaldo atendiendo sin internet: anota cada operación (abrir caja, venta) para subirla al
 * VPS. Se llama dentro de la misma transacción que la operación: si la venta no se guarda, la
 * operación tampoco.
 */
final class OperacionesRespaldo
{
    /** Ids creados en el respaldo para tablas que también llegan del VPS: rango aparte, sin choques. */
    public const ID_LOCAL_DESDE = 9_000_000_000_000;

    /** ¿Se está atendiendo en el respaldo (sin VPS)? Solo entonces se anota algo. */
    public static function activo(): bool
    {
        return config('respaldo.modo') === 'respaldo';
    }

    public static function anotar(string $tipo, array $payload, ?int $idLocal = null): void
    {
        if (! self::activo()) {
            return;
        }

        DB::table('respaldo_operaciones')->insert([
            'uuid' => (string) Str::uuid(),
            'tipo' => $tipo,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'id_local' => $idLocal,
            'estado' => 'pendiente',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function pendientes(): int
    {
        if (! self::activo()) {
            return 0;
        }

        return DB::table('respaldo_operaciones')->where('estado', '!=', 'subida')->count();
    }
}
