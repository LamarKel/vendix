<?php

declare(strict_types=1);

namespace App\Services\Respaldo;

use App\Enums\TipoComprobante;
use App\Models\BloqueNcfRespaldo;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * PC de respaldo: baja del VPS lo que cambió (por páginas, hasta quedar al día), lo guarda con los
 * MISMOS ids del VPS y se asegura de tener NCF apartados para facturar sin internet.
 */
class ImportadorRespaldo
{
    /** @return array{filas: int, paginas: int, bloques: int} */
    public function sincronizar(): array
    {
        if (config('respaldo.modo') !== 'respaldo') {
            throw new RuntimeException('Esta instalación no es un respaldo (VENDIX_MODO=respaldo).');
        }

        $filas = 0;
        $paginas = 0;

        do {
            $cursores = DB::table('respaldo_cursores')->pluck('cursor', 'tabla')->all();
            $respuesta = $this->cliente()->post('/api/respaldo/v1/datos', ['cursores' => $cursores])->throw()->json();

            $mas = false;
            DB::transaction(function () use ($respuesta, &$filas, &$mas) {
                foreach (TablasRespaldo::definicion() as $tabla => $def) {
                    $bloque = $respuesta['tablas'][$tabla] ?? null;
                    if ($bloque === null) {
                        continue;
                    }

                    $filas += $this->guardar($tabla, $def, $bloque['filas'] ?? [], (int) $respuesta['empresa_id']);
                    $mas = $mas || (bool) ($bloque['mas'] ?? false);

                    DB::table('respaldo_cursores')->updateOrInsert(
                        ['tabla' => $tabla],
                        ['cursor' => $bloque['cursor'] ?? null, 'sincronizado_en' => now()],
                    );
                }
            });

            $paginas++;
        } while ($mas && $paginas < 200);

        return ['filas' => $filas, 'paginas' => $paginas, 'bloques' => $this->asegurarBloquesNcf()];
    }

    /** Pide un bloque nuevo para cada tipo cuyo disponible local esté por debajo del mínimo. */
    public function asegurarBloquesNcf(): int
    {
        $pedidos = 0;
        $minimo = (int) config('respaldo.bloque_ncf_minimo', 50);

        $tipos = DB::table('secuencias_ncf')->where('activa', true)->pluck('tipo_comprobante')->unique();

        foreach ($tipos as $tipo) {
            $disponibles = BloqueNcfRespaldo::where('tipo_comprobante', $tipo)->where('estado', 'abierto')->get()
                ->sum(fn (BloqueNcfRespaldo $b) => $b->disponibles());

            if ($disponibles >= $minimo || TipoComprobante::tryFrom((string) $tipo) === null) {
                continue;
            }

            $res = $this->cliente()->post('/api/respaldo/v1/bloques-ncf', [
                'tipo' => $tipo,
                'cantidad' => (int) config('respaldo.bloque_ncf', 200),
            ]);

            if (! $res->successful()) {
                continue; // secuencia agotada o vencida: se avisa en el VPS, no se detiene la copia
            }

            BloqueNcfRespaldo::upsert([$res->json('bloque')], ['id'], ['estado', 'hasta', 'vencimiento', 'updated_at']);
            $pedidos++;
        }

        return $pedidos;
    }

    /** @param  list<array<string, mixed>>  $filas */
    private function guardar(string $tabla, array $def, array $filas, int $empresaId): int
    {
        if ($def['modo'] === 'completa') {
            ($def['filtro'])(DB::table($tabla), $empresaId)->delete();
            foreach (array_chunk($filas, 500) as $parte) {
                DB::table($tabla)->insert($parte);
            }

            return count($filas);
        }

        if ($filas === []) {
            return 0;
        }

        $columnas = array_values(array_diff(array_keys($filas[0]), ['id']));
        foreach (array_chunk($filas, 500) as $parte) {
            DB::table($tabla)->upsert($parte, ['id'], $columnas);
        }

        return count($filas);
    }

    private function cliente(): PendingRequest
    {
        $url = (string) config('respaldo.nube_url');
        $token = (string) config('respaldo.token');

        if ($url === '' || $token === '') {
            throw new RuntimeException('Falta VENDIX_NUBE_URL o VENDIX_NODO_TOKEN en el .env del respaldo.');
        }

        return Http::baseUrl($url)->withToken($token)->acceptJson()->timeout((int) config('respaldo.timeout', 15));
    }
}
