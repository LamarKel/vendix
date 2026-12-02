<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\EstadoConteo;
use App\Enums\EstadoEntrega;
use App\Models\Compra;
use App\Models\Conteo;
use App\Models\CuentaPorCobrar;
use App\Models\CuentaPorPagar;
use App\Models\DevolucionCompra;
use App\Models\MovimientoInventario;
use App\Models\PedidoVenta;
use App\Models\Requisicion;
use App\Models\TurnoDelivery;
use App\Models\User;
use App\Services\DeliveryService;
use Illuminate\Database\Eloquent\Model;

/**
 * Reporte imprimible genérico (un PDF por documento) para los documentos que no tienen el suyo:
 * requisiciones / movimientos internos, compras, devoluciones a proveedor, conteos, pedidos de
 * venta, cuadres de delivery, mermas y estados de cuenta de CxC/CxP.
 *
 * Cada tipo dice qué modelo carga, qué permiso pide y cómo se arma. La ruta es
 * route('documentos.pdf', [tipo, id]); el controlador verifica la empresa del registro.
 */
final class DocumentoImprimible
{
    /** tipo => [modelo, permiso] */
    public const TIPOS = [
        'requisicion' => [Requisicion::class, 'requisiciones.ver'],
        'compra' => [Compra::class, 'compras.ver'],
        'devolucion-compra' => [DevolucionCompra::class, 'devoluciones.ver'],
        'conteo' => [Conteo::class, 'conteos.ver'],
        'pedido-venta' => [PedidoVenta::class, 'pedidos.ver'],
        'cxc' => [CuentaPorCobrar::class, 'cxc.ver'],
        'cxp' => [CuentaPorPagar::class, 'cxp.ver'],
        'delivery' => [TurnoDelivery::class, 'delivery.gestionar'],
        'merma' => [MovimientoInventario::class, 'inventario.mermas'],
    ];

