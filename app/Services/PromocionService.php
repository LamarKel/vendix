<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TipoPromocion;
use App\Models\Empresa;
use App\Models\Promocion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Resuelve las promociones vigentes de unas líneas de venta y pone su descuento en `descuento` (campo
 * monetario de DetalleVenta), sin tocar el descuento global (VentaService::resolverDescuentoGlobal()).
 *
 * El mismo producto puede venir en varias líneas (rondas de una mesa, tamaños, extras): la promoción se
 * calcula sobre todas juntas. Si un producto tiene varias, gana la que más descuenta; no se suman.
 */
class PromocionService
{
    /**
     * @param  array<int, array<string, mixed>>  $lineas  producto_id, cantidad, precio_unitario, descuento... `pedido_en`
     *                                                    (solo lo pone un service, nunca el navegador) es el momento que cuenta para la oferta; sin él, $momento.
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     *                                                                                         [0] Líneas con descuento de promoción aplicado.
     *                                                                                         [1] Info de promociones aplicadas, una por línea descontada.
     */
    public function aplicar(array $lineas, Empresa $empresa, ?CarbonInterface $momento = null): array
    {
        $momento ??= now();
        $productosIds = array_values(array_unique(array_filter(array_column($lineas, 'producto_id'))));

        if ($productosIds === []) {
            return [$lineas, []];
        }

        $momentos = array_map(fn (array $l) => CarbonImmutable::parse($l['pedido_en'] ?? $momento), $lineas);

        // Un día antes: una oferta de noche puede seguir valiendo de madrugada.
        $promociones = Promocion::where('empresa_id', $empresa->id)
            ->where('activa', true)
            ->where('fecha_inicio', '<=', max($momentos)->toDateString())
            ->where('fecha_fin', '>=', min($momentos)->subDay()->toDateString())
            ->whereHas('productos', fn ($q) => $q->whereIn('productos.id', $productosIds))
            ->with(['productos' => fn ($q) => $q->whereIn('productos.id', $productosIds)])
            ->orderBy('id')
            ->get();

        $aplicadas = [];

        foreach ($productosIds as $productoId) {
            $suyas = $promociones->filter(fn (Promocion $p) => $p->productos->contains('id', $productoId));
            $pendientes = array_keys(array_filter($lineas, fn (array $l) => ($l['producto_id'] ?? null) == $productoId));

            // Casi siempre es una vuelta. Son más si unas líneas se pidieron con una oferta y otras con otra.
            while ($pendientes !== [] && $suyas->isNotEmpty()) {
                $mejor = null;

                foreach ($suyas as $promo) {
                    $valen = array_values(array_filter($pendientes, fn (int $i) => $promo->aplicaEn($momentos[$i])));
                    $descuentos = $this->descuentos($promo, array_intersect_key($lineas, array_flip($valen)));
                    $total = array_reduce($descuentos, fn (string $s, string $d) => bcadd($s, $d, 2), '0');

                    if (bccomp($total, $mejor['total'] ?? '0', 2) > 0) {
                        $mejor = ['promo' => $promo, 'lineas' => $valen, 'descuentos' => $descuentos, 'total' => $total];
                    }
                }

                if ($mejor === null) {
                    break;
                }

                foreach ($mejor['descuentos'] as $i => $descuento) {
                    if (bccomp($descuento, '0', 2) <= 0) {
                        continue;
                    }

                    $lineas[$i]['descuento'] = bcadd((string) ($lineas[$i]['descuento'] ?? '0'), $descuento, 2);
                    $lineas[$i]['_promocion_id'] = $mejor['promo']->id;
                    $lineas[$i]['_promocion_nombre'] = $mejor['promo']->nombre;
                    $lineas[$i]['_promocion_tipo'] = $mejor['promo']->tipo->value;
                    $aplicadas[] = [
                        'promocion_id' => $mejor['promo']->id,
                        'nombre' => $mejor['promo']->nombre,
                        'tipo' => $mejor['promo']->tipo->value,
                        'producto_id' => $productoId,
                        'descuento_aplicado' => $descuento,
                    ];
                }

                $pendientes = array_values(array_diff($pendientes, $mejor['lineas']));
                $suyas = $suyas->reject(fn (Promocion $p) => $p->is($mejor['promo']));
            }
        }

        return [$lineas, $aplicadas];
    }

