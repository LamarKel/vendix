<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EstadoEntrega;
use App\Enums\EstadoVenta;
use App\Enums\MotivoMovimientoCaja;
use App\Models\ArqueoCaja;
use App\Models\EntregaDelivery;
use App\Models\Empresa;
use App\Models\MovimientoCaja;
use App\Models\Producto;
use App\Models\TurnoDelivery;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Delivery de colmado/minimarket.
 *
 * - Abrir turno: el fondo de cambio SALE de la caja de quien lo abre (movimiento de caja).
 * - Las ventas que cobra el motorista no cuentan como efectivo de la caja (ArqueoCajaService::resumen
 *   las excluye): ese dinero lo trae el motorista.
 * - Cerrar turno: lo contado (fondo + efectivo cobrado) ENTRA a la caja de quien cierra.
 */
class DeliveryService
{
    public const CODIGO_ENVIO = 'ENVIO';

    public function abrirTurno(Empresa $empresa, ArqueoCaja $arqueo, User $abiertoPor, int $motoristaId, string $fondo): TurnoDelivery
    {
        if (! $abiertoPor->can('delivery.gestionar')) {
            throw new RuntimeException('No tienes permiso para abrir turnos de delivery.');
        }

        if ((int) $arqueo->empresa_id !== (int) $empresa->id || ! $arqueo->estaAbierto()) {
            throw new RuntimeException('Necesitas tu caja abierta para entregar el fondo de cambio.');
        }

        $motorista = User::query()->where('empresa_id', $empresa->id)->where('activo', true)
            ->where('es_motorista', true)->find($motoristaId);
        if ($motorista === null) {
            throw new RuntimeException('Ese empleado no está marcado como motorista.');
        }

        $fondo = $this->moneda($fondo);
        if (bccomp($fondo, '0', 2) < 0 || bccomp($fondo, '999999', 2) > 0) {
            throw new RuntimeException('El fondo de cambio no es válido.');
        }

        return DB::transaction(function () use ($empresa, $arqueo, $abiertoPor, $motorista, $fondo) {
            $caja = ArqueoCaja::whereKey($arqueo->id)->lockForUpdate()->first();
            if ($caja === null || ! $caja->estaAbierto()) {
                throw new RuntimeException('La caja ya está cerrada.');
            }

            $yaAbierto = TurnoDelivery::where('empresa_id', $empresa->id)->where('motorista_id', $motorista->id)
                ->where('estado', 'abierto')->lockForUpdate()->exists();
            if ($yaAbierto) {
                throw new RuntimeException("{$motorista->name} ya tiene un delivery abierto.");
            }

            if (bccomp($fondo, '0', 2) > 0) {
                $disponible = app(ArqueoCajaService::class)->resumen($caja)['efectivo_esperado'];
                if (bccomp($fondo, (string) $disponible, 2) > 0) {
                    throw new RuntimeException('No hay suficiente efectivo en la caja para ese fondo (hay RD$ '.number_format((float) $disponible, 2).').');
                }

                MovimientoCaja::create([
                    'empresa_id' => $empresa->id,
                    'arqueo_caja_id' => $caja->id,
                    'user_id' => $abiertoPor->id,
                    'autorizado_por' => $abiertoPor->id,
                    'tipo' => 'salida',
                    'motivo' => MotivoMovimientoCaja::FONDO_DELIVERY,
                    'monto' => $fondo,
                    'concepto' => "Fondo de cambio a delivery: {$motorista->name}",
                ]);
            }

            return TurnoDelivery::create([
                'empresa_id' => $empresa->id,
                'motorista_id' => $motorista->id,
                'abierto_por' => $abiertoPor->id,
                'arqueo_caja_id' => $caja->id,
                'fondo' => $fondo,
                'estado' => 'abierto',
                'abierto_en' => now(),
            ]);
        });
    }