    /** Botón "Imprimir" (ícono de impresora, abre el PDF en otra pestaña) para tablas y vistas. */
    public static function accion(string $tipo, string $etiqueta = 'Imprimir'): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('imprimir_'.str_replace('-', '_', $tipo))
            ->label($etiqueta)
            ->tooltip($etiqueta)
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->url(fn (Model $record) => self::url($tipo, $record), shouldOpenInNewTab: true)
            ->visible(fn () => ($u = auth()->user()) !== null && self::puedeVer($tipo, $u));
    }

    public static function url(string $tipo, Model $registro): string
    {
        return route('documentos.pdf', ['tipo' => $tipo, 'id' => $registro->getKey()]);
    }

    public static function cargar(string $tipo, int $id): ?Model
    {
        [$clase] = self::TIPOS[$tipo] ?? [null];

        return $clase ? $clase::withoutGlobalScopes()->find($id) : null;
    }

    public static function puedeVer(string $tipo, User $usuario): bool
    {
        $permiso = self::TIPOS[$tipo][1] ?? null;

        // Delivery: quien solo asigna también puede ver/imprimir el cuadre.
        return $permiso !== null && ($usuario->can($permiso) || ($tipo === 'delivery' && $usuario->can('delivery.asignar')));
    }

    /** @return array<string, mixed> datos para la vista documentos/generico */
    public static function armar(string $tipo, Model $r): array
    {
        return match ($tipo) {
            'requisicion' => self::requisicion($r),
            'compra' => self::compra($r),
            'devolucion-compra' => self::devolucionCompra($r),
            'conteo' => self::conteo($r),
            'pedido-venta' => self::pedidoVenta($r),
            'cxc' => self::cuenta($r, 'Estado de cuenta por cobrar', 'Cliente', $r->cliente?->nombre, $r->venta?->ncf ?? '#'.$r->venta_id),
            'cxp' => self::cuenta($r, 'Estado de cuenta por pagar', 'Proveedor', $r->proveedor?->nombre, $r->compra?->ncf ?? '#'.$r->compra_id),
            'delivery' => self::delivery($r),
            'merma' => self::merma($r),
        };
    }

    private static function n(mixed $v, int $dec = 2): string
    {
        return number_format((float) $v, $dec);
    }

    private static function q(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.') ?: '0';
    }

    private static function etiqueta(mixed $enum): string
    {
        return is_object($enum) && method_exists($enum, 'etiqueta') ? $enum->etiqueta() : (string) ($enum?->value ?? $enum ?? '');
    }

    private static function requisicion(Requisicion $r): array
    {
        $r->load('detalles.producto', 'localidadOrigen', 'localidadDestino', 'solicitante', 'despachador', 'receptor');
        $mi = $r->esMovimientoInterno();

        return [
            'titulo' => $mi ? 'MOVIMIENTO INTERNO' : 'REQUISICIÓN',
            'numero' => $r->etiquetaNumero(),
            'datos' => array_filter([
                'Fecha' => $r->created_at?->format('d/m/Y h:i A'),
                'Desde' => $r->localidadOrigen?->nombre,
                'Hacia' => $r->localidadDestino?->nombre,
                'Estado' => self::etiqueta($r->estado),
                'Solicitó' => $r->solicitante?->name,
                'Despachó' => $r->despachador ? $r->despachador->name.' · '.$r->despachado_en?->format('d/m h:i A') : null,
                'Recibió' => $r->receptor ? $r->receptor->name.' · '.$r->recibido_en?->format('d/m h:i A') : null,
            ]),
            'columnas' => [['Código', 'l'], ['Producto', 'l'], ['Solicitado', 'r'], ['Despachado', 'r'], ['Recibido', 'r']],
            'filas' => $r->detalles->map(fn ($d) => [
                $d->producto?->codigo, $d->producto?->nombre, self::q($d->cantidad_solicitada),
                $d->cantidad_despachada !== null ? self::q($d->cantidad_despachada) : '—',
                $d->cantidad_recibida !== null ? self::q($d->cantidad_recibida) : '—',
            ])->all(),
            'totales' => ['Artículos' => (string) $r->detalles->count()],
            'notas' => $r->notas,
            'firmas' => $mi ? ['Entregó', 'Recibió'] : ['Despachado por', 'Transportado por', 'Recibido por'],
        ];
    }

    private static function compra(Compra $c): array
    {
        $c->load('detalles.producto', 'proveedor', 'user');

        return [
            'titulo' => 'COMPRA',
            'numero' => $c->ncf ?: '#'.$c->id,
            'datos' => array_filter([
                'Fecha' => $c->fecha?->format('d/m/Y'),
                'Proveedor' => $c->proveedor?->nombre,
                'RNC' => $c->proveedor?->rnc ?? null,
                'Pago' => self::etiqueta($c->tipo_pago).($c->fecha_vencimiento ? ' · vence '.$c->fecha_vencimiento->format('d/m/Y') : ''),
                'Estado' => self::etiqueta($c->estado),
                'Registró' => $c->user?->name,
            ]),
            'columnas' => [['Código', 'l'], ['Producto', 'l'], ['Cant.', 'r'], ['Costo', 'r'], ['ITBIS', 'r'], ['Subtotal', 'r']],
            'filas' => $c->detalles->map(fn ($d) => [
                $d->producto?->codigo, $d->producto?->nombre, self::q($d->cantidad), self::n($d->costo_unitario),
                self::n($d->itbis_monto), self::n($d->subtotal),
            ])->all(),
            'totales' => ['Subtotal' => self::n($c->subtotal), 'ITBIS' => self::n($c->itbis), 'TOTAL' => 'RD$ '.self::n($c->total)],
            'aviso' => $c->motivo_anulacion ? 'ANULADA: '.$c->motivo_anulacion : null,
            'firmas' => ['Recibido por', 'Revisado por'],
        ];
    }

    private static function devolucionCompra(DevolucionCompra $d): array
    {
        $d->load('detalles.producto', 'proveedor', 'compra', 'user');

        return [
            'titulo' => 'DEVOLUCIÓN A PROVEEDOR',
            'numero' => 'DV-'.str_pad((string) $d->id, 6, '0', STR_PAD_LEFT),
            'datos' => array_filter([
                'Fecha' => $d->fecha?->format('d/m/Y'),
                'Proveedor' => $d->proveedor?->nombre,
                'Compra' => $d->compra?->ncf ?? ('#'.$d->compra_id),
                'Motivo' => $d->motivo,
                'Registró' => $d->user?->name,
            ]),
            'columnas' => [['Código', 'l'], ['Producto', 'l'], ['Cant.', 'r'], ['Costo', 'r'], ['Subtotal', 'r']],
            'filas' => $d->detalles->map(fn ($x) => [
                $x->producto?->codigo, $x->producto?->nombre, self::q($x->cantidad), self::n($x->costo_unitario), self::n($x->subtotal),
            ])->all(),
            'totales' => ['Subtotal' => self::n($d->subtotal), 'ITBIS' => self::n($d->itbis), 'TOTAL' => 'RD$ '.self::n($d->total)],
            'aviso' => $d->motivo_anulacion ? 'ANULADA: '.$d->motivo_anulacion : null,
            'firmas' => ['Entregado por', 'Recibido por (proveedor)'],
        ];
    }

    private static function conteo(Conteo $c): array
    {
        $c->load('detalles.producto', 'localidad', 'asignado', 'aprobador');
        // A ciegas: mientras está abierto se imprime la HOJA DE CONTEO, sin la existencia del sistema.
        $cerrado = $c->estado === EstadoConteo::APROBADO;

        $filas = $c->detalles->map(fn ($d) => $cerrado
            ? [$d->producto?->codigo, $d->producto?->nombre, self::q($d->existencia_al_contar), self::q($d->cantidad_contada),
                self::q((float) $d->cantidad_contada - (float) $d->existencia_al_contar)]
            : [$d->producto?->codigo, $d->producto?->nombre, $d->cantidad_contada !== null ? self::q($d->cantidad_contada) : '', ''])->all();

        return [
            'titulo' => $cerrado ? 'RESULTADO DE CONTEO' : 'HOJA DE CONTEO',
            'numero' => $c->etiquetaNumero(),
            'datos' => array_filter([
                'Localidad' => $c->localidad?->nombre,
                'Estado' => self::etiqueta($c->estado),
                'Asignado a' => $c->asignado?->name,
                'Aprobó' => $c->aprobador?->name,
            ]),
            'columnas' => $cerrado
                ? [['Código', 'l'], ['Producto', 'l'], ['Sistema', 'r'], ['Contado', 'r'], ['Diferencia', 'r']]
                : [['Código', 'l'], ['Producto', 'l'], ['Contado', 'r'], ['Nota', 'l']],
            'filas' => $filas,
            'totales' => $cerrado ? ['Valor de la diferencia' => 'RD$ '.self::n($c->valor_diferencia)] : [],
            'notas' => $c->notas,
            'firmas' => ['Contado por', 'Supervisado por'],
        ];
    }

    private static function pedidoVenta(PedidoVenta $p): array
    {
        $p->load('detalles', 'vendedor');

        return [
            'titulo' => 'PEDIDO',
            'numero' => $p->etiquetaNumero(),
            'datos' => array_filter([
                'Fecha' => $p->created_at?->format('d/m/Y h:i A'),
                'Cliente' => $p->nombre_cliente,
                'Vendedor' => $p->vendedor?->name,
                'Estado' => self::etiqueta($p->estado),
            ]),
            'columnas' => [['Artículo', 'l'], ['Cant.', 'r'], ['Precio', 'r'], ['Importe', 'r']],
            'filas' => $p->detalles->map(fn ($d) => [
                $d->descripcion, self::q($d->cantidad), self::n($d->precio_estimado), self::n((float) $d->cantidad * (float) $d->precio_estimado),
            ])->all(),
            'totales' => ['TOTAL ESTIMADO' => 'RD$ '.self::n($p->total_estimado)],
            'notas' => $p->notas,
            'aviso' => 'Pase por caja con este número. Los precios se confirman al cobrar.',
            'firmas' => [],
        ];
    }

    private static function cuenta(CuentaPorCobrar|CuentaPorPagar $c, string $titulo, string $quien, ?string $nombre, string $documento): array
    {
        $c->load('pagos.user');
        $saldo = (float) $c->monto_total - (float) $c->monto_pagado;

        return [
            'titulo' => mb_strtoupper($titulo),
            'numero' => $documento,
            'datos' => array_filter([
                $quien => $nombre,
                'Emitida' => $c->fecha_emision?->format('d/m/Y'),
                'Vence' => $c->fecha_vencimiento?->format('d/m/Y'),
            ]),
            'columnas' => [['Fecha', 'l'], ['Forma de pago', 'l'], ['Referencia', 'l'], ['Estado', 'l'], ['Monto', 'r']],
            'filas' => $c->pagos->sortBy('fecha')->map(fn ($p) => [
                $p->fecha?->format('d/m/Y'), self::etiqueta($p->forma_pago), $p->referencia, self::etiqueta($p->estado), self::n($p->monto),
            ])->values()->all(),
            'totales' => ['Monto' => self::n($c->monto_total), 'Pagado' => self::n($c->monto_pagado), 'SALDO' => 'RD$ '.self::n($saldo)],
            'firmas' => [],
        ];
    }

    private static function delivery(TurnoDelivery $t): array
    {
        $t->load('motorista', 'abiertoPor', 'cerradoPor', 'entregas.venta');
        $r = app(DeliveryService::class)->resumen($t);

        return [
            'titulo' => 'CUADRE DE DELIVERY',
            'numero' => 'DL-'.str_pad((string) $t->id, 5, '0', STR_PAD_LEFT),
            'datos' => array_filter([
                'Motorista' => $t->motorista?->name,
                'Abierto' => $t->abierto_en?->format('d/m/Y h:i A').' · '.$t->abiertoPor?->name,
                'Cerrado' => $t->cerrado_en ? $t->cerrado_en->format('d/m/Y h:i A').' · '.$t->cerradoPor?->name : 'Abierto',
            ]),
            'columnas' => [['Factura', 'l'], ['Cliente / dirección', 'l'], ['Estado', 'l'], ['Cobra', 'l'], ['Total', 'r']],
            'filas' => $t->entregas->map(fn ($e) => [
                $e->venta?->ncf ?? '#'.$e->venta_id,
                trim(($e->cliente_nombre ? $e->cliente_nombre.' · ' : '').$e->direccion),
                $e->estado instanceof EstadoEntrega ? $e->estado->etiqueta() : (string) $e->estado,
                $e->cobra_motorista ? 'Motorista' : 'Caja',
                self::n($e->venta?->total),
            ])->all(),
            'totales' => array_filter([
                'Fondo de cambio' => self::n($r['fondo']),
                'Efectivo cobrado' => self::n($r['efectivo_cobrado']),
                'DEBE ENTREGAR' => 'RD$ '.self::n($r['esperado']),
                'Entregó' => $t->efectivo_contado !== null ? self::n($t->efectivo_contado) : null,
                'Diferencia' => $t->diferencia !== null ? self::n($t->diferencia) : null,
            ], fn ($v) => $v !== null),
            'notas' => $t->notas,
            'firmas' => ['Motorista', 'Recibió el dinero'],
        ];
    }

    private static function merma(MovimientoInventario $m): array
    {
        $m->load('producto', 'user');

        return [
            'titulo' => 'MERMA',
            'numero' => 'ME-'.str_pad((string) $m->id, 6, '0', STR_PAD_LEFT),
            'datos' => array_filter([
                'Fecha' => $m->created_at?->format('d/m/Y h:i A'),
                'Motivo' => self::etiqueta($m->motivo ?? null),
                'Registró' => $m->user?->name,
            ]),
            'columnas' => [['Código', 'l'], ['Producto', 'l'], ['Cantidad', 'r'], ['Costo', 'r'], ['Valor', 'r']],
            'filas' => [[
                $m->producto?->codigo, $m->producto?->nombre, self::q($m->cantidad), self::n($m->costo_unitario),
                self::n((float) $m->cantidad * (float) $m->costo_unitario),
            ]],
            'totales' => ['VALOR' => 'RD$ '.self::n((float) $m->cantidad * (float) $m->costo_unitario)],
            'notas' => $m->observacion,
            'firmas' => ['Registrado por', 'Autorizado por'],
        ];
    }
}
