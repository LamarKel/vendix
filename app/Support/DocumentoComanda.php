<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Comanda;
use App\Models\ComandaDetalle;
use App\Models\Producto;
use App\Services\ComandaService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Lo que dice cada papel del restaurante, una sola vez para la impresora térmica (ESC/POS) y para el
 * navegador: comanda de cocina (sin precios), aviso de anulación y cuenta para el cliente.
 */
final class DocumentoComanda
{
    public const COCINA = 'cocina';

    public const ANULACION = 'anulacion';

    public const CUENTA = 'cuenta';

    /** En blanco arriba (unos 2.5 cm) para enganchar la comanda en la cocina sin tapar lo pedido. */
    public const LINEAS_PARA_EL_GANCHO = 6;

    /**
     * @param  array<int, string>  $datos
     * @param  array<int, array{cantidad: string, descripcion: string, detalle: array<int, string>, nota: ?string, importe: ?string}>  $lineas
     */
    private function __construct(
        public readonly string $tipo,
        public readonly string $encabezado,
        public readonly string $titulo,
        public readonly array $datos,
        public readonly array $lineas,
        public readonly ?string $total,
        public readonly ?string $pie,
        /** @var array<string, string> De los artículos al total: ofertas e ITBIS; vacío si no hay nada que explicar. */
        public readonly array $resumen = [],
        /** Área donde sale (0 = la cocina de siempre) y su nombre. */
        public readonly int $areaId = 0,
        public readonly ?string $area = null,
    ) {}

    /**
     * Un papel por área (Cocina, Barra...), cada uno solo con lo suyo. Vacío si nada de esto sale en comanda.
     *
     * @return array<int, self> por id de área; 0 = sin área
     */
    public static function cocinaPorArea(Comanda $comanda, int $envio, bool $reimpresion = false): array
    {
        $detalles = self::pedido($comanda, $envio);
        $datos = self::datos($comanda, ($detalles->first()?->enviado_en ?? now())->format('d/m/Y h:i A'));

        return self::porArea($detalles, fn (Collection $suyos, int $id, ?string $area): self => new self(
            self::COCINA,
            'COMANDA'.($area ? ' '.mb_strtoupper($area) : '').($reimpresion ? ' (COPIA)' : ($envio > 1 ? ' (ADICIONAL)' : '')),
            $comanda->titulo(), $datos, self::lineas($suyos, false), null, null, areaId: $id, area: $area,
        ));
    }

    /** Lo enviado, entero: aunque la cuenta se haya dividido o cobrado por partes, la cocina ve «1 x Pizza». */
    private static function pedido(Comanda $comanda, int $envio): Collection
    {
        $partes = $comanda->partesCobradas()->pluck('id');
        $detalles = ComandaDetalle::query()->whereIn('comanda_id', [$comanda->id, ...$partes])
            ->where('envio', $envio)->whereNull('anulado_en')->orderBy('id')->get();

        return ! $comanda->dividida() && $partes->isEmpty() ? $detalles : $detalles
            ->groupBy(fn (ComandaDetalle $d) => $d->claveDePlato())
            ->map(fn (Collection $iguales) => $iguales->first()->setAttribute('cantidad', $iguales->reduce(fn (string $s, ComandaDetalle $d) => bcadd($s, (string) $d->cantidad, 3), '0')))
            ->values();
    }

    /** El aviso va a donde salió el plato. @return array<int, self> */
    public static function anulacionPorArea(Comanda $comanda, ComandaDetalle $detalle): array
    {
        $datos = [...self::datos($comanda, ($detalle->anulado_en ?? now())->format('d/m/Y h:i A')), 'Motivo: '.$detalle->motivo_anulacion];

        return self::porArea(collect([$detalle]), fn (Collection $suyos, int $id, ?string $area): self => new self(
            self::ANULACION, '*** ANULADO: NO PREPARAR ***', $comanda->titulo(), $datos, self::lineas($suyos, false), null, null, areaId: $id, area: $area,
        ));
    }

