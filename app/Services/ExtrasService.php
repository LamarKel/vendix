<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UnidadIngrediente;
use App\Models\Empresa;
use App\Models\GrupoExtra;
use App\Models\OpcionExtra;
use App\Models\Producto;
use Illuminate\Support\Collection;
use RuntimeException;

/** Extras de un plato. Del navegador solo se cree QUÉ opciones se tocaron; el precio sale de la base. */
class ExtrasService
{
    /** @return Collection<int, GrupoExtra> grupos activos del producto, con sus opciones activas */
    public function grupos(Empresa $empresa, Producto $producto): Collection
    {
        return $producto->gruposExtras()
            ->where('grupos_extras.empresa_id', $empresa->id)->where('activo', true)
            ->with(['opciones' => fn ($q) => $q->where('activa', true)->with('producto')])
            ->orderByDesc('minimo')->orderBy('nombre')->get()
            ->filter(fn (GrupoExtra $g) => $g->opciones->isNotEmpty())->values();
    }

    /**
     * Valida lo elegido contra las reglas de cada grupo y devuelve la copia que se guarda en la línea.
     * `cantidad` ya va en la unidad de inventario del producto que rebaja.
     *
     * @param  array<int, mixed>  $opciones  ids de opciones_extra
     * @return array<int, array{opcion_id: int, nombre: string, precio: string, producto_id: ?int, cantidad: ?string}>
     */
    public function resolver(Empresa $empresa, Producto $producto, array $opciones): array
    {
        $pedidas = collect($opciones)->map(fn ($id) => is_scalar($id) ? (int) $id : 0)->unique();
        $elegidas = collect();

        foreach ($this->grupos($empresa, $producto) as $grupo) {
            $del = $grupo->opciones->whereIn('id', $pedidas);

            if ($del->count() < $grupo->minimo) {
                throw new RuntimeException("«{$producto->nombre}»: falta elegir {$grupo->nombre}.");
            }

            if ($grupo->maximo !== null && $del->count() > $grupo->maximo) {
                throw new RuntimeException("{$grupo->nombre}: se puede elegir hasta {$grupo->maximo}.");
            }

            $elegidas = $elegidas->concat($del);
        }

        if ($elegidas->count() !== $pedidas->count()) {
            throw new RuntimeException("Un extra ya no está disponible para «{$producto->nombre}». Vuelve a elegir.");
        }

        return $elegidas->map(fn (OpcionExtra $o) => [
            'opcion_id' => $o->id,
            'nombre' => $o->nombre,
            'precio' => (string) $o->precio,
            'producto_id' => $o->producto_id,
            'cantidad' => $o->producto === null ? null : $o->unidad->convertir(
                (string) $o->cantidad, UnidadIngrediente::tryFrom((string) $o->producto->unidad_base) ?? UnidadIngrediente::UNIDAD,
            ),
        ])->values()->all();
    }
}
