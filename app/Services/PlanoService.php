<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AreaRestaurante;
use App\Models\Empresa;
use App\Models\Mesa;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Plano de un área: dónde va cada mesa y lo que hay alrededor (paredes, barra, caja...). */
class PlanoService
{
    /** Elementos que no son mesas: tipo => texto inicial. */
    public const ELEMENTOS = [
        'pared' => '', 'barra' => 'Barra', 'caja' => 'Caja', 'cocina' => 'Cocina',
        'bano' => 'Baño', 'entrada' => 'Entrada', 'planta' => '',
    ];

    private const MAX_MESAS = 150;

    private const MAX_ELEMENTOS = 150;

    /**
     * Mesas activas del área con su sitio; las que nadie ha colocado salen acomodadas en filas.
     *
     * @return array<int, array<string, mixed>>
     */
    public function mesas(AreaRestaurante $area): array
    {
        return $this->colocar($area->mesas()->where('activa', true)->get()->all())
            ->map(fn (Mesa $m) => $m->only(['id', 'nombre', 'capacidad', 'forma', 'x', 'y', 'ancho', 'alto', 'giro']))
            ->all();
    }

    /**
     * Da una posición (sin guardarla) a las mesas que no tienen.
     *
     * @param  array<int, Mesa>  $mesas
     * @return \Illuminate\Support\Collection<int, Mesa>
     */
    public function colocar(array $mesas): \Illuminate\Support\Collection
    {
        $columnas = max(6, (int) ceil(sqrt(count($mesas) * Mesa::PLANO_ANCHO / Mesa::PLANO_ALTO)));
        $paso = intdiv(Mesa::PLANO_ANCHO, $columnas);

        return collect($mesas)->values()->each(function (Mesa $m, int $i) use ($columnas, $paso): void {
            if ($m->x === null || $m->y === null) {
                $m->ancho = min($m->ancho, (int) ($paso * 0.6));
                $m->alto = min($m->alto, (int) ($paso * 0.6));
                $m->x = ($i % $columnas) * $paso + intdiv($paso - $m->ancho, 2);
                $m->y = min(Mesa::PLANO_ALTO - $m->alto, intdiv($i, $columnas) * min($paso, 170) + 40);
            }
        });
    }

    /**
     * Guarda el plano completo. Viene del navegador: se valida todo y las mesas se buscan dentro del
     * área. Una mesa que ya no viene se borra, o se desactiva si tiene cuentas en su historial.
     *
     * @param  array<int, mixed>  $mesas
     * @param  array<int, mixed>  $elementos
     */
    public function guardar(Empresa $empresa, int $areaId, User $usuario, array $mesas, array $elementos): void
    {
        if (! $usuario->can('mesas.administrar')) {
            throw new RuntimeException('No tienes permiso para cambiar el plano.');
        }

        if (count($mesas) > self::MAX_MESAS || count($elementos) > self::MAX_ELEMENTOS) {
            throw new RuntimeException('El plano tiene demasiadas piezas.');
        }

        $mesas = array_map($this->leerMesa(...), array_values($mesas));
        $elementos = array_map($this->leerElemento(...), array_values($elementos));
        $nombres = array_map(fn (array $m) => mb_strtolower($m['nombre']), $mesas);

        if (count($nombres) !== count(array_unique($nombres))) {
            throw new RuntimeException('Hay dos mesas con el mismo nombre en esta área.');
        }

        DB::transaction(function () use ($empresa, $areaId, $mesas, $elementos): void {
            $area = AreaRestaurante::where('empresa_id', $empresa->id)->lockForUpdate()->find($areaId)
                ?? throw new RuntimeException('Esa área no existe.');

            $actuales = Mesa::where('empresa_id', $empresa->id)->where('area_restaurante_id', $area->id)->where('activa', true)
                ->lockForUpdate()->get()->keyBy('id');
            $quedan = array_filter(array_column($mesas, 'id'));

            if (array_diff($quedan, $actuales->keys()->all()) !== [] || count($quedan) !== count(array_unique($quedan))) {
                throw new RuntimeException('El plano cambió en otra pantalla. Ciérralo y vuelve a abrirlo.');
            }

            foreach ($actuales->except($quedan) as $mesa) {
                if ($mesa->comandaViva()->exists()) {
                    throw new RuntimeException("La mesa {$mesa->nombre} tiene la cuenta abierta: cóbrala antes de quitarla.");
                }

                $mesa->comandas()->exists() ? $mesa->update(['activa' => false]) : $mesa->delete();
            }

            // Nombres provisionales: permite intercambiar "1" y "2" sin chocar con el índice único.
            foreach ($quedan as $id) {
                Mesa::whereKey($id)->update(['nombre' => "~{$id}"]);
            }

            foreach ($mesas as $datos) {
                $id = $datos['id'];
                unset($datos['id']);
                $id !== null
                    ? Mesa::whereKey($id)->update([...$datos, 'updated_at' => now()])
                    : Mesa::create([...$datos, 'empresa_id' => $empresa->id, 'area_restaurante_id' => $area->id]);
            }

            $area->update(['elementos' => $elementos]);
        });
    }

    /** @return array<string, mixed> */
    private function leerMesa(mixed $m): array
    {
        $nombre = is_array($m) && is_scalar($m['nombre'] ?? null) ? trim((string) $m['nombre']) : '';

        if ($nombre === '' || mb_strlen($nombre) > 15) {
            throw new RuntimeException('Cada mesa necesita un nombre o número de hasta 15 caracteres.');
        }

        return [
            'id' => is_numeric($m['id'] ?? null) ? (int) $m['id'] : null,
            'nombre' => $nombre,
            'capacidad' => $this->entero($m['capacidad'] ?? 4, 1, 99),
            'forma' => ($m['forma'] ?? '') === 'redonda' ? 'redonda' : 'cuadrada',
            ...$this->caja($m, 60),
        ];
    }

    /** @return array<string, mixed> */
    private function leerElemento(mixed $e): array
    {
        if (! is_array($e) || ! is_string($e['tipo'] ?? null) || ! array_key_exists($e['tipo'], self::ELEMENTOS)) {
            throw new RuntimeException('El plano tiene una pieza que no existe.');
        }

        return [
            'tipo' => $e['tipo'],
            'texto' => is_scalar($e['texto'] ?? null) ? mb_substr(trim((string) $e['texto']), 0, 30) : '',
            ...$this->caja($e, 10),
        ];
    }

    /** Posición, tamaño y giro, siempre dentro del plano. */
    private function caja(array $p, int $minimo): array
    {
        $ancho = $this->entero($p['ancho'] ?? 100, $minimo, Mesa::PLANO_ANCHO);
        $alto = $this->entero($p['alto'] ?? 100, $minimo, Mesa::PLANO_ALTO);

        return [
            'x' => $this->entero($p['x'] ?? 0, 0, Mesa::PLANO_ANCHO - $ancho),
            'y' => $this->entero($p['y'] ?? 0, 0, Mesa::PLANO_ALTO - $alto),
            'ancho' => $ancho,
            'alto' => $alto,
            'giro' => intdiv($this->entero($p['giro'] ?? 0, 0, 359), 45) * 45,
        ];
    }

    private function entero(mixed $valor, int $min, int $max): int
    {
        return max($min, min($max, is_numeric($valor) ? (int) round((float) $valor) : $min));
    }
}
