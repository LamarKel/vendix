<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\DestinoDevolucion;
use App\Enums\EstadoFiscal;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Enums\FormaReembolso;
use App\Enums\OrigenMovimiento;
use App\Enums\OrigenVenta;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoMovimiento;
use App\Enums\TipoPago;
use App\Enums\TipoVenta;
use App\Exceptions\ArqueoCajaCerradoException;
use App\Exceptions\CuentaConPagosRegistradosException;
use App\Exceptions\SecuenciaNcfAgotadaException;
use App\Exceptions\StockInsuficienteException;
use App\Exceptions\VentaInvalidaException;
use App\Exceptions\VentaYaAnuladaException;
use App\Jobs\EnviarEcfJob;
use App\Models\ArqueoCaja;
use App\Models\Caja;
use App\Models\Cliente;
use App\Models\Descuento;
use App\Models\DetalleVentaConsumo;
use App\Models\Empresa;
use App\Models\EmpresaConfiguracion;
use App\Models\Localidad;
use App\Models\Producto;
use App\Models\ProductoComponente;
use App\Models\ProductoPresentacion;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Venta;
use App\Strategies\Impuesto\ConItbisIncluido;
use App\Strategies\Impuesto\ImpuestoStrategy;
use App\Strategies\Impuesto\SinItbisIncluido;
use App\Support\Respaldo\OperacionesRespaldo;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class VentaService
{
    public function __construct(
        private readonly SecuenciaNcfService $ncfService,
        private readonly InventarioService $inventarioService,
        private readonly CuentaPorCobrarService $cuentaPorCobrarService,
        private readonly PromocionService $promocionService,
        private readonly LocalidadService $localidades,
    ) {}

    /** Solo al reproducir en el VPS una venta hecha sin internet en una PC de respaldo. */
    private ?string $ncfDelRespaldo = null;

    private ?CarbonInterface $fechaDelRespaldo = null;

    /**
     * VPS: vuelve a registrar una venta que una PC de respaldo hizo sin internet, con el NCF que
     * ya salió impreso (de su bloque apartado) y la hora real. El inventario puede quedar en
     * negativo: la mercancía ya salió de la tienda y la venta no se puede rechazar.
     */
    public function registrarDesdeRespaldo(array $datos, Empresa $empresa, ?string $ncf, CarbonInterface $fecha): Venta
    {
        $this->ncfDelRespaldo = $ncf;
        $this->fechaDelRespaldo = $fecha;

        try {
            return $this->registrar($datos, $empresa);
        } finally {
            $this->ncfDelRespaldo = null;
            $this->fechaDelRespaldo = null;
        }
    }

    /**
     * Registra una venta completa: valida, calcula ITBIS, asigna e-NCF, crea la cabecera y el
     * detalle, y descuenta inventario — todo dentro de una única transacción atómica.
     *
     * @param  array{
     *   cliente_id?: int|null,
     *   user_id?: int|null,
     *   tipo_comprobante?: TipoComprobante|string|null,
     *   sin_comprobante?: bool,
     *   ncf_modifica?: string|null,
     *   descuento_global?: string|float|int|null,
     *   descuento_id?: int|null,
     *   forma_pago?: FormaPago|string|null,
     *   monto_efectivo?: string|float|null,
     *   monto_tarjeta?: string|float|null,
     *   aprobacion_tarjeta?: string|null,
     *   monto_transferencia?: string|float|null,
     *   vuelto?: string|float|null,
     *   arqueo_caja_id?: int|null,
     *   caja_id?: int|null,
     *   permite_precio_cero?: bool,
     *   lineas: array<int, array{
     *     producto_id: int,
     *     presentacion_id?: int|null,
     *     cantidad: float,
     *     precio_unitario?: string|float|int|null,
     *     descuento?: string|float|int|null,
     *     extras?: array<int, array<string, mixed>>,
     *   }>,
     * } $datos
     *
     * extras: copia de ExtrasService::resolver(), solo desde un service (nunca del navegador). Su
     * precio ya viene sumado en precio_unitario.
     *
     * $empresa: quien llama la resuelve explícitamente (Filament::getTenant() en el panel) — este
     * service no asume ningún tenant ambiente, para poder invocarse igual desde una cola o un
     * comando. Su EmpresaConfiguracion decide comportamiento fiscal (ITBIS, tipo por defecto,
     * moneda).
     *
     * cliente_id null = venta al portador (permitida salvo que el comprobante o el crédito exijan
     * cliente). sin_comprobante = true registra la venta sin NCF (tipo_comprobante null), solo si
     * la empresa lo habilitó (EmpresaConfiguracion::permite_ventas_sin_comprobante); no se usa
     * tipo_comprobante => null para esto porque null ya significa "el tipo por defecto".
     *
     * @throws VentaInvalidaException
     * @throws SecuenciaNcfAgotadaException
     * @throws StockInsuficienteException
     */
    public function registrar(array $datos, Empresa $empresa): Venta
    {
        return DB::transaction(function () use ($datos, $empresa) {
            $config = $empresa->config();
            $usaEcf = $empresa->usaEcf();

            $lineas = $datos['lineas'] ?? [];

            if (empty($lineas)) {
                throw new VentaInvalidaException('La venta debe tener al menos una línea.');
            }

            // Sin cliente_id = venta al portador. Si viene uno, es client-controllable: se
            // revalida que sea de esta empresa y esté activo.
            $cliente = null;

            if (filled($datos['cliente_id'] ?? null)) {
                $cliente = Cliente::where('empresa_id', $empresa->id)->find($datos['cliente_id']);

                if ($cliente === null || ! $cliente->activo) {
                    throw new VentaInvalidaException('El cliente indicado no existe o está inactivo.');
                }
            }

            $cajaId = $this->resolverCaja($datos['caja_id'] ?? null, $empresa);

            // Sucursal de la venta: la de la caja, si no la del usuario, si no la principal. La
            // venta descuenta de la localidad de VENTA de esa sucursal (lo comparten todas sus cajas).
            $sucursal = $this->localidades->sucursalDe(
                $empresa,
                filled($datos['user_id'] ?? null) ? User::where('empresa_id', $empresa->id)->find($datos['user_id']) : null,
                $cajaId !== null ? Caja::find($cajaId) : null,
            );
            $localidadVenta = $this->localidades->localidadDeVenta($sucursal);

            $sinComprobante = (bool) ($datos['sin_comprobante'] ?? false);

            if ($sinComprobante && ! $config->permite_ventas_sin_comprobante) {
                throw new VentaInvalidaException('Esta empresa no tiene habilitadas las ventas sin comprobante fiscal: elige un tipo de comprobante.');
            }

            $tipoComprobante = $sinComprobante
                ? null
                : $this->resolverTipoComprobante($datos['tipo_comprobante'] ?? null, $config, $usaEcf);

            // Defensa en profundidad: tipo_comprobante puede venir de una propiedad Livewire
            // pública (PuntoDeVenta::$tipoComprobante) o de una futura API — nunca confiar en que
            // el cliente solo mande tipos de venta. Sin esto, una venta podría consumir (y
            // "quemar") la secuencia NCF de Compras (41), Gastos Menores (43) o Pagos al
            // Exterior (47/B17), que le pertenece a un flujo completamente distinto.
            if ($tipoComprobante !== null && ! $tipoComprobante->esDeVenta()) {
                throw new VentaInvalidaException(
                    "El tipo de comprobante {$tipoComprobante->value} ({$tipoComprobante->etiqueta()}) no es válido para una venta."
                );
            }

            // Una empresa sin e-CF habilitado no puede transmitir nada al PAC: solo puede emitir
            // comprobantes físicos (tipo B). El selector del POS/la config ya filtran esto (ver
            // PuntoDeVenta::tiposComprobante()); esta es la defensa de última línea si igual
            // llega un tipo electrónico explícito (Livewire público, API futura).
            if ($tipoComprobante?->esElectronico() && ! $usaEcf) {
                throw new VentaInvalidaException(
                    "Esta empresa no tiene facturación electrónica habilitada; usa un comprobante físico (tipo B) en vez de {$tipoComprobante->value} ({$tipoComprobante->etiqueta()})."
                );
            }

            // Nota de Crédito (34) y Nota de Débito (33) existen para MODIFICAR un e-CF ya
            // emitido: la norma DGII exige declarar cuál (NCFModificado en el XML/JSON, ver
            // EcfBuilder::idDoc()). Se valida contra una venta real de esta misma empresa —igual
            // que cliente_id/producto_id, ncf_modifica viene del formulario y es client-controllable.
            $ncfModifica = $sinComprobante ? null : ($datos['ncf_modifica'] ?? null);

            if ($tipoComprobante?->esNotaCredito() || $tipoComprobante?->esNotaDebito()) {
                if (blank($ncfModifica)) {
                    throw new VentaInvalidaException(
                        "El tipo de comprobante {$tipoComprobante->value} ({$tipoComprobante->etiqueta()}) requiere indicar el NCF que modifica."
                    );
                }

                $existeNcfOriginal = Venta::where('empresa_id', $empresa->id)
                    ->where('ncf', $ncfModifica)
                    ->exists();

                if (! $existeNcfOriginal) {
                    throw new VentaInvalidaException(
                        "El NCF {$ncfModifica} que se pretende modificar no existe en una venta de esta empresa."
                    );
                }
            }

            $estrategia = $config->precio_incluye_itbis ? new ConItbisIncluido : new SinItbisIncluido;
            $permitePrecioCero = (bool) ($datos['permite_precio_cero'] ?? false);

            [$detalles, $productosLineas, $acumulado, $descuentoGlobal, $descuentoId, $descuentoPorcentaje] = $this->calcularLineas($datos, $lineas, $config, $estrategia, $empresa, $permitePrecioCero, $cliente);

            $total = $this->calcularTotalFinal($acumulado, $descuentoGlobal);

            // La regla de RNC obligatorio (Crédito Fiscal siempre; Consumo desde
            // Venta::UMBRAL_CONSUMO) es de la NORMA DGII sobre el TIPO de comprobante, no una
            // particularidad del e-CF: aplica igual a un B01/B02 físico. Antes de consumir el
            // NCF: si el comprador falta, no tiene sentido "quemarlo" (el PAC lo rechazaría en
            // el caso electrónico; en el físico, sería un comprobante mal emitido igual).
            $this->validarComprador($tipoComprobante, $cliente, $total);

            $tipoPago = $datos['tipo_pago'] ?? TipoPago::CONTADO;
            $tipoPago = $tipoPago instanceof TipoPago ? $tipoPago : TipoPago::from((int) $tipoPago);

            // La cuenta por cobrar se abre a nombre de alguien: un crédito al portador no se
            // podría cobrar.
            if ($tipoPago === TipoPago::CREDITO && $cliente === null) {
                throw new VentaInvalidaException('Una venta a crédito requiere seleccionar un cliente.');
            }

            $datos = $this->resolverPago($datos, $total, $tipoPago);

            $conTarjeta = $tipoPago === TipoPago::CONTADO && ((float) ($datos['monto_tarjeta'] ?? 0) > 0
                || in_array($datos['forma_pago'] ?? null, [FormaPago::TARJETA, FormaPago::TARJETA->value], true));
            $aprobacion = $conTarjeta ? self::normalizarAprobacion($datos['aprobacion_tarjeta'] ?? null) : null;

            // Se asigna DESPUÉS de validar: si algo más falla y la transacción hace rollback, el
            // NCF no se "quema" (el contador también se revierte). Todo tipo_comprobante de venta
            // —físico o electrónico— consume una secuencia real: la diferencia entre B y E es
            // solo si el comprobante se transmite al PAC (ver VentaObserver, que dispara
            // EnviarEcfJob únicamente cuando esElectronica()).
            // Sin comprobante no consume secuencia: la venta queda sin NCF.
            $ncf = $this->fechaDelRespaldo !== null
                ? ($tipoComprobante !== null ? $this->ncfDelRespaldo : null)
                : ($tipoComprobante !== null ? $this->ncfService->siguiente($tipoComprobante, $empresa) : null);

            $fechaLimitePago = $tipoPago === TipoPago::CREDITO
                ? ($datos['fecha_limite_pago'] ?? now()->addDays(30)->toDateString())
                : null;

            $venta = Venta::create([
                // Explícito en vez de depender de que Filament haya asociado el tenant: este
                // service puede invocarse fuera de una request de panel (colas, comandos, tests).
                'empresa_id' => $empresa->id,
                'cliente_id' => $cliente?->id,
                'user_id' => $datos['user_id'] ?? null,
                'tipo_comprobante' => $tipoComprobante,
                'ncf' => $ncf,
                'ncf_modifica' => $ncfModifica,
                'forma_pago' => $datos['forma_pago'] ?? FormaPago::EFECTIVO,
                'monto_efectivo' => $datos['monto_efectivo'] ?? null,
                'monto_tarjeta' => $datos['monto_tarjeta'] ?? null,
                'monto_transferencia' => $datos['monto_transferencia'] ?? null,
                'vuelto' => $datos['vuelto'] ?? null,
                'aprobacion_tarjeta' => $aprobacion,
                'arqueo_caja_id' => $datos['arqueo_caja_id'] ?? null,
                'caja_id' => $cajaId,
                'sucursal_id' => $sucursal->id,
                // Lo fija quien llama (POS, heladería, lavandería...), nunca el navegador.
                'origen' => $this->resolverOrigen($datos['origen'] ?? null),
                'tipo_pago' => $tipoPago,
                'fecha_limite_pago' => $fechaLimitePago,
                'fecha' => $this->fechaDelRespaldo ?? now(),
                'moneda' => $config->moneda,
                'subtotal' => $acumulado['subtotal'],
                'descuento' => $descuentoGlobal,
                'descuento_id' => $descuentoId,
                'descuento_autorizado_por' => $descuentoId !== null ? $this->resolverAutorizadorDescuento($datos['descuento_autorizado_por'] ?? null, $empresa) : null,
                'descuento_porcentaje' => $descuentoPorcentaje,
                'monto_gravado_18' => $acumulado['monto_gravado_18'],
                'monto_gravado_16' => $acumulado['monto_gravado_16'],
                'monto_gravado_0' => $acumulado['monto_gravado_0'],
                'monto_exento' => $acumulado['monto_exento'],
                'itbis_18' => $acumulado['itbis_18'],
                'itbis_16' => $acumulado['itbis_16'],
                'total_itbis' => $acumulado['total_itbis'],
                'total' => $total,
                'estado' => EstadoVenta::EMITIDA,
                // Todo tipo_comprobante ELECTRÓNICO queda PENDIENTE de transmitir: VentaObserver
                // dispara EnviarEcfJob (a cola, sin bloquear el cobro) al ver esElectronica() +
                // PENDIENTE. Un comprobante FÍSICO (tipo B) nunca se transmite al PAC, así que su
                // estado fiscal no aplica — independientemente de si la empresa usa e-CF. Lo mismo
                // una venta sin comprobante.
                'estado_fiscal' => $tipoComprobante?->esElectronico() ? EstadoFiscal::PENDIENTE : EstadoFiscal::NO_APLICA,
            ]);

            // Combos, recetas y extras: qué más sale del inventario y cuánto cuesta cada línea.
            [$detalles, $consumos] = $this->calcularConsumos($detalles, $productosLineas, $empresa);

            // Las claves "_promocion_*" son metadata para el POS (qué promoción tocó cada línea),
            // no columnas de detalle_ventas: se quitan antes de insertar.
            $creados = $venta->detalles()->createMany(array_map(
                fn (array $detalle) => array_filter($detalle, fn (string $clave) => ! str_starts_with($clave, '_'), ARRAY_FILTER_USE_KEY),
                $detalles,
            ));

            // Vender sin stock solo si la empresa lo activó: la salida queda marcada en el Kardex.
            // Sin internet (respaldo) o al subir lo vendido así, la mercancía ya salió: la copia
            // local del inventario puede ir atrasada y la venta no se puede rechazar.
            $permitirNegativo = $config->permite_stock_negativo
                || $this->fechaDelRespaldo !== null
                || OperacionesRespaldo::activo();

            $salidas = [];

            foreach ($consumos as $i => $lineaConsumos) {
                foreach ($lineaConsumos as $id => $consumo) {
                    $creados[$i]->consumos()->create(['producto_id' => $id, 'cantidad' => $consumo['cantidad']]);
                    $salidas[$id] = ['producto' => $consumo['producto'], 'cantidad' => bcadd($salidas[$id]['cantidad'] ?? '0', $consumo['cantidad'], 3)];
                }
            }

            // Varios platos comparten ingredientes: bloquear todo de una vez y en el mismo orden evita
            // que dos cajas cobrando a la vez se traben entre sí.
            if ($salidas !== []) {
                Producto::whereIn('id', [...array_keys($salidas), ...array_map(fn (array $l) => $l['producto']->id, $productosLineas)])
                    ->orderBy('id')->lockForUpdate()->pluck('id');
            }

            foreach ($productosLineas as $item) {
                $this->inventarioService->registrarMovimiento(
                    $item['producto'],
                    TipoMovimiento::SALIDA,
                    OrigenMovimiento::VENTA,
                    $item['cantidad'],
                    $venta->id,
                    $datos['user_id'] ?? null,
                    permitirNegativo: $permitirNegativo,
                    localidad: $localidadVenta,
                );
            }

            // Un ingrediente nunca impide cobrar: el plato ya se sirvió y lo normal es que falte
            // registrar la compra. Queda en negativo y sale en las alertas.
            foreach ($salidas as $salida) {
                $this->inventarioService->registrarMovimiento(
                    $salida['producto'],
                    TipoMovimiento::SALIDA,
                    OrigenMovimiento::VENTA,
                    $salida['cantidad'],
                    $venta->id,
                    $datos['user_id'] ?? null,
                    $salida['producto']->es_insumo ? 'Ingrediente de lo vendido' : 'En combo, receta o extra',
                    permitirNegativo: $permitirNegativo || $salida['producto']->es_insumo,
                    localidad: $localidadVenta,
                );
            }

            if ($tipoPago === TipoPago::CREDITO) {
                $this->cuentaPorCobrarService->crearDesdeVenta($venta);
            }

            // Sin internet en una PC de respaldo: se anota para subirla al VPS (misma transacción).
            OperacionesRespaldo::anotar('venta', [
                'datos' => $datos,
                'ncf' => $ncf,
                'fecha' => $venta->fecha?->toIso8601String() ?? now()->toIso8601String(),
            ], $venta->id);

            return $venta->load('detalles.producto', 'cliente');
        });
    }

    /**
     * e-CF rechazado por la DGII: su e-NCF no se puede reusar. La venta (líneas, pago, stock y
     * caja) queda igual y se emite con el siguiente número de la misma secuencia; el rechazado
     * queda en `ncf_rechazados` con su motivo. Si el rechazo fue por el comprador (RNC mal
     * digitado, suspendido...), se puede cambiar el cliente en el mismo paso.
     *
     * @throws VentaInvalidaException
     */
    public function reemitirRechazada(Venta $venta, ?int $clienteId = null, ?int $userId = null): Venta
    {
        $venta = DB::transaction(function () use ($venta, $clienteId, $userId) {
            $venta = Venta::lockForUpdate()->findOrFail($venta->id);

            if ($venta->estaAnulada() || ! $venta->rechazadaPorLaDgii()) {
                throw new VentaInvalidaException('Solo una venta con e-CF rechazado por la DGII se vuelve a emitir con otro e-NCF.');
            }

            $empresa = $venta->empresa;

            if ($clienteId !== null && $clienteId !== $venta->cliente_id) {
                $cliente = Cliente::where('empresa_id', $empresa->id)->find($clienteId)
                    ?? throw new VentaInvalidaException('El cliente no pertenece a esta empresa.');

                if ($venta->tipo_pago === TipoPago::CREDITO) {
                    throw new VentaInvalidaException('Esta venta tiene una cuenta por cobrar a nombre del cliente actual: no se puede cambiar de cliente.');
                }

                $venta->cliente_id = $cliente->id;
            }

            $venta->setRelation('cliente', $venta->cliente()->first());

            if ($venta->requiereComprador() && blank($venta->cliente?->documento)) {
                throw new VentaInvalidaException('Este comprobante requiere un cliente con RNC o cédula.');
            }

            $historial = $venta->ncf_rechazados ?? [];
            $historial[] = [
                'ncf' => $venta->ncf,
                'motivo' => $venta->ecf_respuesta['mensajes'][0]['valor'] ?? $venta->ecf_respuesta['error'] ?? null,
                'rechazado_en' => now()->toIso8601String(),
                'user_id' => $userId,
            ];

            $venta->fill([
                'ncf' => $this->ncfService->siguiente($venta->tipo_comprobante, $empresa),
                'ncf_rechazados' => $historial,
                'estado_fiscal' => EstadoFiscal::PENDIENTE,
                'pac_id' => null,
                'ecf_track_id' => null,
                'codigo_seguridad' => null,
                'dgii_url' => null,
                'xml_url' => null,
                'ecf_enviado_en' => null,
                'ecf_fecha_firma' => null,
                'ecf_respuesta' => null,
            ])->save();

            return $venta;
        });

        // Fuera de la transacción: el job lee la venta ya guardada.
        EnviarEcfJob::dispatch($venta)->afterCommit();

        return $venta->refresh();
    }

    /**
     * Número de aprobación del voucher: opcional, letras y números, hasta 12 por tarjeta. El tope evita que
     * alguien guarde el número de la tarjeta del cliente (13 a 19 dígitos), que nunca debe quedar en el sistema.
     */
    public static function normalizarAprobacion(mixed $valor): ?string
    {
        $codigos = is_scalar($valor) ? array_filter(array_map(trim(...), explode(',', (string) $valor)), 'filled') : [];

        foreach ($codigos as $codigo) {
            if (! preg_match('/^[A-Za-z0-9-]{1,12}$/', $codigo)) {
                throw new VentaInvalidaException('El número de aprobación lleva solo letras y números, hasta 12. No escribas el número de la tarjeta.');
            }
        }

        if (count($codigos) > 20) {
            throw new VentaInvalidaException('Son demasiados números de aprobación para una sola factura.');
        }

        return $codigos === [] ? null : mb_strtoupper(implode(', ', $codigos));
    }

    /** Anota o corrige la aprobación después de cobrar. No toca montos ni lo enviado a la DGII. */
    public function anotarAprobacion(Venta $venta, ?string $aprobacion): Venta
    {
        if (! $venta->conTarjeta()) {
            throw new VentaInvalidaException('Esta venta no se pagó con tarjeta.');
        }

        $venta->update(['aprobacion_tarjeta' => self::normalizarAprobacion($aprobacion)]);

        return $venta;
    }

    /**
     * Normaliza lo cobrado de contado en un solo lugar: ningún monto negativo, tarjeta + transferencia no
     * pasan del total (solo el efectivo da vuelto), lo recibido cubre el total y el vuelto se recalcula.
     * Son los montos que se declaran en el e-CF y cuadran la caja.
     */
    private function resolverPago(array $datos, string $total, TipoPago $tipoPago): array
    {
        $dinero = fn ($valor): string => blank($valor) ? '0.00' : number_format((float) $valor, 2, '.', '');

        foreach (['monto_efectivo' => 'efectivo', 'monto_tarjeta' => 'tarjeta', 'monto_transferencia' => 'transferencia'] as $campo => $nombre) {
            if (bccomp($dinero($datos[$campo] ?? null), '0', 2) < 0) {
                throw new VentaInvalidaException("El monto en {$nombre} no puede ser negativo.");
            }
        }

        // Sin montos (forma de pago pura): el total completo. Lo vendido sin internet ya se cobró: no se rechaza.
        if ($tipoPago !== TipoPago::CONTADO || $this->fechaDelRespaldo !== null
            || collect(['monto_efectivo', 'monto_tarjeta', 'monto_transferencia'])->every(fn ($c) => blank($datos[$c] ?? null))) {
            return $datos;
        }

        $efectivo = $dinero($datos['monto_efectivo'] ?? null);
        $noEfectivo = bcadd($dinero($datos['monto_tarjeta'] ?? null), $dinero($datos['monto_transferencia'] ?? null), 2);
        $recibido = bcadd($efectivo, $noEfectivo, 2);

        if (bccomp($noEfectivo, $total, 2) > 0) {
            throw new VentaInvalidaException('Lo pagado con tarjeta o transferencia (RD$ '.number_format((float) $noEfectivo, 2).') pasa del total (RD$ '.number_format((float) $total, 2).').');
        }

        if (bccomp($recibido, $total, 2) < 0) {
            throw new VentaInvalidaException('Lo recibido (RD$ '.number_format((float) $recibido, 2).') no cubre el total (RD$ '.number_format((float) $total, 2).').');
        }

        $vuelto = bcsub($recibido, $total, 2);
        $datos['vuelto'] = bccomp($vuelto, '0', 2) > 0 ? $vuelto : null;

        return $datos;
    }

    /**
     * Calcula el mismo desglose de ITBIS y totales que produciría registrar(), SIN persistir
     * nada (no asigna e-NCF, no crea Venta/DetalleVenta, no mueve stock). Pensado para previews
     * de UI (p. ej. el POS) que deben coincidir exactamente con lo que se guardará.
     *
     * @param  array{
     *   descuento_global?: string|float|int|null,
     *   descuento_id?: int|null,
     *   permite_precio_cero?: bool,
     *   lineas: array<int, array{
     *     producto_id: int,
     *     presentacion_id?: int|null,
     *     cantidad: float,
     *     precio_unitario?: string|float|int|null,
     *     descuento?: string|float|int|null,
     *   }>,
     * } $datos
     * @return array<string, string>
     *
     * @throws VentaInvalidaException
     */
    public function previsualizar(array $datos, Empresa $empresa): array
    {
        $config = $empresa->config();
        $lineas = $datos['lineas'] ?? [];

        if (empty($lineas)) {
            throw new VentaInvalidaException('La venta debe tener al menos una línea.');
        }

        $estrategia = $config->precio_incluye_itbis ? new ConItbisIncluido : new SinItbisIncluido;
        $permitePrecioCero = (bool) ($datos['permite_precio_cero'] ?? false);

        $cliente = filled($datos['cliente_id'] ?? null)
            ? Cliente::where('empresa_id', $empresa->id)->find($datos['cliente_id'])
            : null;

        [, , $acumulado, $descuentoGlobal, , , $promociones] = $this->calcularLineas($datos, $lineas, $config, $estrategia, $empresa, $permitePrecioCero, $cliente);

        return [
            ...$acumulado,
            // Nombre de cada oferta => lo que descontó (ya restado del subtotal).
            'ofertas' => collect($promociones)->groupBy('nombre')->map(fn ($g) => $g->reduce(fn (string $s, array $p) => bcadd($s, $p['descuento_aplicado'], 2), '0'))->all(),
            'descuento' => $descuentoGlobal,
            'total' => $this->calcularTotalFinal($acumulado, $descuentoGlobal),
        ];
    }

    /**
     * Anula una venta: repone el stock de cada línea y marca la venta como ANULADA. Según su
     * situación fiscal:
     *
     * - e-CF ya aceptado por la DGII (ACEPTADO / ACEPTADO_CONDICIONAL / RFCE): además emite una
     *   Nota de Crédito electrónica (e-CF 34) que la anula ante la DGII — ver emitirNotaCredito().
     *   La venta original conserva su estado_fiscal: para la DGII sigue siendo válida, la Nota es
     *   la que la contrarresta.
     * - e-CF todavía en trámite (PENDIENTE / EN_PROCESO): se rechaza; hay que esperar la
     *   respuesta de la DGII para saber si hace falta Nota de Crédito.
     * - e-CF rechazado, comprobante físico (tipo B) o venta sin comprobante: anulación interna
     *   simple, sin Nota de Crédito (el NCF queda como anulado).
     *
     * @throws VentaYaAnuladaException
     * @throws VentaInvalidaException
     * @throws ArqueoCajaCerradoException
     * @throws CuentaConPagosRegistradosException
     * @throws SecuenciaNcfAgotadaException si hace falta Nota de Crédito y no hay secuencia 34
     */
    public function anular(Venta $venta, string $motivo, ?int $userId = null, ?string $tipoAnulacion608 = null): Venta
    {
        // Queda en motivo_anulacion (608, auditoría) y, si hay Nota de Crédito, viaja a la DGII
        // como RazonModificacion: nunca en blanco.
        if (blank($motivo)) {
            throw new VentaInvalidaException('Debe indicar el motivo de la anulación.');
        }

        return DB::transaction(function () use ($venta, $motivo, $userId, $tipoAnulacion608) {
            // Bloquea la fila: dos anulaciones simultáneas no pueden emitir dos Notas de Crédito
            // ni reponer el stock dos veces.
            $venta = Venta::query()->lockForUpdate()->findOrFail($venta->id);

            // Ya salió mercancía con conduce: anular repondría stock que no está en el patio.
            if ($venta->despachos()->exists()) {
                throw new VentaInvalidaException('Esta factura ya tiene mercancía despachada (conduce). Haz una devolución por lo que el cliente regrese.');
            }

            if ($venta->estaAnulada()) {
                throw new VentaYaAnuladaException("La venta #{$venta->id} ya fue anulada anteriormente.");
            }

            if ($venta->esNotaCreditoDeAnulacion()) {
                throw new VentaInvalidaException(
                    "El documento #{$venta->id} es una Nota de Crédito de anulación: no se anula (la venta que anuló ya no se puede revivir)."
                );
            }

            // Para comprobantes físicos (tipo B), el tipo de anulación es obligatorio porque va al
            // Formato 608 de la DGII. Los e-CF no van al 608 (se anulan vía Nota de Crédito E34),
            // así que no lo necesitan. Se valida antes de tocar CxC o stock, y contra el catálogo
            // de la DGII: el código viene del formulario y es client-controllable.
            if ($venta->tipo_comprobante?->esFisico()
                && ! array_key_exists((string) $tipoAnulacion608, ReporteService::TIPO_ANULACION_608)) {
                throw new VentaInvalidaException(
                    'Debe seleccionar un tipo de anulación válido para el reporte 608 (comprobante físico).'
                );
            }

            $requiereNotaCredito = $venta->esElectronica() && $venta->estado_fiscal->esAceptado();

            if ($venta->esElectronica() && $venta->estado_fiscal->estaEnTramite()) {
                throw new VentaInvalidaException(
                    "Espere a que la DGII procese la venta #{$venta->id} ({$venta->ncf}) antes de anularla: si la acepta, la anulación requiere una Nota de Crédito."
                );
            }

            if ($venta->arqueoCaja?->estaCerrado()) {
                throw new ArqueoCajaCerradoException(
                    "No se puede anular la venta #{$venta->id}: pertenece a un arqueo de caja ya cerrado."
                );
            }

            $cuentaPorCobrar = $venta->cuentaPorCobrar;

            if ($cuentaPorCobrar !== null && bccomp((string) $cuentaPorCobrar->monto_pagado, '0', 2) > 0) {
                throw new CuentaConPagosRegistradosException(
                    "No se puede anular la venta #{$venta->id}: su cuenta por cobrar ya tiene pagos registrados."
                );
            }

            $cuentaPorCobrar?->delete();

            // Antes de tocar stock: si no hay secuencia 34 disponible, SecuenciaNcfAgotadaException
            // revierte todo y la venta queda intacta.
            if ($requiereNotaCredito) {
                $this->emitirNotaCredito($venta, $userId);
            }

            foreach ($this->consumosDe($venta) as $consumo) {
                $this->inventarioService->registrarMovimiento(
                    $consumo['producto'],
                    TipoMovimiento::ENTRADA,
                    OrigenMovimiento::ANULACION,
                    $consumo['cantidad'],
                    $venta->id,
                    $userId,
                    $motivo,
                    localidad: $this->localidadVentaDe($venta),
                );
            }

            foreach ($venta->detalles as $detalle) {
                $producto = $detalle->producto;

                if ($producto !== null) {
                    $this->inventarioService->registrarMovimiento(
                        $producto,
                        TipoMovimiento::ENTRADA,
                        OrigenMovimiento::ANULACION,
                        bcmul((string) $detalle->cantidad, (string) $detalle->factor, 3),
                        $venta->id,
                        $userId,
                        $motivo,
                        localidad: $this->localidadVentaDe($venta),
                    );
                }
            }

            $venta->update([
                'estado' => EstadoVenta::ANULADA,
                'motivo_anulacion' => $motivo,
                'anulada_en' => now(),
                'anulada_por' => $userId,
                'tipo_anulacion_608' => $venta->tipo_comprobante?->esFisico() ? $tipoAnulacion608 : null,
            ]);

            return $venta->refresh();
        });
    }

    /**
     * Nota de Crédito electrónica (e-CF 34) que anula TOTALMENTE una venta ya aceptada por la
     * DGII: una fila más de ventas, con las mismas líneas y montos que la original (en positivo:
     * el tipo 34 ya indica que es un crédito), ncf_modifica = e-NCF de la original y
     * venta_modificada_id apuntando a ella. VentaObserver la despacha al PAC igual que cualquier
     * e-CF PENDIENTE. No mueve stock (lo repone anular()) ni cuenta en la caja (sin arqueo): es un
     * documento fiscal, no una operación de caja.
     */
    private function emitirNotaCredito(Venta $venta, ?int $userId): Venta
    {
        $empresa = $venta->empresa;

        $notaCredito = Venta::create([
            'empresa_id' => $venta->empresa_id,
            'origen' => $venta->origen,
            'sucursal_id' => $venta->sucursal_id,
            'cliente_id' => $venta->cliente_id,
            'user_id' => $userId,
            'tipo_comprobante' => TipoComprobante::NOTA_CREDITO,
            'ncf' => $this->ncfService->siguiente(TipoComprobante::NOTA_CREDITO, $empresa),
            'ncf_modifica' => $venta->ncf,
            'venta_modificada_id' => $venta->id,
            'forma_pago' => $venta->forma_pago,
            'tipo_pago' => $venta->tipo_pago,
            'fecha_limite_pago' => $venta->fecha_limite_pago,
            'fecha' => now(),
            'moneda' => $venta->moneda,
            'tasa_cambio' => $venta->tasa_cambio,
            'subtotal' => $venta->subtotal,
            'descuento' => $venta->descuento,
            'monto_gravado_18' => $venta->monto_gravado_18,
            'monto_gravado_16' => $venta->monto_gravado_16,
            'monto_gravado_0' => $venta->monto_gravado_0,
            'monto_exento' => $venta->monto_exento,
            'itbis_18' => $venta->itbis_18,
            'itbis_16' => $venta->itbis_16,
            'total_itbis' => $venta->total_itbis,
            'total' => $venta->total,
            'estado' => EstadoVenta::EMITIDA,
            'estado_fiscal' => EstadoFiscal::PENDIENTE,
        ]);

        $notaCredito->detalles()->createMany(
            $venta->detalles->map(fn ($detalle) => $detalle->only([
                'producto_id', 'presentacion_id', 'descripcion', 'cantidad', 'factor',
                'precio_unitario', 'descuento', 'tasa_itbis', 'itbis_monto', 'subtotal', 'costo_unitario',
            ]))->all()
        );

        return $notaCredito;
    }

    /**
     * Nota de Débito electrónica (e-CF 33): cargo adicional sobre una venta ya aceptada por la
     * DGII. Los montos van positivos (es un cargo, no un crédito). No mueve inventario (no hay
     * producto físico que entre o salga, es un ajuste de precio).
     *
     * @param  array<int, array{producto_id: int, cantidad: float|int, monto: string|float}>  $detalles
     *
     * @throws VentaInvalidaException
     * @throws SecuenciaNcfAgotadaException
     */
    public function emitirNotaDebito(Venta $ventaOriginal, Empresa $empresa, array $detalles, string $motivo): Venta
    {
        $this->validarVentaModificable($ventaOriginal, esNotaDebito: true);

        if (empty($detalles)) {
            throw new VentaInvalidaException('Debe incluir al menos un ítem en la Nota de Débito.');
        }

        if (blank($motivo)) {
            throw new VentaInvalidaException('El motivo es obligatorio para Notas de Débito.');
        }

        return DB::transaction(function () use ($ventaOriginal, $empresa, $detalles, $motivo) {
            $config = $empresa->config();
            // E33 si la venta es electrónica, B03 si es física.
            // Recargada y bloqueada: los datos que se copian (moneda, tasa de cambio...) salen de
            // la BD, no de un modelo en memoria que puede no tener los valores por defecto.
            $ventaOriginal = Venta::query()->lockForUpdate()->findOrFail($ventaOriginal->id);
            $tipoNota = TipoComprobante::notaDebitoPara($ventaOriginal->tipo_comprobante);
            $ncf = $this->ncfService->siguiente($tipoNota, $empresa);

            $acumulado = [
                'subtotal' => '0.00', 'monto_gravado_18' => '0.00', 'monto_gravado_16' => '0.00',
                'monto_gravado_0' => '0.00', 'monto_exento' => '0.00',
                'itbis_18' => '0.00', 'itbis_16' => '0.00', 'total_itbis' => '0.00',
            ];
            $detallesCrear = [];

            foreach ($detalles as $detalle) {
                $monto = $this->aMoneda($detalle['monto']);

                if (bccomp($monto, '0', 2) <= 0) {
                    throw new VentaInvalidaException('Los montos de la Nota de Débito deben ser positivos.');
                }

                $producto = Producto::where('empresa_id', $empresa->id)->findOrFail($detalle['producto_id']);
                $cantidad = (string) ($detalle['cantidad'] ?? '1');
                $tasaEfectiva = $config->aplica_itbis ? $producto->tasa_itbis : TasaItbis::CERO;
                // Redondeado, no truncado: 18 % de 10.55 = 1.899 → 1.90.
                $base = $this->bcround(bcmul($monto, $this->bcround((string) $cantidad, 4), 6));
                $itbis = $this->bcround(bcdiv(bcmul($base, (string) $tasaEfectiva->porcentaje(), 6), '100', 6));

                $acumulado['subtotal'] = bcadd($acumulado['subtotal'], $base, 2);
                $acumulado['total_itbis'] = bcadd($acumulado['total_itbis'], $itbis, 2);

                match ($tasaEfectiva) {
                    TasaItbis::DIECIOCHO => $acumulado['monto_gravado_18'] = bcadd($acumulado['monto_gravado_18'], $base, 2),
                    TasaItbis::DIECISEIS => $acumulado['monto_gravado_16'] = bcadd($acumulado['monto_gravado_16'], $base, 2),
                    TasaItbis::CERO => $acumulado['monto_gravado_0'] = bcadd($acumulado['monto_gravado_0'], $base, 2),
                    TasaItbis::EXENTO => $acumulado['monto_exento'] = bcadd($acumulado['monto_exento'], $base, 2),
                };

                match ($tasaEfectiva) {
                    TasaItbis::DIECIOCHO => $acumulado['itbis_18'] = bcadd($acumulado['itbis_18'], $itbis, 2),
                    TasaItbis::DIECISEIS => $acumulado['itbis_16'] = bcadd($acumulado['itbis_16'], $itbis, 2),
                    TasaItbis::CERO, TasaItbis::EXENTO => null,
                };

                $detallesCrear[] = [
                    'producto_id' => $producto->id,
                    'descripcion' => $producto->nombre,
                    'cantidad' => $cantidad,
                    'factor' => 1,
                    'precio_unitario' => $monto,
                    'descuento' => '0.00',
                    'tasa_itbis' => $tasaEfectiva,
                    'itbis_monto' => $itbis,
                    'subtotal' => $base,
                ];
            }

            $total = bcadd($acumulado['subtotal'], $acumulado['total_itbis'], 2);

            $notaDebito = Venta::create([
                'empresa_id' => $empresa->id,
                'origen' => $ventaOriginal->origen,
                'sucursal_id' => $ventaOriginal->sucursal_id,
                'cliente_id' => $ventaOriginal->cliente_id,
                'user_id' => auth()->id(),
                'tipo_comprobante' => $tipoNota,
                'ncf' => $ncf,
                'ncf_modifica' => $ventaOriginal->ncf,
                'venta_modificada_id' => $ventaOriginal->id,
                'forma_pago' => $ventaOriginal->forma_pago,
                'tipo_pago' => $ventaOriginal->tipo_pago,
                'fecha' => now(),
                'moneda' => $ventaOriginal->moneda,
                'tasa_cambio' => $ventaOriginal->tasa_cambio,
                'subtotal' => $acumulado['subtotal'],
                'descuento' => '0.00',
                'monto_gravado_18' => $acumulado['monto_gravado_18'],
                'monto_gravado_16' => $acumulado['monto_gravado_16'],
                'monto_gravado_0' => $acumulado['monto_gravado_0'],
                'monto_exento' => $acumulado['monto_exento'],
                'itbis_18' => $acumulado['itbis_18'],
                'itbis_16' => $acumulado['itbis_16'],
                'total_itbis' => $acumulado['total_itbis'],
                'total' => $total,
                'estado' => EstadoVenta::EMITIDA,
                // La B03 no se transmite: su estado fiscal no aplica (la E33 va al PAC).
                'estado_fiscal' => $tipoNota->esElectronico() ? EstadoFiscal::PENDIENTE : EstadoFiscal::NO_APLICA,
                'motivo_anulacion' => $motivo,
            ]);

            $notaDebito->detalles()->createMany($detallesCrear);

            return $notaDebito;
        });
    }

    /**
     * Devolución parcial con los valores de antes (todo vuelve al inventario, reembolso por el
     * mismo medio del pago). Se mantiene por compatibilidad: el flujo completo es
     * registrarDevolucion().
     *
     * @param  array<int, array{producto_id: int, cantidad: float|int, presentacion_id?: int|null}>  $detalles
     */
    public function emitirNotaCreditoParcial(Venta $ventaOriginal, Empresa $empresa, array $detalles, string $motivo): Venta
    {
        return $this->registrarDevolucion($ventaOriginal, $empresa, $detalles, $motivo, FormaReembolso::MISMO_MEDIO);
    }

    /**
     * Devolución de un cliente, siempre en la caja de HOY (una caja cerrada no se toca): es una
     * nota de crédito que hace referencia a la venta original. Puede ser parcial.
     *
     * - Documento: E34 si la venta es electrónica (debe estar aceptada), B04 si es física, o una
     *   devolución interna sin NCF si la venta se hizo sin comprobante.
     * - Cada línea vuelve al inventario o va a merma (entra y sale del Kardex como pérdida).
     * - Dinero: si la venta fue a crédito, primero se rebaja lo que el cliente debe en su cuenta
     *   por cobrar; el resto se reembolsa en efectivo (sale de la caja de hoy: hace falta $arqueo
     *   abierto) o por el mismo medio del pago original.
     * - Reglas de la empresa (EmpresaConfiguracion): si acepta devoluciones, plazo en días, formas
     *   de reembolso permitidas, y monto a partir del cual hace falta el permiso
     *   ventas.devolucion_autorizar (supervisor).
     *
     * Las líneas se pueden indicar por detalle_venta_id (lo que usa la pantalla) o por
     * producto_id + presentacion_id. Ningún id se cree tal cual: todo se resuelve contra los
     * detalles de la venta original.
     *
     * @param  array<int, array{detalle_venta_id?: int, producto_id?: int, presentacion_id?: int|null, cantidad: float|int|string, destino?: string|DestinoDevolucion|null}>  $detalles
     *
     * @throws VentaInvalidaException
     * @throws SecuenciaNcfAgotadaException
     */
    public function registrarDevolucion(
        Venta $ventaOriginal,
        Empresa $empresa,
        array $detalles,
        string $motivo,
        ?FormaReembolso $reembolso = null,
        ?ArqueoCaja $arqueo = null,
        ?User $usuario = null,
    ): Venta {
        $usuario ??= auth()->user();
        $this->validarVentaModificable($ventaOriginal);

        if ((int) $ventaOriginal->empresa_id !== (int) $empresa->id) {
            throw new VentaInvalidaException('La venta no pertenece a esta empresa.');
        }

        $config = $empresa->config();

        if (! $config->acepta_devoluciones) {
            throw new VentaInvalidaException('Esta empresa no acepta devoluciones.');
        }

        if ($config->devolucion_plazo_dias !== null
            && $ventaOriginal->fecha->copy()->startOfDay()->addDays($config->devolucion_plazo_dias)->lt(now()->startOfDay())) {
            throw new VentaInvalidaException("Pasó el plazo de devolución ({$config->devolucion_plazo_dias} días desde la venta del {$ventaOriginal->fecha->format('d/m/Y')}).");
        }

        if (empty($detalles)) {
            throw new VentaInvalidaException('Debe incluir al menos un producto a devolver.');
        }

        if (blank($motivo)) {
            throw new VentaInvalidaException('El motivo es obligatorio para devoluciones parciales.');
        }

        return DB::transaction(function () use ($ventaOriginal, $empresa, $detalles, $motivo, $reembolso, $arqueo, $usuario, $config) {
            $ventaOriginal = Venta::query()->lockForUpdate()->findOrFail($ventaOriginal->id);

            $acumulado = [
                'subtotal' => '0.00', 'monto_gravado_18' => '0.00', 'monto_gravado_16' => '0.00',
                'monto_gravado_0' => '0.00', 'monto_exento' => '0.00',
                'itbis_18' => '0.00', 'itbis_16' => '0.00', 'total_itbis' => '0.00',
            ];
            $detallesCrear = [];
            $stockMovimientos = [];

            foreach ($detalles as $detalle) {
                $cantidad = (string) ($detalle['cantidad'] ?? '0');

                if (bccomp($cantidad, '0', 3) <= 0) {
                    throw new VentaInvalidaException('La cantidad a devolver debe ser mayor que cero.');
                }

                // Por detalle_venta_id (pantalla) o por producto + presentación. Siempre dentro de
                // los detalles de ESTA venta: un id de otra venta no se encuentra.
                $detalleOriginal = filled($detalle['detalle_venta_id'] ?? null)
                    ? $ventaOriginal->detalles()->whereKey($detalle['detalle_venta_id'])->first()
                    : $ventaOriginal->detalles()
                        ->where('producto_id', $detalle['producto_id'] ?? null)
                        ->when(
                            filled($detalle['presentacion_id'] ?? null),
                            fn ($q) => $q->where('presentacion_id', $detalle['presentacion_id']),
                            fn ($q) => $q->whereNull('presentacion_id'),
                        )
                        ->first();

                if ($detalleOriginal === null) {
                    throw new VentaInvalidaException('El producto no pertenece a la venta original.');
                }

                $destino = $detalle['destino'] ?? DestinoDevolucion::INVENTARIO;
                $destino = $destino instanceof DestinoDevolucion ? $destino : DestinoDevolucion::from($destino);

                // Lo ya devuelto en notas de crédito anteriores (E34, B04 o internas sin NCF; no
                // las notas de débito, que también apuntan a la venta).
                $yaDevuelto = Venta::where('venta_modificada_id', $ventaOriginal->id)
                    ->where(fn ($q) => $q->whereNull('tipo_comprobante')
                        ->orWhereIn('tipo_comprobante', [TipoComprobante::NOTA_CREDITO->value, TipoComprobante::NOTA_CREDITO_FISICA->value]))
                    ->where('estado', '!=', EstadoVenta::ANULADA)
                    ->join('detalle_ventas', 'ventas.id', '=', 'detalle_ventas.venta_id')
                    // Las devoluciones anteriores a detalle_original_id se buscan por producto.
                    ->where(fn ($q) => $q->where('detalle_ventas.detalle_original_id', $detalleOriginal->id)
                        ->orWhere(fn ($v) => $v->whereNull('detalle_ventas.detalle_original_id')
                            ->where('detalle_ventas.producto_id', $detalleOriginal->producto_id)
                            ->when(
                                $detalleOriginal->presentacion_id !== null,
                                fn ($p) => $p->where('detalle_ventas.presentacion_id', $detalleOriginal->presentacion_id),
                                fn ($p) => $p->whereNull('detalle_ventas.presentacion_id'),
                            )))
                    ->sum('detalle_ventas.cantidad');

                $disponible = bcsub((string) $detalleOriginal->cantidad, (string) $yaDevuelto, 3);

                if (bccomp($this->bcround((string) $cantidad, 3), $disponible, 3) > 0) {
                    $nombre = $detalleOriginal->descripcion;

                    throw new VentaInvalidaException(
                        "No puede devolver {$cantidad} de «{$nombre}». Disponible: {$disponible}."
                    );
                }

                $precioUnitario = (string) $detalleOriginal->precio_unitario;
                $descuentoLinea = (string) $detalleOriginal->descuento;
                $tasaEfectiva = $detalleOriginal->tasa_itbis;
                $cantidadOriginal = (string) $detalleOriginal->cantidad;
                $proporcion = bcdiv($this->bcround((string) $cantidad, 4), $cantidadOriginal, 12);
                $base = $this->bcround(bcmul((string) $detalleOriginal->subtotal, $proporcion, 6));
                $itbis = $this->bcround(bcmul((string) $detalleOriginal->itbis_monto, $proporcion, 6));

                $acumulado['subtotal'] = bcadd($acumulado['subtotal'], $base, 2);
                $acumulado['total_itbis'] = bcadd($acumulado['total_itbis'], $itbis, 2);

                match ($tasaEfectiva) {
                    TasaItbis::DIECIOCHO => $acumulado['monto_gravado_18'] = bcadd($acumulado['monto_gravado_18'], $base, 2),
                    TasaItbis::DIECISEIS => $acumulado['monto_gravado_16'] = bcadd($acumulado['monto_gravado_16'], $base, 2),
                    TasaItbis::CERO => $acumulado['monto_gravado_0'] = bcadd($acumulado['monto_gravado_0'], $base, 2),
                    TasaItbis::EXENTO => $acumulado['monto_exento'] = bcadd($acumulado['monto_exento'], $base, 2),
                };

                match ($tasaEfectiva) {
                    TasaItbis::DIECIOCHO => $acumulado['itbis_18'] = bcadd($acumulado['itbis_18'], $itbis, 2),
                    TasaItbis::DIECISEIS => $acumulado['itbis_16'] = bcadd($acumulado['itbis_16'], $itbis, 2),
                    TasaItbis::CERO, TasaItbis::EXENTO => null,
                };

                $detallesCrear[] = [
                    'producto_id' => $detalleOriginal->producto_id,
                    'presentacion_id' => $detalleOriginal->presentacion_id,
                    'descripcion' => $detalleOriginal->descripcion,
                    'cantidad' => $cantidad,
                    'factor' => $detalleOriginal->factor,
                    'precio_unitario' => $precioUnitario,
                    'descuento' => $descuentoLinea,
                    'tasa_itbis' => $tasaEfectiva,
                    'itbis_monto' => $itbis,
                    'subtotal' => $base,
                    // Lo devuelto vale lo que costó al venderse, no el costo de hoy.
                    'costo_unitario' => $detalleOriginal->costo_unitario,
                    'destino_devolucion' => $destino,
                    'detalle_original_id' => $detalleOriginal->id,
                ];

                $stockMovimientos[] = [
                    'producto' => $detalleOriginal->producto,
                    'cantidad' => bcmul($cantidad, (string) $detalleOriginal->factor, 3),
                    'destino' => $destino,
                ];

                foreach ($detalleOriginal->consumos()->with('producto')->get() as $consumo) {
                    $devuelto = $this->bcround(bcmul((string) $consumo->cantidad, $proporcion, 9), 3);

                    if (bccomp($devuelto, '0', 3) > 0) {
                        $stockMovimientos[] = ['producto' => $consumo->producto, 'cantidad' => $devuelto, 'destino' => $destino];
                    }
                }
            }

            $total = bcadd($acumulado['subtotal'], $acumulado['total_itbis'], 2);

            // Por encima del monto de la empresa hace falta un supervisor.
            if ($config->devolucion_monto_supervisor !== null
                && bccomp($total, (string) $config->devolucion_monto_supervisor, 2) > 0
                && ! ($usuario?->can('ventas.devolucion_autorizar') ?? false)) {
                throw new VentaInvalidaException(
                    'Una devolución de RD$'.number_format((float) $total, 2).' necesita la autorización de un supervisor (límite: RD$'.number_format((float) $config->devolucion_monto_supervisor, 2).').'
                );
            }

            // Venta a crédito: primero se rebaja lo que el cliente todavía debe.
            $rebajaCxc = '0.00';
            $cuenta = $ventaOriginal->tipo_pago === TipoPago::CREDITO ? $ventaOriginal->cuentaPorCobrar()->lockForUpdate()->first() : null;

            if ($cuenta !== null) {
                $pendiente = bcsub((string) $cuenta->monto_total, (string) $cuenta->monto_pagado, 2);
                $rebajaCxc = bccomp($pendiente, $total, 2) < 0 ? $pendiente : $total;
                $rebajaCxc = bccomp($rebajaCxc, '0', 2) < 0 ? '0.00' : $rebajaCxc;

                if (bccomp($rebajaCxc, '0', 2) > 0) {
                    $cuenta->update(['monto_total' => bcsub((string) $cuenta->monto_total, $rebajaCxc, 2)]);
                }
            }

            // Lo que no cubrió la cuenta por cobrar se le reembolsa al cliente.
            $aReembolsar = bcsub($total, $rebajaCxc, 2);
            $hayReembolso = bccomp($aReembolsar, '0', 2) > 0;

            if ($hayReembolso) {
                if ($reembolso === null) {
                    throw new VentaInvalidaException('Indica cómo se le devuelve el dinero al cliente.');
                }

                if (! in_array($reembolso, $config->reembolsosPermitidos(), true)) {
                    throw new VentaInvalidaException("Esta empresa no acepta reembolsos: {$reembolso->etiqueta()}.");
                }

                // El efectivo sale de la caja de hoy: tiene que haber una abierta, de esta empresa.
                if ($reembolso === FormaReembolso::EFECTIVO
                    && ($arqueo === null || ! $arqueo->estaAbierto() || (int) $arqueo->empresa_id !== (int) $empresa->id)) {
                    throw new VentaInvalidaException('Para devolver efectivo tienes que tener la caja abierta: sale de la caja de hoy.');
                }
            }

            // E34 / B04 / devolución interna sin NCF (venta sin comprobante).
            $tipoNota = TipoComprobante::notaCreditoPara($ventaOriginal->tipo_comprobante);
            $ncf = $tipoNota !== null ? $this->ncfService->siguiente($tipoNota, $empresa) : null;
            $efectivoDeCaja = $hayReembolso && $reembolso === FormaReembolso::EFECTIVO;

            $notaCredito = Venta::create([
                'empresa_id' => $empresa->id,
                'origen' => $ventaOriginal->origen,
                'sucursal_id' => $ventaOriginal->sucursal_id,
                'cliente_id' => $ventaOriginal->cliente_id,
                'user_id' => $usuario?->id,
                'tipo_comprobante' => $tipoNota,
                'ncf' => $ncf,
                'ncf_modifica' => $ventaOriginal->ncf,
                'venta_modificada_id' => $ventaOriginal->id,
                'forma_pago' => $efectivoDeCaja ? FormaPago::EFECTIVO : $ventaOriginal->forma_pago,
                'tipo_pago' => $ventaOriginal->tipo_pago,
                // Ligada a la caja de hoy solo si el efectivo salió de ella (se resta en el cierre).
                'arqueo_caja_id' => $efectivoDeCaja ? $arqueo->id : null,
                'forma_reembolso' => $hayReembolso ? $reembolso : null,
                'monto_reembolso' => $hayReembolso ? $aReembolsar : null,
                'monto_rebaja_cxc' => bccomp($rebajaCxc, '0', 2) > 0 ? $rebajaCxc : null,
                'fecha' => now(),
                'moneda' => $ventaOriginal->moneda,
                'tasa_cambio' => $ventaOriginal->tasa_cambio,
                'subtotal' => $acumulado['subtotal'],
                'descuento' => '0.00',
                'monto_gravado_18' => $acumulado['monto_gravado_18'],
                'monto_gravado_16' => $acumulado['monto_gravado_16'],
                'monto_gravado_0' => $acumulado['monto_gravado_0'],
                'monto_exento' => $acumulado['monto_exento'],
                'itbis_18' => $acumulado['itbis_18'],
                'itbis_16' => $acumulado['itbis_16'],
                'total_itbis' => $acumulado['total_itbis'],
                'total' => $total,
                'estado' => EstadoVenta::EMITIDA,
                // Solo la E34 va al PAC; la B04 y la devolución interna no se transmiten.
                'estado_fiscal' => $tipoNota?->esElectronico() ? EstadoFiscal::PENDIENTE : EstadoFiscal::NO_APLICA,
                'motivo_anulacion' => $motivo,
            ]);

            $notaCredito->detalles()->createMany($detallesCrear);

            foreach ($stockMovimientos as $mov) {
                if ($mov['producto'] === null) {
                    continue;
                }

                $this->inventarioService->registrarMovimiento(
                    $mov['producto'],
                    TipoMovimiento::ENTRADA,
                    OrigenMovimiento::DEVOLUCION_VENTA,
                    $mov['cantidad'],
                    $notaCredito->id,
                    $usuario?->id,
                    $motivo,
                    localidad: $this->localidadVentaDe($ventaOriginal),
                );

                // Dañado o vencido: no vuelve a la venta. Sale como merma, con su costo, para que
                // la pérdida quede en el Kardex.
                if ($mov['destino'] === DestinoDevolucion::MERMA) {
                    $this->inventarioService->registrarMovimiento(
                        $mov['producto'],
                        TipoMovimiento::SALIDA,
                        OrigenMovimiento::MERMA,
                        $mov['cantidad'],
                        $notaCredito->id,
                        $usuario?->id,
                        "Merma por devolución: {$motivo}",
                        localidad: $this->localidadVentaDe($ventaOriginal),
                    );
                }
            }

            return $notaCredito;
        });
    }

    /**
     * Validaciones comunes para notas de débito y devoluciones: la venta no puede estar anulada ni
     * ser ella misma una nota; si es electrónica, la DGII tiene que haberla aceptado. Una venta
     * física (tipo B) admite B04/B03 y una sin comprobante admite devolución interna (pero no
     * nota de débito: no hay NCF que modificar).
     */
    private function validarVentaModificable(Venta $venta, bool $esNotaDebito = false): void
    {
        if ($venta->estaAnulada()) {
            throw new VentaInvalidaException('No se puede emitir una nota sobre una venta anulada.');
        }

        if ($venta->esNotaCreditoDeAnulacion()) {
            throw new VentaInvalidaException('No se puede emitir una nota sobre otra nota.');
        }

        if ($venta->esElectronica() && ! $venta->estado_fiscal->esAceptado()) {
            throw new VentaInvalidaException('La venta debe estar aceptada por la DGII.');
        }

        if ($esNotaDebito && $venta->tipo_comprobante === null) {
            throw new VentaInvalidaException('Una venta sin comprobante no admite nota de débito: no tiene NCF que modificar.');
        }
    }

    // -------------------------------------------------------------------------

    /**
     * Crédito Fiscal (31) siempre exige RNC del comprador; Consumo (32) lo exige desde
     * Venta::UMBRAL_CONSUMO; Regímenes Especiales y Gubernamental exigen al menos un cliente (ver
     * Venta::requiereCliente()). Sin comprobante no exige nada. Se evalúa sobre una Venta "en
     * memoria" (sin persistir) porque acá solo se conocen tipo_comprobante y total todavía.
     */
    private function validarComprador(?TipoComprobante $tipoComprobante, ?Cliente $cliente, string $total): void
    {
        if ($tipoComprobante === null) {
            return;
        }

        $venta = new Venta(['tipo_comprobante' => $tipoComprobante, 'total' => $total]);
        $requiereComprador = $venta->requiereComprador();

        if ($cliente === null && $venta->requiereCliente()) {
            $conDocumento = $requiereComprador ? ' con RNC/Cédula' : '';

            throw new VentaInvalidaException(
                "Este tipo de comprobante ({$tipoComprobante->value} — {$tipoComprobante->etiqueta()}) requiere seleccionar un cliente{$conDocumento}."
            );
        }

        if (! $requiereComprador || ! blank($cliente?->documento)) {
            return;
        }

        $mensaje = match (true) {
            $tipoComprobante->esConsumo() => 'Para facturas de consumo de RD$250,000 o más, el cliente con RNC/Cédula es obligatorio.',
            $tipoComprobante->esElectronico() => "La Factura de Crédito Fiscal (e-CF {$tipoComprobante->value}) requiere un cliente con RNC/Cédula.",
            default => "La Factura de Crédito Fiscal ({$tipoComprobante->value}) requiere un cliente con RNC/Cédula.",
        };

        throw new VentaInvalidaException($mensaje);
    }

    /**
     * caja_id viene del selector de caja del POS táctil (client-controllable): igual que
     * cliente_id, se revalida que la caja sea de esta empresa y esté activa.
     *
     * @throws VentaInvalidaException
     */
    /** Supervisor que autorizó el descuento: debe ser de la empresa y tener el permiso. */
    private function resolverAutorizadorDescuento(mixed $userId, Empresa $empresa): ?int
    {
        if (blank($userId)) {
            return null;
        }

        $usuario = User::where('empresa_id', $empresa->id)->find($userId);
        setPermissionsTeamId($empresa->id);

        if ($usuario === null || ! $usuario->can('ventas.autorizar_descuento')) {
            throw new VentaInvalidaException('Quien autorizó el descuento no es un supervisor de esta empresa.');
        }

        return $usuario->id;
    }

    /** Localidad de venta de la sucursal donde se hizo la venta (devoluciones y anulaciones vuelven ahí). */
    private function localidadVentaDe(Venta $venta): Localidad
    {
        $sucursal = $venta->sucursal_id !== null
            ? Sucursal::where('empresa_id', $venta->empresa_id)->find($venta->sucursal_id)
            : null;

        return $this->localidades->localidadDeVenta($sucursal ?? $this->localidades->principal($venta->empresa));
    }

    private function resolverCaja(int|string|null $cajaId, Empresa $empresa): ?int
    {
        if (blank($cajaId)) {
            return null;
        }

        $caja = Caja::where('empresa_id', $empresa->id)->where('activo', true)->find($cajaId);

        if ($caja === null) {
            throw new VentaInvalidaException('La caja indicada no existe, está inactiva, o no pertenece a esta empresa.');
        }

        return $caja->id;
    }

    private function resolverTipoComprobante(TipoComprobante|string|null $valor, EmpresaConfiguracion $config, bool $usaEcf): TipoComprobante
    {
        if ($valor instanceof TipoComprobante) {
            return $valor;
        }

        if ($valor !== null) {
            return TipoComprobante::from($valor);
        }

        return TipoComprobante::defectoParaEmpresa($config, $usaEcf);
    }

    /**
     * Pone precio_unitario en las líneas que no lo traen, con la misma regla que el POS
     * (PuntoDeVenta::recalcularTotales): precio por peso en productos pesados, precio de la
     * presentación si la hay, y si no el del producto.
     *
     * La lista de precio del cliente (activa) aplica solo al producto en su unidad base: sin
     * presentación o con la presentación base, y nunca a productos por peso. Una docena, un
     * ciento o un producto por peso conservan su propio precio, igual que en el POS.
     *
     * Un precio_unitario explícito (POS, lavandería, heladería) no se toca. Productos o
     * presentaciones que no existan o sean de otra empresa se dejan sin precio:
     * procesarLineas() los rechaza con su mensaje.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @return array<int, array<string, mixed>>
     */
    private function resolverPrecios(array $lineas, Empresa $empresa, ?Cliente $cliente): array
    {
        $sinPrecio = array_filter($lineas, fn (array $linea) => blank($linea['precio_unitario'] ?? null));

        if ($sinPrecio === []) {
            return $lineas;
        }

        $productos = Producto::where('empresa_id', $empresa->id)
            ->whereIn('id', array_filter(array_column($sinPrecio, 'producto_id')))
            ->get()
            ->keyBy('id');

        $presentaciones = ProductoPresentacion::whereIn('producto_id', $productos->keys())
            ->whereIn('id', array_filter(array_column($sinPrecio, 'presentacion_id')))
            ->get()
            ->keyBy('id');

        $listaPrecio = $cliente?->listaPrecio;
        $preciosLista = $listaPrecio !== null && $listaPrecio->activa && $listaPrecio->empresa_id === $empresa->id
            ? $listaPrecio->productos()->whereIn('productos.id', $productos->keys())->get()->keyBy('id')
            : collect();

        return array_map(function (array $linea) use ($productos, $presentaciones, $preciosLista) {
            if (filled($linea['precio_unitario'] ?? null)) {
                return $linea;
            }

            $producto = $productos->get($linea['producto_id'] ?? null);

            if ($producto === null) {
                return $linea;
            }

            $presentacion = null;

            if (filled($linea['presentacion_id'] ?? null)) {
                $presentacion = $presentaciones->get($linea['presentacion_id']);

                if ($presentacion === null || $presentacion->producto_id !== $producto->id) {
                    return $linea;
                }
            }

            $esPesado = $producto->tipo_venta === TipoVenta::PESADO;
            $aplicaLista = ! $esPesado
                && ($presentacion === null || $presentacion->es_base)
                && $preciosLista->has($producto->id);

            $linea['precio_unitario'] = $this->aMoneda(match (true) {
                $aplicaLista => $preciosLista->get($producto->id)->pivot->precio,
                $esPesado => $producto->precio_por_peso ?? $producto->precio,
                default => $presentacion?->precio ?? $producto->precio,
            });

            return $linea;
        }, $lineas);
    }

    /**
     * Valida y calcula cada línea (desglose de ITBIS + snapshot para DetalleVenta), y acumula
     * los montos que van en la cabecera de la venta.
     *
     * @param  array<int, array<string, mixed>>  $lineas
     * @return array{
     *   0: array<int, array<string, mixed>>,
     *   1: array<int, array{producto: Producto, cantidad: float}>,
     *   2: array<string, string>,
     * }
     *
     * @throws VentaInvalidaException
     */
    /**
     * Líneas + descuento global, tal como se guardan (compartido por registrar() y
     * previsualizar(), para que el POS muestre exactamente lo que se cobrará).
     *
     * El descuento global (monto fijo o % de descuento_id sobre el subtotal) se PRORRATEA como
     * descuento de cada línea ANTES de calcular el ITBIS: el impuesto va sobre lo que el cliente
     * realmente paga, y el e-CF cuadra (suma de MontoItem = MontoGravado; MontoGravado + ITBIS =
     * MontoTotal), cosa que la DGII valida. Antes se restaba después del ITBIS, lo que cobraba
     * ITBIS de más y producía e-CF con totales que no cuadraban.
     *
     * Devuelve $acumulado con 'subtotal' BRUTO (antes del descuento global) y los montos
     * gravados/ITBIS NETOS, y el descuento REAL aplicado (bruto − neto, en base sin ITBIS: puede
     * diferir por centavos del pedido por el redondeo por línea). Así venta.total sigue siendo
     * subtotal − descuento + ITBIS.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>, 2: array<string, string>, 3: string}
     *
     * @throws VentaInvalidaException
     */
    private function calcularLineas(array $datos, array $lineas, EmpresaConfiguracion $config, ImpuestoStrategy $estrategia, Empresa $empresa, bool $permitePrecioCero, ?Cliente $cliente = null): array
    {
        // Precio de cada línea resuelto ANTES de las promociones (lista de precio del cliente,
        // presentación o producto): PromocionService calcula sobre precio_unitario.
        $lineas = $this->resolverPrecios($lineas, $empresa, $cliente);

        // Aplicar promociones vigentes antes de procesar líneas: el descuento por promoción
        // se inyecta en el campo `descuento` de cada línea (mismo campo que DetalleVenta usa).
        [$lineas, $promocionesAplicadas] = $this->promocionService->aplicar($lineas, $empresa, $this->fechaDelRespaldo);

        [$detalles, $productosLineas, $acumulado] = $this->procesarLineas($lineas, $config, $estrategia, $empresa, $permitePrecioCero);

        // Propagar metadata de promociones a los detalles para trazabilidad en el POS.
        foreach ($detalles as $i => &$detalle) {
            $lineaOriginal = $lineas[$i] ?? [];
            if (isset($lineaOriginal['_promocion_id'])) {
                $detalle['_promocion_id'] = $lineaOriginal['_promocion_id'];
                $detalle['_promocion_nombre'] = $lineaOriginal['_promocion_nombre'];
                $detalle['_promocion_tipo'] = $lineaOriginal['_promocion_tipo'];
            }
        }
        unset($detalle);

        $subtotalBruto = $acumulado['subtotal'];
        $resuelto = $this->resolverDescuentoGlobal($datos, $subtotalBruto, $empresa);
        $descuentoGlobal = $resuelto['monto'];
        $descuentoId = $resuelto['id'];
        $descuentoPorcentaje = $resuelto['porcentaje'];

        // descuento_global viene de una propiedad pública del POS (client-controllable).
        if (bccomp($descuentoGlobal, '0', 2) < 0) {
            throw new VentaInvalidaException('El descuento no puede ser negativo.');
        }

        if (bccomp($descuentoGlobal, $subtotalBruto, 2) > 0) {
            throw new VentaInvalidaException(
                'El descuento (RD$ '.number_format((float) $descuentoGlobal, 2).') no puede ser mayor que el subtotal (RD$ '.number_format((float) $subtotalBruto, 2).').'
            );
        }

        if (bccomp($descuentoGlobal, '0', 2) === 0) {
            return [$detalles, $productosLineas, $acumulado, '0.00', $descuentoId, $descuentoPorcentaje, $promocionesAplicadas];
        }

        $proporcion = bcdiv($descuentoGlobal, $subtotalBruto, 12);

        [$detalles, $productosLineas, $acumulado] = $this->procesarLineas($lineas, $config, $estrategia, $empresa, $permitePrecioCero, $proporcion);

        $descuentoReal = bcsub($subtotalBruto, $acumulado['subtotal'], 2);
        $acumulado['subtotal'] = $subtotalBruto;

        return [$detalles, $productosLineas, $acumulado, $descuentoReal, $descuentoId, $descuentoPorcentaje, $promocionesAplicadas];
    }

    /**
     * $proporcionDescuentoGlobal (0..1): parte del descuento global que le toca a cada línea,
     * sobre su monto ya neto de su propio descuento, en las mismas unidades que usa la
     * estrategia (base sin ITBIS, o precio con ITBIS incluido). Ver calcularLineas().
     */
    private function procesarLineas(array $lineas, EmpresaConfiguracion $config, ImpuestoStrategy $estrategia, Empresa $empresa, bool $permitePrecioCero = false, string $proporcionDescuentoGlobal = '0'): array
    {
        // Consolidar líneas duplicadas del mismo producto+presentación+precio: el POS puede
        // mandar varias líneas del mismo ítem; sumar cantidades y descuentos evita detalles
        // repetidos. El precio va en la clave: el mismo producto puede venir con precios
        // distintos (precio manual) y, sin esto, toda la cantidad se facturaría al precio de la
        // primera línea.
        $consolidadas = [];
        foreach ($lineas as $linea) {
            $precio = filled($linea['precio_unitario'] ?? null) ? $this->aMoneda($linea['precio_unitario']) : '';
            $key = ($linea['producto_id'] ?? '').'_'.($linea['presentacion_id'] ?? '').'_'.$precio
                .(empty($linea['extras']) ? '' : '_'.md5((string) json_encode($linea['extras'])));
            if (isset($consolidadas[$key])) {
                $consolidadas[$key]['cantidad'] = bcadd(
                    (string) ($consolidadas[$key]['cantidad'] ?? '0'),
                    (string) ($linea['cantidad'] ?? '0'),
                    3
                );
                $consolidadas[$key]['descuento'] = bcadd(
                    (string) ($consolidadas[$key]['descuento'] ?? '0'),
                    (string) ($linea['descuento'] ?? '0'),
                    2
                );
            } else {
                $consolidadas[$key] = $linea;
            }
        }
        $lineas = array_values($consolidadas);

        $detalles = [];
        $productosLineas = [];
        $acumulado = [
            'subtotal' => '0.00',
            'monto_gravado_18' => '0.00',
            'monto_gravado_16' => '0.00',
            'monto_gravado_0' => '0.00',
            'monto_exento' => '0.00',
            'itbis_18' => '0.00',
            'itbis_16' => '0.00',
            'total_itbis' => '0.00',
        ];

        foreach ($lineas as $linea) {
            $cantidad = (string) ($linea['cantidad'] ?? '0');

            if (bccomp($cantidad, '0', 3) <= 0) {
                throw new VentaInvalidaException('La cantidad de cada línea debe ser mayor que cero.');
            }

            $producto = Producto::where('empresa_id', $empresa->id)->find($linea['producto_id'] ?? null);

            if ($producto === null || ! $producto->activo) {
                $idProducto = $linea['producto_id'] ?? 'desconocido';

                throw new VentaInvalidaException("El producto #{$idProducto} no existe o está inactivo.");
            }

            if ($producto->es_insumo) {
                throw new VentaInvalidaException("«{$producto->nombre}» es un ingrediente: no se vende solo.");
            }

            // presentacion_id viene del formulario/POS (client-controllable): el factor y el
            // nombre de la presentación se resuelven SIEMPRE desde la BD, nunca desde lo que
            // mande el cliente — de lo contrario se podría cobrar una caja pero descontar (y
            // facturar) como si fuera 1 unidad. La restricción producto_id = $producto->id de
            // paso impide referenciar la presentación de otro producto.
            $presentacion = null;
            $factor = '1.000';
            $descripcion = $producto->nombre;

            if (filled($linea['presentacion_id'] ?? null)) {
                $presentacion = ProductoPresentacion::where('producto_id', $producto->id)->find($linea['presentacion_id']);

                if ($presentacion === null) {
                    throw new VentaInvalidaException("La presentación indicada no existe o no pertenece a «{$producto->nombre}».");
                }

                $factor = (string) $presentacion->factor;
                $descripcion = $presentacion->es_base ? $producto->nombre : "{$producto->nombre} - {$presentacion->nombre}";
            }

            $extras = is_array($linea['extras'] ?? null) ? $linea['extras'] : [];

            if ($extras !== []) {
                $descripcion = mb_substr($descripcion.' ('.implode(', ', array_column($extras, 'nombre')).')', 0, 255);
            }

            $precioUnitario = $this->aMoneda($linea['precio_unitario'] ?? $presentacion?->precio ?? $producto->precio);

            // Guardrail contra ventas a $0 (línea vacía en el POS, error de captura, o un precio
            // de producto/presentación mal configurado): consumen NCF y mueven stock igual que
            // una venta real. El vendedor debe activar permite_precio_cero a propósito (promos,
            // regalos) para saltarse este bloqueo — nunca es el comportamiento por defecto.
            if (! $permitePrecioCero && bccomp($precioUnitario, '0.00', 2) <= 0) {
                throw new VentaInvalidaException("El precio unitario de «{$descripcion}» debe ser mayor que cero.");
            }

            // Ni siquiera con permite_precio_cero: un precio negativo es un crédito disfrazado de
            // venta (eso es una Nota de Crédito).
            if (bccomp($precioUnitario, '0.00', 2) < 0) {
                throw new VentaInvalidaException("El precio unitario de «{$descripcion}» no puede ser negativo.");
            }

            $descuentoLinea = $this->aMoneda($linea['descuento'] ?? '0');
            // Mismo redondeo que las estrategias de ITBIS (cantidad a 4 decimales, half-up).
            $brutoLinea = $this->bcround(bcmul($precioUnitario, $this->bcround($cantidad, 4), 6));

            // El descuento de línea viene del carrito del POS (client-controllable): negativo
            // subiría el precio; mayor que la línea la dejaría en negativo.
            if (bccomp($descuentoLinea, '0.00', 2) < 0) {
                throw new VentaInvalidaException("El descuento de «{$descripcion}» no puede ser negativo.");
            }

            if (bccomp($descuentoLinea, $brutoLinea, 2) > 0) {
                throw new VentaInvalidaException("El descuento de «{$descripcion}» no puede ser mayor que el importe de la línea.");
            }

            if (bccomp($proporcionDescuentoGlobal, '0', 12) > 0) {
                $parteGlobal = $this->bcround(bcmul(bcsub($brutoLinea, $descuentoLinea, 2), $proporcionDescuentoGlobal, 6));
                $descuentoLinea = bccomp(bcadd($descuentoLinea, $parteGlobal, 2), $brutoLinea, 2) > 0
                    ? $brutoLinea
                    : bcadd($descuentoLinea, $parteGlobal, 2);
            }
            $tasaEfectiva = $config->aplica_itbis ? $producto->tasa_itbis : TasaItbis::CERO;

            $desglose = $estrategia->calcular($precioUnitario, $cantidad, $descuentoLinea, $tasaEfectiva);

            $acumulado['subtotal'] = bcadd($acumulado['subtotal'], $desglose->base, 2);
            $acumulado['total_itbis'] = bcadd($acumulado['total_itbis'], $desglose->itbis, 2);

            match ($tasaEfectiva) {
                TasaItbis::DIECIOCHO => $acumulado['monto_gravado_18'] = bcadd($acumulado['monto_gravado_18'], $desglose->base, 2),
                TasaItbis::DIECISEIS => $acumulado['monto_gravado_16'] = bcadd($acumulado['monto_gravado_16'], $desglose->base, 2),
                TasaItbis::CERO => $acumulado['monto_gravado_0'] = bcadd($acumulado['monto_gravado_0'], $desglose->base, 2),
                TasaItbis::EXENTO => $acumulado['monto_exento'] = bcadd($acumulado['monto_exento'], $desglose->base, 2),
            };

            match ($tasaEfectiva) {
                TasaItbis::DIECIOCHO => $acumulado['itbis_18'] = bcadd($acumulado['itbis_18'], $desglose->itbis, 2),
                TasaItbis::DIECISEIS => $acumulado['itbis_16'] = bcadd($acumulado['itbis_16'], $desglose->itbis, 2),
                TasaItbis::CERO, TasaItbis::EXENTO => null,
            };

            $detalles[] = [
                'producto_id' => $producto->id,
                'presentacion_id' => $presentacion?->id,
                'descripcion' => $descripcion,
                'cantidad' => $cantidad,
                'factor' => $factor,
                'precio_unitario' => $precioUnitario,
                'descuento' => $descuentoLinea,
                'tasa_itbis' => $tasaEfectiva,
                'itbis_monto' => $desglose->itbis,
                'subtotal' => $desglose->base,
                // Costo del momento (sin ITBIS) por unidad VENDIDA: una caja de 24 cuesta 24
                // veces el costo base. Queda fijo en la línea para que los reportes de ganancia
                // no cambien cuando luego cambie el costo del producto.
                'costo_unitario' => $this->bcround(bcmul((string) $producto->costo, $this->bcround((string) $factor, 3), 6)),
            ];

            // El inventario SIEMPRE se mueve en unidad base: cantidad × factor (una caja de 24
            // consume 24 unidades base aunque la línea diga cantidad 1).
            $productosLineas[] = [
                'producto' => $producto, 'cantidad' => bcmul($cantidad, $factor, 3),
                'vendidas' => $cantidad, 'presentacion' => $presentacion, 'extras' => $extras,
            ];
        }

        return [$detalles, $productosLineas, $acumulado];
    }

    /**
     * Consumo de cada línea y su costo real (el de los ingredientes o de lo que trae el combo).
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<int, array{producto: Producto, cantidad: string}>>}
     */
    private function calcularConsumos(array $detalles, array $lineas, Empresa $empresa): array
    {
        $servicio = app(ConsumoService::class);
        $conPartes = ProductoComponente::where('empresa_id', $empresa->id)
            ->whereIn('producto_id', array_map(fn (array $l) => $l['producto']->id, $lineas))
            ->distinct()->pluck('producto_id')->flip();
        $consumos = [];

        foreach ($lineas as $i => $l) {
            if (! $conPartes->has($l['producto']->id) && $l['extras'] === []) {
                continue;
            }

            $consumos[$i] = $servicio->deLinea($empresa, $l['producto'], $l['presentacion'], $l['vendidas'], $l['extras']);
            $detalles[$i]['costo_unitario'] = $servicio->costo($empresa, $l['producto'], $l['presentacion'], $l['extras'])
                ?? $detalles[$i]['costo_unitario'];
        }

        return [$detalles, $consumos];
    }

    /** @return array<int, array{producto: Producto, cantidad: string}> lo que la venta sacó por combos, recetas y extras */
    private function consumosDe(Venta $venta): array
    {
        return DetalleVentaConsumo::whereIn('detalle_venta_id', $venta->detalles->modelKeys())->with('producto')->get()
            ->groupBy('producto_id')->sortKeys()
            ->map(fn ($c) => ['producto' => $c->first()->producto, 'cantidad' => $c->reduce(fn (string $s, $x) => bcadd($s, (string) $x->cantidad, 3), '0')])
            ->values()->all();
    }

    private function resolverOrigen(mixed $origen): OrigenVenta
    {
        if ($origen instanceof OrigenVenta) {
            return $origen;
        }

        return OrigenVenta::tryFrom((string) $origen) ?? OrigenVenta::POS;
    }

    /** Normaliza un valor de dinero (string|int|float) a una cadena con escala 2, vía bcmath. */
    private function aMoneda(string|int|float $valor): string
    {
        return bcadd((string) $valor, '0', 2);
    }

    /**
     * Redondeo HALF_UP puro vía bcmath (sin conversión a float).
     *
     * Reemplaza el truco anterior `bcadd($x, '0.005', 2)` que solo funcionaba
     * para 2 decimales y no manejaba negativos.
     */
    private function bcround(string $valor, int $decimales = 2): string
    {
        $offset = '0.'.str_repeat('0', $decimales).'5';

        return bccomp($valor, '0', 10) >= 0
            ? bcadd($valor, $offset, $decimales)
            : bcsub($valor, $offset, $decimales);
    }

    /**
     * Resuelve el descuento global en pesos: si viene descuento_id, se valida que el Descuento
     * pertenezca a esta empresa y esté activo (igual que cliente_id/producto_id, es
     * client-controllable) y se calcula el monto a partir de su porcentaje sobre $subtotal. Si
     * no, se usa descuento_global tal cual (monto fijo, comportamiento previo).
     *
     * @return array{monto: string, id: int|null, porcentaje: string|null}
     *
     * @throws VentaInvalidaException
     */
    private function resolverDescuentoGlobal(array $datos, string $subtotal, Empresa $empresa): array
    {
        if (blank($datos['descuento_id'] ?? null)) {
            return ['monto' => $this->aMoneda($datos['descuento_global'] ?? '0'), 'id' => null, 'porcentaje' => null];
        }

        $descuento = Descuento::where('empresa_id', $empresa->id)
            ->where('activo', true)
            ->find($datos['descuento_id']);

        if ($descuento === null) {
            throw new VentaInvalidaException('El descuento indicado no existe, está inactivo, o no pertenece a esta empresa.');
        }

        $monto = bcdiv(bcmul($subtotal, (string) $descuento->porcentaje, 4), '100', 2);

        return ['monto' => $monto, 'id' => $descuento->id, 'porcentaje' => (string) $descuento->porcentaje];
    }

    /** @param  array<string, string>  $acumulado */
    private function calcularTotalFinal(array $acumulado, string $descuentoGlobal): string
    {
        return bcadd(bcsub($acumulado['subtotal'], $descuentoGlobal, 2), $acumulado['total_itbis'], 2);
    }
}