    /**
     * Reparte las líneas. Un combo se divide: la hamburguesa a cocina y su refresco a la barra; lo que
     * trae y no tiene área va donde diga el combo. Nota y extras salen en todas sus partes.
     *
     * @param  Collection<int, ComandaDetalle>  $detalles
     * @param  callable(Collection<int, ComandaDetalle>, int, ?string): self  $documento
     * @return array<int, self>
     */
    private static function porArea(Collection $detalles, callable $documento): array
    {
        $detalles = EloquentCollection::make($detalles)->loadMissing([
            'producto.areaComanda', 'producto.categoria.areaComanda', 'producto.combo.componentePresentacion',
            'producto.combo.componente.areaComanda', 'producto.combo.componente.categoria.areaComanda',
        ]);
        $reparto = $nombres = [];
        $nombrar = function (?Producto $p) use (&$nombres): int {
            $destino = $p?->destinoComanda() ?? 0;
            if ($destino > 0) {
                $nombres[$destino] = ($p->destinoPropio() !== null ? $p : $p->categoria)->areaComanda->nombre;
            }

            return $destino;
        };

        foreach ($detalles as $d) {
            $base = $nombrar($d->producto);

            if (! $d->incluye) {
                $reparto[$base][] = $d;

                continue;
            }

            $destinos = [];
            foreach ($d->producto?->combo ?? [] as $parte) {
                $destinos[$parte->texto()] = $nombrar($parte->componente) ?: $base;
            }

            $partes = [];
            foreach ($d->incluye as $texto) {
                $partes[$destinos[$texto] ?? $base][] = $texto;
            }

            foreach ($partes as $destino => $textos) {
                $reparto[$destino][] = (clone $d)->setAttribute('incluye', $textos);
            }
        }

        unset($reparto[-1]);
        ksort($reparto);

        return collect($reparto)->map(fn (array $suyos, int $id) => $documento(collect($suyos), $id, $nombres[$id] ?? null))->all();
    }

    /** Con $cuenta, solo esa parte de una cuenta dividida. */
    public static function cuenta(Comanda $comanda, ?int $cuenta = null): self
    {
        $t = app(ComandaService::class)->totales($comanda, $cuenta);
        $empresa = $comanda->empresa;

        return new self(
            self::CUENTA,
            (string) ($empresa->nombre_comercial ?: $empresa->razon_social),
            $comanda->titulo().($cuenta === null ? '' : " - Cuenta {$cuenta}"),
            self::datos($comanda, now()->format('d/m/Y h:i A')),
            self::lineas($comanda->detalles()->whereNull('anulado_en')->when($cuenta !== null, fn ($q) => $q->where('cuenta', $cuenta))->get(), true),
            number_format((float) $t['total'], 2),
            'Esta cuenta no es un comprobante fiscal.',
            self::resumen($t),
        );
    }

    /** Ofertas (los artículos van a su precio) e ITBIS. @param array<string, mixed> $t  @return array<string, string> */
    private static function resumen(array $t): array
    {
        $ofertas = [];
        foreach ($t['ofertas'] as $nombre => $monto) {
            $ofertas['Oferta '.mb_strimwidth((string) $nombre, 0, 24, '...')] = '-'.number_format((float) $monto, 2);
        }

        return (float) $t['total_itbis'] <= 0 ? $ofertas : [
            ...$ofertas,
            'Monto bruto' => number_format((float) $t['subtotal'], 2),
            'ITBIS' => number_format((float) $t['total_itbis'], 2),
        ];
    }

    /** @return array<int, string> */
    private static function datos(Comanda $comanda, string $hora): array
    {
        return array_values(array_filter([
            $comanda->etiquetaNumero().($comanda->mesa?->area ? ' - '.$comanda->mesa->area->nombre : ''),
            $hora,
            'Atiende: '.$comanda->mesero?->name,
            $comanda->telefono ? 'Tel: '.$comanda->telefono : null,
            $comanda->direccion ? 'Dir: '.$comanda->direccion : null,
        ]));
    }

    /**
     * `detalle`: lo que trae el combo y los extras. En la cuenta, los extras llevan su precio (ya está
     * sumado en el importe).
     *
     * @return array<int, array{cantidad: string, descripcion: string, detalle: array<int, string>, nota: ?string, importe: ?string}>
     */
    private static function lineas(Collection $detalles, bool $conPrecio): array
    {
        return $detalles->map(fn (ComandaDetalle $d) => [
            'cantidad' => $d->cantidadTexto(),
            'descripcion' => $d->descripcion,
            'detalle' => [
                ...($d->incluye ?? []),
                ...array_map(fn (array $e) => '+ '.$e['nombre'].($conPrecio && (float) $e['precio'] > 0 ? ' ('.number_format((float) $e['precio'], 2).')' : ''), $d->extras ?? []),
            ],
            'nota' => $conPrecio ? null : $d->nota,
            'importe' => $conPrecio ? number_format((float) $d->importe(), 2) : null,
        ])->values()->all();
    }
}
