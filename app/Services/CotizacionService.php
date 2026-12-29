<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EstadoCotizacion;
use App\Enums\OrigenVenta;
use App\Enums\TasaItbis;
use App\Models\Cliente;
use App\Models\Cotizacion;
use App\Models\Descuento;
use App\Models\DetalleCotizacion;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\Venta;
use App\Strategies\Impuesto\ConItbisIncluido;
use App\Strategies\Impuesto\SinItbisIncluido;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CotizacionService
{
    public function __construct(
        private readonly VentaService $ventaService,
    ) {}

    public function generarNumero(Empresa $empresa): string
    {
        // Se llama dentro de la transacción que crea el documento: bloquear la fila de la empresa
        // serializa la numeración, así dos usuarios guardando a la vez no chocan con el índice
        // único (empresa_id, numero) ni ven un error.
        Empresa::whereKey($empresa->id)->lockForUpdate()->first();

        // withTrashed: el índice único incluye los borrados; sin esto se repetiría su número.
        $ultimo = Cotizacion::withTrashed()->where('empresa_id', $empresa->id)
            ->orderByDesc('id')
            ->value('numero');

        $siguiente = $ultimo ? ((int) Str::after($ultimo, 'COT-')) + 1 : 1;

        return 'COT-'.str_pad((string) $siguiente, 5, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array{
     *   cliente_id: int|null,
     *   fecha: string,
     *   dias_vigencia: int,
     *   condiciones_pago: string|null,
     *   notas: string|null,
     *   descuento_id?: int|string|null,
     *   lineas: array<int, array{producto_id: int, cantidad: float|string, precio_unitario: float|string}>
     * } $datos
     */
    public function crear(array $datos, int $userId, Empresa $empresa): Cotizacion
    {
        $lineas = $this->lineasValidas($datos);

        return DB::transaction(function () use ($datos, $lineas, $userId, $empresa) {
            $cotizacion = Cotizacion::create([
                'empresa_id' => $empresa->id,
                'user_id' => $userId,
                'numero' => $this->generarNumero($empresa),
                'estado' => EstadoCotizacion::VIGENTE,
            ] + $this->datosCabecera($datos, $empresa));

            $this->guardarLineas($cotizacion, $lineas, $empresa);

            return $cotizacion->refresh();
        });
    }

    /** Edita una cotización abierta: reemplaza cabecera y líneas y recalcula totales. */
    public function actualizar(Cotizacion $cotizacion, array $datos, Empresa $empresa): Cotizacion
    {
        if ((int) $cotizacion->empresa_id !== (int) $empresa->id) {
            throw new RuntimeException('La cotización no pertenece a esta empresa.');
        }

        if (! $cotizacion->estado->puedeEditar() || $cotizacion->venta_id !== null) {
            throw new RuntimeException('Esta cotización ya no se puede editar.');
        }

        $lineas = $this->lineasValidas($datos);

        return DB::transaction(function () use ($cotizacion, $datos, $lineas, $empresa) {
            $cotizacion->update($this->datosCabecera($datos, $empresa));
            $cotizacion->detalles()->delete();
            $this->guardarLineas($cotizacion, $lineas, $empresa);

            return $cotizacion->refresh();
        });
    }

    public function anular(Cotizacion $cotizacion, Empresa $empresa): Cotizacion
    {
        if ((int) $cotizacion->empresa_id !== (int) $empresa->id) {
            throw new RuntimeException('La cotización no pertenece a esta empresa.');
        }

        if (! $cotizacion->estado->abierta() || $cotizacion->venta_id !== null) {
            throw new RuntimeException('Solo se puede anular una cotización que no se ha facturado.');
        }

        $cotizacion->update(['estado' => EstadoCotizacion::ANULADA]);

        return $cotizacion;
    }

    /** @return array<int, array{producto_id: int, cantidad: string, precio_unitario: string}> */
    private function lineasValidas(array $datos): array
    {
        $lineas = array_values(array_filter(
            $datos['lineas'] ?? [],
            fn (array $l) => filled($l['producto_id'] ?? null)
                && filled($l['cantidad'] ?? null)
                && filled($l['precio_unitario'] ?? null),
        ));

        if ($lineas === []) {
            throw new RuntimeException('La cotización debe tener al menos una línea.');
        }

        foreach ($lineas as $linea) {
            if (bccomp((string) $linea['cantidad'], '0', 4) <= 0 || bccomp((string) $linea['precio_unitario'], '0', 2) < 0) {
                throw new RuntimeException('Cantidad o precio inválido en una línea de la cotización.');
            }
        }

        return $lineas;
    }

    /** Cabecera común de crear/actualizar. El descuento se revalida contra la empresa. */
    private function datosCabecera(array $datos, Empresa $empresa): array
    {
        $diasVigencia = max(1, (int) ($datos['dias_vigencia'] ?? 15));
        $fecha = $datos['fecha'] ?? now()->toDateString();

        $clienteId = filled($datos['cliente_id'] ?? null) ? (int) $datos['cliente_id'] : null;
        if ($clienteId !== null && ! Cliente::where('empresa_id', $empresa->id)->whereKey($clienteId)->exists()) {
            throw new RuntimeException('El cliente seleccionado no pertenece a esta empresa.');
        }

        $descuento = null;
        if (filled($datos['descuento_id'] ?? null)) {
            $descuento = Descuento::where('empresa_id', $empresa->id)
                ->where('activo', true)
                ->where('en_cotizaciones', true)
                ->find((int) $datos['descuento_id']);

            if ($descuento === null) {
                throw new RuntimeException('Ese descuento no está disponible para cotizaciones.');
            }
        }

        return [
            'cliente_id' => $clienteId,
            'fecha' => $fecha,
            'fecha_vencimiento' => now()->parse($fecha)->addDays($diasVigencia)->toDateString(),
            'dias_vigencia' => $diasVigencia,
            'condiciones_pago' => $datos['condiciones_pago'] ?? null,
            'notas' => $datos['notas'] ?? null,
            'descuento_id' => $descuento?->id,
            'descuento_porcentaje' => $descuento ? (string) $descuento->porcentaje : '0',
        ];
    }

    /**
     * Líneas sin descuento propio; el descuento general baja la base y el ITBIS sale de la base ya
     * descontada, con la misma ImpuestoStrategy de la venta: una empresa sin ITBIS no lo cotiza y, si
     * los precios ya lo traen, se desglosa en vez de sumarse encima.
     */
    private function guardarLineas(Cotizacion $cotizacion, array $lineas, Empresa $empresa): void
    {
        $config = $empresa->config();
        $estrategia = $config->precio_incluye_itbis ? new ConItbisIncluido : new SinItbisIncluido;
        $subtotalTotal = '0';
        $netoTotal = '0';
        $itbisTotal = '0';

        foreach ($lineas as $linea) {
            $producto = Producto::where('empresa_id', $empresa->id)->findOrFail($linea['producto_id']);

            $cantidad = (string) $linea['cantidad'];
            $precio = (string) $linea['precio_unitario'];
            $tasa = $config->aplica_itbis ? $producto->tasa_itbis : TasaItbis::CERO;
            $descuentoLinea = bcadd(bcdiv(bcmul(bcmul($cantidad, $precio, 6), (string) $cotizacion->descuento_porcentaje, 6), '100', 6), '0.005', 2);
            $subtotal = $estrategia->calcular($precio, $cantidad, '0.00', $tasa)->base;
            $neto = $estrategia->calcular($precio, $cantidad, $descuentoLinea, $tasa);
            $itbis = $neto->itbis;

            DetalleCotizacion::create([
                'cotizacion_id' => $cotizacion->id,
                'producto_id' => $producto->id,
                'cantidad' => $cantidad,
                'precio_unitario' => $precio,
                'descuento' => 0,
                'itbis' => $itbis,
                'subtotal' => $subtotal,
            ]);

            $subtotalTotal = bcadd($subtotalTotal, $subtotal, 2);
            $netoTotal = bcadd($netoTotal, $neto->base, 2);
            $itbisTotal = bcadd($itbisTotal, $itbis, 2);
        }

        $cotizacion->update([
            'subtotal' => $subtotalTotal,
            'descuento' => bcsub($subtotalTotal, $netoTotal, 2),
            'itbis' => $itbisTotal,
            'total' => bcadd($netoTotal, $itbisTotal, 2),
        ]);
    }

    public function convertirAVenta(Cotizacion $cotizacion, Empresa $empresa, array $opcionesVenta = []): Venta
    {
        if ((int) $cotizacion->empresa_id !== (int) $empresa->id) {
            throw new RuntimeException('La cotización no pertenece a esta empresa.');
        }

        if (! $cotizacion->puedeConvertirse()) {
            throw new RuntimeException('La cotización no se puede convertir: debe estar aprobada y sin facturar.');
        }

        $cotizacion->load('detalles');

        return DB::transaction(function () use ($cotizacion, $empresa, $opcionesVenta) {
            $lineas = $cotizacion->detalles->map(fn (DetalleCotizacion $d) => [
                'producto_id' => $d->producto_id,
                'cantidad' => (float) $d->cantidad,
                'precio_unitario' => (float) $d->precio_unitario,
            ])->toArray();

            $venta = $this->ventaService->registrar([
                'origen' => OrigenVenta::COTIZACION,
                'cliente_id' => $cotizacion->cliente_id,
                'user_id' => auth()->id(),
                'lineas' => $lineas,
                // Sin esto la venta salía más cara que lo cotizado.
                'descuento_id' => $cotizacion->descuento_id,
                'tipo_comprobante' => $opcionesVenta['tipo_comprobante'] ?? null,
                'forma_pago' => $opcionesVenta['forma_pago'] ?? null,
                'tipo_pago' => $opcionesVenta['tipo_pago'] ?? null,
                'sin_comprobante' => $opcionesVenta['sin_comprobante'] ?? false,
            ], $empresa);

            $cotizacion->update([
                'venta_id' => $venta->id,
                'estado' => EstadoCotizacion::FACTURADA,
            ]);

            return $venta;
        });
    }

    public function duplicar(Cotizacion $cotizacion, Empresa $empresa): Cotizacion
    {
        if ((int) $cotizacion->empresa_id !== (int) $empresa->id) {
            throw new RuntimeException('La cotización no pertenece a esta empresa.');
        }

        $cotizacion->load('detalles.producto');

        // "Volver a cotizar": mismos productos y cantidades, con el precio de HOY (los inactivos
        // se omiten).
        $lineas = $cotizacion->detalles
            ->filter(fn (DetalleCotizacion $d) => $d->producto?->activo)
            ->map(fn (DetalleCotizacion $d) => [
                'producto_id' => $d->producto_id,
                'cantidad' => (string) $d->cantidad,
                'precio_unitario' => (string) $d->producto->precio,
            ])->values()->toArray();

        return $this->crear([
            'cliente_id' => $cotizacion->cliente_id,
            'fecha' => now()->toDateString(),
            'dias_vigencia' => $cotizacion->dias_vigencia,
            'condiciones_pago' => $cotizacion->condiciones_pago,
            'notas' => $cotizacion->notas,
            'descuento_id' => $cotizacion->descuentoGeneral?->activo && $cotizacion->descuentoGeneral?->en_cotizaciones ? $cotizacion->descuento_id : null,
            'lineas' => $lineas,
        ], auth()->id(), $empresa);
    }

    public function vencerExpiradas(): int
    {
        return Cotizacion::whereIn('estado', [
            EstadoCotizacion::VIGENTE->value,
            EstadoCotizacion::BORRADOR->value,
            EstadoCotizacion::ENVIADA->value,
        ])
            ->where('fecha_vencimiento', '<', now()->startOfDay())
            ->update(['estado' => EstadoCotizacion::VENCIDA->value]);
    }
}
