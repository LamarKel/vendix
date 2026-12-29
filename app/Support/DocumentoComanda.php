<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Comanda;
use App\Models\ComandaDetalle;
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
        /** @var array<string, string> Del subtotal al total; vacío si no hay ITBIS que explicar. */
        public readonly array $resumen = [],
    ) {}

    public static function cocina(Comanda $comanda, int $envio, bool $reimpresion = false): self
    {
        $detalles = $comanda->detalles()->where('envio', $envio)->whereNull('anulado_en')->get();
        $hora = $detalles->first()?->enviado_en ?? now();

        return new self(
            self::COCINA,
            'COMANDA'.($reimpresion ? ' (COPIA)' : ($envio > 1 ? ' (ADICIONAL)' : '')),
            $comanda->titulo(),
            self::datos($comanda, $hora->format('d/m/Y h:i A')),
            self::lineas($detalles, false),
            null,
            null,
        );
    }

    public static function anulacion(Comanda $comanda, ComandaDetalle $detalle): self
    {
        return new self(
            self::ANULACION,
            '*** ANULADO: NO PREPARAR ***',
            $comanda->titulo(),
            [...self::datos($comanda, ($detalle->anulado_en ?? now())->format('d/m/Y h:i A')), 'Motivo: '.$detalle->motivo_anulacion],
            self::lineas(collect([$detalle]), false),
            null,
            null,
        );
    }

    public static function cuenta(Comanda $comanda): self
    {
        $empresa = $comanda->empresa;

        return new self(
            self::CUENTA,
            (string) ($empresa->nombre_comercial ?: $empresa->razon_social),
            $comanda->titulo(),
            self::datos($comanda, now()->format('d/m/Y h:i A')),
            self::lineas($comanda->detalles()->whereNull('anulado_en')->get(), true),
            number_format((float) $comanda->total, 2),
            'Esta cuenta no es un comprobante fiscal.',
            self::resumen($comanda),
        );
    }

    /** @return array<string, string> */
    private static function resumen(Comanda $comanda): array
    {
        $t = app(\App\Services\ComandaService::class)->totales($comanda);

        return (float) $t['total_itbis'] <= 0 ? [] : [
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
