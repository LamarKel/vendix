<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UnidadIngrediente;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\ProductoComponente;
use App\Models\ProductoPresentacion;
use Illuminate\Support\Collection;

/**
 * Qué sale del inventario al vender un producto, además de él mismo:
 *
 * - Combo: los productos que trae (los que llevan inventario).
 * - Receta: sus ingredientes, SOLO si la empresa tiene el módulo "Inventario de ingredientes".
 * - Extras: lo que rebaje cada opción elegida; si es un ingrediente, también exige el módulo.
 *
 * No mueve nada: devuelve cantidades en la unidad de inventario de cada producto.
 */
class ConsumoService
{
    /** @var array<int, Collection<int, ProductoComponente>> */
    private array $partes = [];

    /**
     * @param  array<int, array<string, mixed>>  $extras  copia de ExtrasService::resolver()
     * @return array<int, array{producto: Producto, cantidad: string}> por id de producto, a 3 decimales
     */
    public function deLinea(Empresa $empresa, Producto $producto, ?ProductoPresentacion $presentacion, string $cantidad, array $extras = []): array
    {
        return $this->redondear($this->sumar($empresa, $producto, $presentacion, $cantidad, $extras, $empresa->controlaIngredientes()));
    }

    /** Igual, sin ingredientes: solo mercancía que se puede agotar y que impide vender. */
    public function mercancia(Empresa $empresa, Producto $producto, ?ProductoPresentacion $presentacion, string $cantidad, array $extras = []): array
    {
        return $this->redondear($this->sumar($empresa, $producto, $presentacion, $cantidad, $extras, false));
    }

    /** Costo de una unidad vendida según lo que lleva, o null si no tiene combo, receta ni extras con costo. */
    public function costo(Empresa $empresa, Producto $producto, ?ProductoPresentacion $presentacion, array $extras = []): ?string
    {
        $conIngredientes = $empresa->controlaIngredientes();
        $combo = $this->partes($producto, ProductoComponente::COMBO);
        $receta = $conIngredientes ? $this->partes($producto, ProductoComponente::RECETA) : collect();
        $delExtra = $this->valor($this->extras($empresa, $extras, '1', $conIngredientes));

        if ($combo->isEmpty() && $receta->isEmpty()) {
            return bccomp($delExtra, '0', 6) > 0
                ? $this->a(bcadd(bcmul((string) $producto->costo, (string) ($presentacion?->factor ?? 1), 6), $delExtra, 6), 2)
                : null;
        }

        $total = bcadd($delExtra, $this->valor($this->receta($receta, $presentacion, '1')), 6);

        foreach ($combo as $parte) {
            $unidad = $this->costo($empresa, $parte->componente, $parte->componentePresentacion)
                ?? bcmul((string) $parte->componente->costo, (string) ($parte->componentePresentacion?->factor ?? 1), 6);
            $total = bcadd($total, bcmul($unidad, bcmul((string) $parte->cantidad, (string) ($presentacion?->factor ?? 1), 6), 6), 6);
        }

        return $this->a($total, 2);
    }

    // ---------------------------------------------------------------- Internos

    /** @return array<int, array{producto: Producto, cantidad: string}> */
    private function sumar(Empresa $empresa, Producto $producto, ?ProductoPresentacion $presentacion, string $cantidad, array $extras, bool $conIngredientes): array
    {
        $total = $this->extras($empresa, $extras, $cantidad, $conIngredientes);

        foreach ($this->partes($producto, ProductoComponente::COMBO) as $parte) {
            $cuantos = bcmul(bcmul($cantidad, (string) $parte->cantidad, 6), (string) ($presentacion?->factor ?? 1), 6);
            $tamano = $parte->componentePresentacion;

            if ($parte->componente->controla_stock) {
                $total = $this->juntar($total, [['producto' => $parte->componente, 'cantidad' => bcmul($cuantos, (string) ($tamano?->factor ?? 1), 6)]]);
            }

            if ($conIngredientes) {
                $total = $this->juntar($total, $this->receta($this->partes($parte->componente, ProductoComponente::RECETA), $tamano, $cuantos));
            }
        }

        return $conIngredientes
            ? $this->juntar($total, $this->receta($this->partes($producto, ProductoComponente::RECETA), $presentacion, $cantidad))
            : $total;
    }

    /**
     * Lo que vale para todos los tamaños se multiplica por el factor; lo puesto a un tamaño, no.
     *
     * @param  Collection<int, ProductoComponente>  $receta
     * @return array<int, array{producto: Producto, cantidad: string}>
     */
    private function receta(Collection $receta, ?ProductoPresentacion $presentacion, string $cantidad): array
    {
        return $receta
            ->filter(fn (ProductoComponente $c) => ($c->presentacion_id === null || $c->presentacion_id === $presentacion?->id) && $c->componente->controla_stock)
            ->map(fn (ProductoComponente $c) => ['producto' => $c->componente, 'cantidad' => bcmul(
                $c->unidad->convertir((string) $c->cantidad, UnidadIngrediente::tryFrom((string) $c->componente->unidad_base) ?? UnidadIngrediente::UNIDAD),
                bcmul($cantidad, $c->presentacion_id === null ? (string) ($presentacion?->factor ?? 1) : '1', 6),
                6,
            )])->values()->all();
    }

    /** @return array<int, array{producto: Producto, cantidad: string}> */
    private function extras(Empresa $empresa, array $extras, string $cantidad, bool $conIngredientes): array
    {
        $extras = array_filter($extras, fn (array $e) => filled($e['producto_id'] ?? null));

        if ($extras === []) {
            return [];
        }

        $productos = Producto::withoutGlobalScopes()->where('empresa_id', $empresa->id)->whereIn('id', array_column($extras, 'producto_id'))->get()->keyBy('id');
        $total = [];

        foreach ($extras as $e) {
            $producto = $productos->get($e['producto_id']);

            if ($producto?->controla_stock && ($conIngredientes || ! $producto->es_insumo)) {
                $total = $this->juntar($total, [['producto' => $producto, 'cantidad' => bcmul((string) $e['cantidad'], $cantidad, 6)]]);
            }
        }

        return $total;
    }

    /** @return Collection<int, ProductoComponente> */
    private function partes(Producto $producto, string $tipo): Collection
    {
        $this->partes[$producto->id] ??= ProductoComponente::withoutGlobalScopes()->where('producto_id', $producto->id)
            ->with(['componente' => fn ($q) => $q->withoutGlobalScopes(), 'componentePresentacion' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('id')->get();

        return $this->partes[$producto->id]->where('tipo', $tipo);
    }

    private function juntar(array $total, array $nuevos): array
    {
        foreach ($nuevos as $n) {
            $id = $n['producto']->id;
            $total[$id] = ['producto' => $n['producto'], 'cantidad' => bcadd($total[$id]['cantidad'] ?? '0', $n['cantidad'], 6)];
        }

        return $total;
    }

    private function redondear(array $total): array
    {
        $total = array_map(fn (array $t) => [...$t, 'cantidad' => $this->a($t['cantidad'], 3)], $total);

        return array_filter($total, fn (array $t) => bccomp($t['cantidad'], '0', 3) > 0);
    }

    private function valor(array $lineas): string
    {
        return array_reduce($lineas, fn (string $s, array $l) => bcadd($s, bcmul($l['cantidad'], (string) $l['producto']->costo, 6), 6), '0');
    }

    private function a(string $valor, int $decimales): string
    {
        return bcadd($valor, '0.'.str_repeat('0', $decimales).'5', $decimales);
    }
}