    /**
     * Las que valen en este momento (día y hora incluidos), con sus productos, para mostrarlas al vender.
     *
     * @return Collection<int, Promocion>
     */
    public function vigentes(Empresa $empresa, ?CarbonInterface $momento = null): Collection
    {
        $momento ??= now();

        return Promocion::where('empresa_id', $empresa->id)
            ->where('activa', true)
            ->with('productos:id,nombre,codigo')
            ->orderBy('nombre')
            ->get()
            ->filter(fn (Promocion $p) => $p->aplicaEn($momento))
            ->values();
    }

    /**
     * Lo que descuenta la promoción en cada línea; nunca más de lo que queda por pagar de ella.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @return array<int, string>
     */
    private function descuentos(Promocion $promo, array $lineas): array
    {
        $precio = fn (array $l): string => (string) ($l['precio_unitario'] ?? '0');
        $cantidad = fn (array $l): string => (string) ($l['cantidad'] ?? '0');

        $descuentos = match ($promo->tipo) {
            TipoPromocion::PORCENTAJE => array_map(fn (array $l) => bcdiv(bcmul(bcmul($precio($l), $cantidad($l), 6), (string) $promo->valor, 6), '100', 6), $lineas),
            TipoPromocion::MONTO_FIJO => array_map(fn (array $l) => bcmul((string) $promo->valor, $cantidad($l), 6), $lineas),
            TipoPromocion::DOS_POR_UNO => $this->dosPorUno($lineas, $precio, $cantidad),
        };

        foreach ($descuentos as $i => $descuento) {
            $queda = bcsub($this->bcround(bcmul($precio($lineas[$i]), $cantidad($lineas[$i]), 6)), (string) ($lineas[$i]['descuento'] ?? '0'), 2);
            $descuento = $this->bcround($descuento);
            $descuentos[$i] = bccomp($descuento, $queda, 2) > 0 ? (bccomp($queda, '0', 2) > 0 ? $queda : '0') : $descuento;
        }

        return $descuentos;
    }

    /**
     * Por cada dos unidades una es gratis, contando todas las líneas: dos cervezas valen una aunque se
     * pidan en rondas distintas. Con precios distintos (tamaños, extras) la gratis es la más barata.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @return array<int, string>
     */
    private function dosPorUno(array $lineas, callable $precio, callable $cantidad): array
    {
        $unidades = array_reduce($lineas, fn (string $s, array $l) => bcadd($s, $cantidad($l), 3), '0');
        $gratis = bcdiv($unidades, '2', 0);
        $descuentos = array_map(fn () => '0', $lineas);
        uasort($lineas, fn (array $a, array $b) => bccomp($precio($a), $precio($b), 2));

        foreach ($lineas as $i => $l) {
            $toca = bccomp($gratis, $cantidad($l), 3) < 0 ? $gratis : $cantidad($l);
            $descuentos[$i] = bcmul($precio($l), $toca, 6);
            $gratis = bcsub($gratis, $toca, 3);
        }

        return $descuentos;
    }

    /**
     * Redondeo HALF_UP a 2 decimales vía bcmath, igual que VentaService::bcround(). No se usa
     * la función nativa bcround(): solo existe desde PHP 8.4 (el proyecto corre en 8.3) y sin
     * precisión redondea a enteros.
     */
    private function bcround(string $valor, int $decimales = 2): string
    {
        $offset = '0.'.str_repeat('0', $decimales).'5';

        return bccomp($valor, '0', 10) >= 0
            ? bcadd($valor, $offset, $decimales)
            : bcsub($valor, $offset, $decimales);
    }
}