    /**
     * Liga una venta recién registrada a un turno abierto. Debe llamarse dentro de la misma
     * transacción que registra la venta (si falla, la venta no queda).
     *
     * @param  array{turno_id: int|string, direccion: string, telefono?: ?string, cliente_nombre?: ?string, cobra_motorista?: bool}  $datos
     */
    public function asignar(Empresa $empresa, Venta $venta, array $datos): EntregaDelivery
    {
        $turno = TurnoDelivery::where('empresa_id', $empresa->id)->where('estado', 'abierto')
            ->lockForUpdate()->find((int) ($datos['turno_id'] ?? 0));
        if ($turno === null) {
            throw new RuntimeException('Ese motorista ya no tiene el delivery abierto. Elige otro.');
        }

        $direccion = trim((string) ($datos['direccion'] ?? ''));
        if (mb_strlen($direccion) < 3) {
            throw new RuntimeException('Escribe la dirección del delivery.');
        }

        if ((int) $venta->empresa_id !== (int) $empresa->id) {
            throw new RuntimeException('La venta no pertenece a esta empresa.');
        }

        return EntregaDelivery::create([
            'empresa_id' => $empresa->id,
            'venta_id' => $venta->id,
            'turno_delivery_id' => $turno->id,
            'estado' => EstadoEntrega::PENDIENTE,
            'cliente_nombre' => mb_substr(trim((string) ($datos['cliente_nombre'] ?? '')), 0, 150) ?: null,
            'telefono' => mb_substr(trim((string) ($datos['telefono'] ?? '')), 0, 30) ?: null,
            'direccion' => mb_substr($direccion, 0, 255),
            'cobra_motorista' => (bool) ($datos['cobra_motorista'] ?? false),
        ]);
    }

    public function cambiarEstado(Empresa $empresa, int $entregaId, EstadoEntrega $estado, User $usuario): EntregaDelivery
    {
        if (! $usuario->can('delivery.gestionar') && ! $usuario->can('delivery.asignar')) {
            throw new RuntimeException('No tienes permiso para mover entregas.');
        }

        return DB::transaction(function () use ($empresa, $entregaId, $estado, $usuario) {
            $entrega = EntregaDelivery::where('empresa_id', $empresa->id)->lockForUpdate()->find($entregaId);
            if ($entrega === null) {
                throw new RuntimeException('Esa entrega no existe.');
            }

            if (! $entrega->estado->abierta()) {
                throw new RuntimeException('Esa entrega ya terminó ('.$entrega->estado->etiqueta().').');
            }

            if ($estado === EstadoEntrega::DEVUELTO) {
                if (! $usuario->can('ventas.anular') && ! $usuario->can('delivery.gestionar')) {
                    throw new RuntimeException('Solo un supervisor puede marcar un delivery como devuelto.');
                }
                // Devuelto = la venta se anula y la mercancía vuelve al inventario.
                app(VentaService::class)->anular($entrega->venta, 'Delivery devuelto', $usuario->id);
            }

            $entrega->update([
                'estado' => $estado,
                'salio_en' => $estado === EstadoEntrega::EN_CAMINO ? now() : $entrega->salio_en,
                'entregado_en' => $estado === EstadoEntrega::ENTREGADO ? now() : $entrega->entregado_en,
            ]);

            return $entrega;
        });
    }

    /**
     * Cuánto debe traer el motorista: fondo + efectivo neto (cobrado − vuelto) de las entregas
     * que él cobró y quedaron entregadas.
     *
     * @return array{fondo: string, efectivo_cobrado: string, otros_metodos: string, esperado: string, entregadas: int, devueltas: int, abiertas: int, envios: string}
     */
    public function resumen(TurnoDelivery $turno): array
    {
        $cobradas = Venta::query()
            ->join('entregas_delivery as ed', 'ed.venta_id', '=', 'ventas.id')
            ->where('ed.turno_delivery_id', $turno->id)
            ->where('ed.estado', EstadoEntrega::ENTREGADO->value)
            ->where('ed.cobra_motorista', true)
            ->where('ventas.estado', '!=', EstadoVenta::ANULADA->value)
            ->selectRaw(<<<'SQL'
                COALESCE(SUM(
                    CASE
                        WHEN ventas.forma_pago = 'mixto' THEN COALESCE(ventas.monto_efectivo, 0)
                        WHEN ventas.forma_pago = 'efectivo' THEN COALESCE(ventas.monto_efectivo, ventas.total)
                        ELSE 0
                    END
                ), 0) - COALESCE(SUM(ventas.vuelto), 0) as efectivo,
                COALESCE(SUM(ventas.total), 0) as total
            SQL)->first();

        $efectivo = $this->moneda((string) ($cobradas->efectivo ?? '0'));
        $total = $this->moneda((string) ($cobradas->total ?? '0'));

        $conteos = $turno->entregas()->selectRaw('estado, COUNT(*) as n')->groupBy('estado')->pluck('n', 'estado');

        $envios = Venta::query()
            ->join('entregas_delivery as ed', 'ed.venta_id', '=', 'ventas.id')
            ->join('detalle_ventas as dv', 'dv.venta_id', '=', 'ventas.id')
            ->join('productos as p', 'p.id', '=', 'dv.producto_id')
            ->where('ed.turno_delivery_id', $turno->id)
            ->where('ventas.estado', '!=', EstadoVenta::ANULADA->value)
            ->where('p.codigo', self::CODIGO_ENVIO)
            ->sum('dv.subtotal');

        return [
            'fondo' => $this->moneda((string) $turno->fondo),
            'efectivo_cobrado' => $efectivo,
            'otros_metodos' => bcsub($total, $efectivo, 2),
            'esperado' => bcadd((string) $turno->fondo, $efectivo, 2),
            'entregadas' => (int) ($conteos[EstadoEntrega::ENTREGADO->value] ?? 0),
            'devueltas' => (int) ($conteos[EstadoEntrega::DEVUELTO->value] ?? 0),
            'abiertas' => (int) (($conteos[EstadoEntrega::PENDIENTE->value] ?? 0) + ($conteos[EstadoEntrega::EN_CAMINO->value] ?? 0)),
            'envios' => $this->moneda((string) $envios),
        ];
    }

