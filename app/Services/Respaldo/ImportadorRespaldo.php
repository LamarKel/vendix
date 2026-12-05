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
    /** @return array{filas: int, paginas: int, bloques: int, subidas: int, errores: int} */
    public function sincronizar(): array
    {
        if (config('respaldo.modo') !== 'respaldo') {
            throw new RuntimeException('Esta instalación no es un respaldo (VENDIX_MODO=respaldo).');
        }

        // Primero sube lo que se hizo sin internet, después baja: así la copia trae ya el
        // inventario y la caja recalculados por el VPS.
        [$subidas, $errores] = $this->subirPendientes();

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

        $this->separarIdsLocales();

        return ['filas' => $filas, 'paginas' => $paginas, 'bloques' => $this->asegurarBloquesNcf(),
            'subidas' => $subidas, 'errores' => $errores];
    }

    /**
     * Sube, en orden y en tandas pequeñas, lo que se hizo sin internet. Liviano: unas pocas
     * operaciones JSON por minuto, sin colas ni procesos aparte. Lo que falla se reintenta en la
     * siguiente pasada (p. ej. una venta cuya caja aún no subió).
     *
     * @return array{0: int, 1: int}
     */
    public function subirPendientes(int $tanda = 25): array
    {
        $subidas = 0;
        $errores = 0;

        for ($vuelta = 0; $vuelta < 20; $vuelta++) {
            $ops = DB::table('respaldo_operaciones')->where('estado', '!=', 'subida')->where('intentos', '<', 50)
                ->orderBy('id')->limit($tanda)->get();
            if ($ops->isEmpty()) {
                break;
            }

            $res = $this->cliente()->post('/api/respaldo/v1/operaciones', [
                'operaciones' => $ops->map(fn ($o) => ['uuid' => $o->uuid, 'tipo' => $o->tipo, 'payload' => json_decode($o->payload, true)])->all(),
            ])->throw()->collect('resultados')->keyBy('uuid');

            $falloAlguna = false;
            foreach ($ops as $op) {
                $r = $res->get($op->uuid);
                if ($r !== null && ($r['ok'] ?? false)) {
                    DB::table('respaldo_operaciones')->where('id', $op->id)->update([
                        'estado' => 'subida', 'id_vps' => $r['id_vps'] ?? null, 'error' => null,
                        'subida_en' => now(), 'updated_at' => now(),
                    ]);
                    // La caja abierta aquí ya existe en el VPS: la copia local deja de usarse.
                    if ($op->tipo === 'abrir_caja' && $op->id_local) {
                        DB::table('arqueos_caja')->where('id', $op->id_local)->update([
                            'estado' => 'cerrado', 'cerrado_en' => now(),
                            'notas' => 'Abierta sin internet; sigue en el VPS (#'.($r['id_vps'] ?? '?').').',
                        ]);
                    }
                    $subidas++;
                } else {
                    DB::table('respaldo_operaciones')->where('id', $op->id)->update([
                        'estado' => 'error', 'error' => $r['error'] ?? 'Sin respuesta del VPS',
                        'intentos' => $op->intentos + 1, 'updated_at' => now(),
                    ]);
                    $errores++;
                    $falloAlguna = true;
                }
            }

            if ($falloAlguna) {
                break; // se reintenta al minuto siguiente
            }
        }

        return [$subidas, $errores];
    }

    /**
     * Las cajas que se abran aquí sin internet usan ids de un rango aparte: nunca chocan con las
     * que llegan del VPS con sus propios ids.
     */
    private function separarIdsLocales(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $desde = \App\Support\Respaldo\OperacionesRespaldo::ID_LOCAL_DESDE;
        $max = (int) DB::table('arqueos_caja')->where('id', '>=', $desde)->max('id');
        DB::statement("SELECT setval(pg_get_serial_sequence('arqueos_caja', 'id'), ?, ?)", [max($max, $desde), $max > 0]);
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
