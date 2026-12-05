<?php

declare(strict_types=1);

namespace App\Services\Respaldo;

use App\Models\NodoRespaldo;
use Illuminate\Support\Facades\DB;

/**
 * VPS: entrega a una PC de respaldo, por páginas, lo que cambió desde su último cursor. Solo datos
 * de la empresa del nodo y nunca las columnas secretas.
 *
 * Cursor = "fecha|id" de la última fila entregada (orden updated_at, id): así no se pierde ninguna
 * fila aunque varias tengan la misma fecha.
 */
class ExportadorRespaldo
{
    /**
     * @param  array<string, string|null>  $cursores
     * @return array<string, array{filas: list<array<string, mixed>>, cursor: ?string, mas: bool, completa: bool}>
     */
    public function exportar(NodoRespaldo $nodo, array $cursores, ?int $pagina = null): array
    {
        $pagina ??= (int) config('respaldo.pagina', 1000);
        $empresaId = (int) $nodo->empresa_id;
        $salida = [];

        foreach (TablasRespaldo::definicion() as $tabla => $def) {
            $q = ($def['filtro'])(DB::table($tabla), $empresaId);

            if ($def['modo'] === 'completa') {
                $salida[$tabla] = ['filas' => $this->limpiar($q->get(), $def), 'cursor' => null, 'mas' => false, 'completa' => true];

                continue;
            }

            [$fecha, $id] = $this->leerCursor($cursores[$tabla] ?? null);
            if ($fecha !== null) {
                $q->where(fn ($w) => $w->where("{$tabla}.updated_at", '>', $fecha)
                    ->orWhere(fn ($w2) => $w2->where("{$tabla}.updated_at", '=', $fecha)->where("{$tabla}.id", '>', $id)));
            }

            $filas = $q->orderBy("{$tabla}.updated_at")->orderBy("{$tabla}.id")->limit($pagina + 1)->get();
            $mas = $filas->count() > $pagina;
            $filas = $filas->take($pagina);
            $ultima = $filas->last();

            $salida[$tabla] = [
                'filas' => $this->limpiar($filas, $def),
                'cursor' => $ultima ? $ultima->updated_at.'|'.$ultima->id : ($cursores[$tabla] ?? null),
                'mas' => $mas,
                'completa' => false,
            ];
        }

        $nodo->forceFill(['ultimo_contacto_en' => now()])->save();

        return $salida;
    }

    /** @return array{0: ?string, 1: int} */
    private function leerCursor(?string $cursor): array
    {
        if (! is_string($cursor) || ! str_contains($cursor, '|')) {
            return [null, 0];
        }

        [$fecha, $id] = explode('|', $cursor, 2);

        return [$fecha !== '' ? $fecha : null, (int) $id];
    }

    /** @return list<array<string, mixed>> */
    private function limpiar(iterable $filas, array $def): array
    {
        $excluir = array_flip($def['excluir'] ?? []);
        $salida = [];
        foreach ($filas as $fila) {
            $salida[] = array_diff_key((array) $fila, $excluir);
        }

        return $salida;
    }
}