    /** @param  array<string, int>|null  $conteoBilletes */
    public function cerrarTurno(Empresa $empresa, int $turnoId, ArqueoCaja $arqueo, User $usuario, string $contado, ?array $conteoBilletes = null, string $notas = ''): TurnoDelivery
    {
        if (! $usuario->can('delivery.gestionar')) {
            throw new RuntimeException('No tienes permiso para cerrar turnos de delivery.');
        }

        if ((int) $arqueo->empresa_id !== (int) $empresa->id || ! $arqueo->estaAbierto()) {
            throw new RuntimeException('Necesitas tu caja abierta para recibir el dinero del motorista.');
        }

        $contado = $this->moneda($contado);
        if (bccomp($contado, '0', 2) < 0) {
            throw new RuntimeException('El monto contado no es válido.');
        }

        return DB::transaction(function () use ($empresa, $turnoId, $arqueo, $usuario, $contado, $conteoBilletes, $notas) {
            $turno = TurnoDelivery::where('empresa_id', $empresa->id)->lockForUpdate()->find($turnoId);
            if ($turno === null || ! $turno->estaAbierto()) {
                throw new RuntimeException('Ese delivery ya está cerrado.');
            }

            $caja = ArqueoCaja::whereKey($arqueo->id)->lockForUpdate()->first();
            if ($caja === null || ! $caja->estaAbierto()) {
                throw new RuntimeException('La caja ya está cerrada.');
            }

            $r = $this->resumen($turno);
            if ($r['abiertas'] > 0) {
                throw new RuntimeException("Quedan {$r['abiertas']} entrega(s) sin terminar: márcalas como entregadas o devueltas.");
            }

            if (bccomp($contado, '0', 2) > 0) {
                MovimientoCaja::create([
                    'empresa_id' => $empresa->id,
                    'arqueo_caja_id' => $caja->id,
                    'user_id' => $usuario->id,
                    'tipo' => 'entrada',
                    'motivo' => MotivoMovimientoCaja::LIQUIDACION_DELIVERY,
                    'monto' => $contado,
                    'concepto' => 'Liquidación de delivery: '.$turno->motorista?->name,
                ]);
            }

            $turno->update([
                'estado' => 'cerrado',
                'cerrado_en' => now(),
                'cerrado_por' => $usuario->id,
                'arqueo_cierre_id' => $caja->id,
                'efectivo_esperado' => $r['esperado'],
                'efectivo_contado' => $contado,
                'diferencia' => bcsub($contado, $r['esperado'], 2),
                'conteo_billetes' => $conteoBilletes ? array_filter($conteoBilletes, fn ($n) => (int) $n > 0) : null,
                'notas' => trim($notas) ?: null,
            ]);

            return $turno;
        });
    }

    /** Producto de servicio "Envío a domicilio": su precio (editable en Productos) es el cargo. */
    public function productoEnvio(Empresa $empresa): Producto
    {
        return Producto::firstOrCreate(
            ['empresa_id' => $empresa->id, 'codigo' => self::CODIGO_ENVIO],
            [
                'nombre' => 'Envío a domicilio',
                'tipo' => 'servicio',
                'precio' => '50.00',
                'costo' => '0.00',
                'tasa_itbis' => '18', // el régimen de la empresa (informal, B, e-CF) decide si se cobra
                'controla_stock' => false,
                'activo' => true,
            ],
        );
    }

    private function moneda(string $monto): string
    {
        return bcadd(is_numeric($monto) ? $monto : '0', '0', 2);
    }
}
