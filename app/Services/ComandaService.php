<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EstadoComanda;
use App\Enums\FormaPago;
use App\Enums\MotivoMerma;
use App\Enums\OrigenMovimiento;
use App\Enums\OrigenVenta;
use App\Enums\TipoComanda;
use App\Enums\TipoMovimiento;
use App\Enums\TipoVenta;
use App\Models\Comanda;
use App\Models\ComandaDetalle;
use App\Models\Empresa;
use App\Models\Localidad;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\ProductoComponente;
use App\Models\ProductoPresentacion;
use App\Models\StockLocalidad;
use App\Models\User;
use App\Models\Venta;
use App\Support\ComprobanteVenta;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Comandas de restaurante.
 *
 * - Todo cambio bloquea la fila de la comanda: dos meseros en la misma mesa no se pisan y dos cajas
 *   no cobran la misma cuenta.
 * - El precio se fija al pedir (el que vio el cliente) y lo lee el servidor, nunca el navegador.
 * - Lo que ya se envió a cocina no se borra: se ANULA con permiso, motivo y quién lo hizo.
 */
class ComandaService
{
    public const MAX_CUENTAS = 20;

    public const PAGO_VARIOS = 'varios';

    public function __construct(
        private readonly VentaService $ventas,
        private readonly LocalidadService $localidades,
        private readonly ExtrasService $extras,
    ) {}

    public function abrirMesa(Empresa $empresa, int $mesaId, User $mesero, int $comensales = 1): Comanda
    {
        $this->exigir($mesero, 'comandas.tomar', 'No tienes permiso para abrir mesas.');

        return DB::transaction(function () use ($empresa, $mesaId, $mesero, $comensales) {
            $mesa = Mesa::where('empresa_id', $empresa->id)->where('activa', true)->lockForUpdate()->find($mesaId);

            if ($mesa === null) {
                throw new RuntimeException('Esa mesa no existe o está inactiva.');
            }

            if ($mesa->cuenta() !== null) {
                throw new RuntimeException("La mesa {$mesa->nombre} ya está ocupada.");
            }

            $mesa->update(['unida_comanda_id' => null]);

            return $this->crear($empresa, $mesero, [
                'tipo' => TipoComanda::MESA,
                'mesa_id' => $mesa->id,
                'comensales' => max(1, min(99, $comensales)),
            ]);
        });
    }

    /** @param array{cliente_nombre?: ?string, telefono?: ?string, direccion?: ?string} $datos */
    public function abrirOrden(Empresa $empresa, TipoComanda $tipo, User $mesero, array $datos): Comanda
    {
        $this->exigir($mesero, 'comandas.tomar', 'No tienes permiso para tomar órdenes.');

        $nombre = trim((string) ($datos['cliente_nombre'] ?? ''));
        $direccion = trim((string) ($datos['direccion'] ?? ''));

        if ($tipo === TipoComanda::MESA) {
            throw new RuntimeException('Para una mesa, tócala en el plano.');
        }

        if ($nombre === '') {
            throw new RuntimeException('Escribe el nombre del cliente.');
        }

        if ($tipo === TipoComanda::DELIVERY && mb_strlen($direccion) < 3) {
            throw new RuntimeException('Escribe la dirección del delivery.');
        }

        return DB::transaction(function () use ($empresa, $tipo, $mesero, $datos, $nombre, $direccion) {
            $comanda = $this->crear($empresa, $mesero, [
                'tipo' => $tipo,
                'cliente_nombre' => mb_substr($nombre, 0, 120),
                'telefono' => mb_substr(trim((string) ($datos['telefono'] ?? '')), 0, 30) ?: null,
                'direccion' => $tipo === TipoComanda::DELIVERY ? mb_substr($direccion, 0, 255) : null,
            ]);

            if ($tipo === TipoComanda::DELIVERY) {
                // Mismo producto de servicio "ENVIO" que usa la caja; envío 0 = no sale en cocina.
                $envio = app(DeliveryService::class)->productoEnvio($empresa);

                if (bccomp((string) $envio->precio, '0', 2) > 0) {
                    $comanda->detalles()->create([
                        'producto_id' => $envio->id, 'descripcion' => $envio->nombre, 'cantidad' => 1,
                        'precio_unitario' => $envio->precio, 'envio' => 0, 'enviado_en' => now(),
                    ]);
                    $this->recalcular($comanda);
                }
            }

            return $comanda;
        });
    }

    /** @param array<int, mixed> $opciones ids de los extras elegidos */
    public function agregar(Empresa $empresa, int $comandaId, User $usuario, int $productoId, ?int $presentacionId = null, array $opciones = [], string $nota = ''): ComandaDetalle
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para tomar órdenes.');

        return DB::transaction(function () use ($empresa, $comandaId, $usuario, $productoId, $presentacionId, $opciones, $nota) {
            $comanda = $this->bloquear($empresa, $comandaId);
            $producto = Producto::where('empresa_id', $empresa->id)->vendibles()->find($productoId);

            if ($producto === null) {
                throw new RuntimeException('Ese producto no existe o está inactivo.');
            }

            if ($producto->tipo_venta === TipoVenta::PESADO) {
                throw new RuntimeException("«{$producto->nombre}» se vende por peso: cóbralo desde la caja.");
            }

            $presentacion = $presentacionId === null
                ? $producto->presentacionBase()
                : ProductoPresentacion::where('empresa_id', $empresa->id)->where('producto_id', $producto->id)->where('activa', true)->find($presentacionId);

            if ($presentacionId !== null && $presentacion === null) {
                throw new RuntimeException("Esa presentación de «{$producto->nombre}» no es válida.");
            }

            $extras = $this->extras->resolver($empresa, $producto, $opciones);
            $nota = mb_substr(trim($nota), 0, 150);
            $this->exigirExistencia($empresa, $usuario, $producto, $presentacion, '1', $extras);

            // Mismo plato con los mismos extras, sin enviar y sin nota: se suma a la línea.
            $detalle = $nota !== '' ? null : $comanda->detalles()
                ->where('producto_id', $producto->id)->where('presentacion_id', $presentacion?->id)
                ->whereNull('envio')->whereNull('anulado_en')->whereNull('nota')->get()
                ->first(fn (ComandaDetalle $d) => array_column($d->extras ?? [], 'opcion_id') === array_column($extras, 'opcion_id'));

            if ($detalle !== null) {
                $detalle->update(['cantidad' => bcadd((string) $detalle->cantidad, '1', 3)]);
            } else {
                $detalle = $comanda->detalles()->create([
                    'producto_id' => $producto->id,
                    'presentacion_id' => $presentacion?->id,
                    'descripcion' => mb_substr($presentacion !== null && ! $presentacion->es_base
                        ? "{$producto->nombre} - {$presentacion->nombre}"
                        : $producto->nombre, 0, 255),
                    'cantidad' => 1,
                    'pedido_en' => now(),
                    // El precio lleva sumados los extras.
                    'precio_unitario' => array_reduce($extras, fn (string $s, array $e) => bcadd($s, $e['precio'], 2), (string) ($presentacion?->precio ?? $producto->precio)),
                    'nota' => $nota ?: null,
                    'extras' => $extras ?: null,
                    'incluye' => $producto->combo()->with(['componente', 'componentePresentacion'])->get()
                        ->map(fn (ProductoComponente $c) => $c->texto())->all() ?: null,
                ]);
            }

            // Pidieron algo más después de pedir la cuenta: vuelve a estar abierta.
            $comanda->estado = EstadoComanda::ABIERTA;
            $this->recalcular($comanda);

            return $detalle;
        });
    }

    /** Suma o resta a una línea que no se ha enviado; en cero se quita. */
    public function cambiarCantidad(Empresa $empresa, int $comandaId, User $usuario, int $detalleId, int $delta): void
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para tomar órdenes.');

        DB::transaction(function () use ($empresa, $comandaId, $usuario, $detalleId, $delta) {
            $comanda = $this->bloquear($empresa, $comandaId);
            $detalle = $this->lineaSinEnviar($comanda, $detalleId);
            $cantidad = bcadd((string) $detalle->cantidad, (string) $delta, 3);

            if (bccomp($cantidad, '999', 3) > 0) {
                throw new RuntimeException('La cantidad no puede pasar de 999.');
            }

            if ($delta > 0) {
                $this->exigirExistencia($empresa, $usuario, $detalle->producto, ProductoPresentacion::find($detalle->presentacion_id), (string) $delta, $detalle->extras ?? []);
            }

            bccomp($cantidad, '0', 3) <= 0 ? $detalle->delete() : $detalle->update(['cantidad' => $cantidad]);
            $this->recalcular($comanda);
        });
    }

    public function anotar(Empresa $empresa, int $comandaId, User $usuario, int $detalleId, string $nota): void
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para tomar órdenes.');

        DB::transaction(function () use ($empresa, $comandaId, $detalleId, $nota) {
            $comanda = $this->bloquear($empresa, $comandaId);
            $this->lineaSinEnviar($comanda, $detalleId)->update(['nota' => mb_substr(trim($nota), 0, 150) ?: null]);
        });
    }

    /** Envía a cocina lo que falta por enviar. Devuelve el número del envío, o null si no había nada. */
    public function enviar(Empresa $empresa, int $comandaId, User $usuario): ?int
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para tomar órdenes.');

        return DB::transaction(fn () => $this->enviarPendientes($this->bloquear($empresa, $comandaId)));
    }

    /**
     * Anula una línea que ya salió a cocina: queda registrada con quién y por qué. Con $preparada, lo
     * que se gastó sale del inventario como merma (no se vendió, pero tampoco volvió al estante).
     */
    public function anularLinea(Empresa $empresa, int $comandaId, User $usuario, int $detalleId, string $motivo, bool $preparada = false): ComandaDetalle
    {
        $this->exigir($usuario, 'comandas.anular', 'No tienes permiso para anular lo que ya se envió a cocina.');
        $motivo = $this->motivo($motivo);

        return DB::transaction(function () use ($empresa, $comandaId, $usuario, $detalleId, $motivo, $preparada) {
            $comanda = $this->bloquear($empresa, $comandaId);
            $detalle = $comanda->detalles()->whereNotNull('envio')->whereNull('anulado_en')->find($detalleId);

            if ($detalle === null) {
                throw new RuntimeException('Esa línea ya no se puede anular.');
            }

            if ($comanda->dividida() && bccomp((string) $detalle->cantidad, bcadd((string) $detalle->cantidad, '0', 0), 3) !== 0) {
                throw new RuntimeException('Ese artículo está compartido entre varias cuentas. Quita la división, anúlalo y vuelve a dividir.');
            }

            $detalle->update(['anulado_en' => now(), 'anulado_por' => $usuario->id, 'motivo_anulacion' => $motivo]);
            $this->recalcular($comanda);

            if ($preparada) {
                $this->mermar($empresa, $comanda, collect([$detalle]), $usuario, $motivo);
            }

            return $detalle;
        });
    }

    public function pedirCuenta(Empresa $empresa, int $comandaId, User $usuario): Comanda
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para tomar órdenes.');

        return DB::transaction(function () use ($empresa, $comandaId) {
            $comanda = $this->bloquear($empresa, $comandaId);

            if ($comanda->detalles()->whereNull('anulado_en')->doesntExist()) {
                throw new RuntimeException('La cuenta no tiene productos.');
            }

            if ($comanda->detalles()->whereNull('envio')->exists()) {
                throw new RuntimeException('Hay productos sin enviar a cocina. Envíalos o quítalos antes de imprimir la cuenta.');
            }

            $comanda->update(['estado' => EstadoComanda::POR_COBRAR]);

            return $comanda;
        });
    }

    public function mover(Empresa $empresa, int $comandaId, User $usuario, int $mesaId): Comanda
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para mover mesas.');

        return DB::transaction(function () use ($empresa, $comandaId, $mesaId) {
            $comanda = $this->bloquear($empresa, $comandaId);

            if ($comanda->tipo !== TipoComanda::MESA) {
                throw new RuntimeException('Solo se mueven las cuentas de una mesa.');
            }

            $mesa = Mesa::where('empresa_id', $empresa->id)->where('activa', true)->lockForUpdate()->find($mesaId);

            if ($mesa === null || $mesa->cuenta() !== null) {
                throw new RuntimeException('Esa mesa no está libre.');
            }

            // El grupo se fue a otra mesa: las que tenía unidas quedan libres.
            Mesa::where('unida_comanda_id', $comanda->id)->update(['unida_comanda_id' => null]);
            $mesa->update(['unida_comanda_id' => null]);
            $comanda->update(['mesa_id' => $mesa->id]);

            return $comanda->setRelation('mesa', $mesa);
        });
    }

    /**
     * Une otras mesas a esta cuenta. Una mesa libre solo se ocupa; si tenía cuenta, sus artículos pasan
     * a esta y la otra queda cancelada con el motivo. Todo o nada.
     *
     * @param  array<int, mixed>  $mesaIds
     */
    public function unir(Empresa $empresa, int $comandaId, User $usuario, array $mesaIds): Comanda
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para unir mesas.');
        $mesaIds = collect($mesaIds)->map(fn ($id) => (int) $id)->unique()->sort()->values();

        if ($mesaIds->isEmpty()) {
            throw new RuntimeException('Elige la mesa que quieres unir.');
        }

        return DB::transaction(function () use ($empresa, $comandaId, $usuario, $mesaIds) {
            $mesas = fn () => Mesa::where('empresa_id', $empresa->id)->where('activa', true)->whereIn('id', $mesaIds)->orderBy('id');

            // Primero las cuentas, siempre en el mismo orden: dos meseros uniéndose mesas entre sí no se traban.
            $cuentas = $mesas()->get()->map(fn (Mesa $m) => $m->cuenta()?->id)->push($comandaId)->filter()->unique()->sort()->values();
            Comanda::where('empresa_id', $empresa->id)->whereIn('id', $cuentas)->orderBy('id')->lockForUpdate()->pluck('id');

            $comanda = $this->bloquear($empresa, $comandaId);

            if ($comanda->tipo !== TipoComanda::MESA) {
                throw new RuntimeException('Solo se unen las cuentas de una mesa.');
            }

            $elegidas = $mesas()->lockForUpdate()->get();

            if ($elegidas->count() !== $mesaIds->count()) {
                throw new RuntimeException('Una de esas mesas no existe o está inactiva.');
            }

            foreach ($elegidas as $mesa) {
                $otra = $mesa->fresh()->cuenta();

                if ($otra?->id === $comanda->id) {
                    // Ya es de esta cuenta (o entró con otra de las elegidas que estaba unida a ella).
                    continue;
                }

                if ($otra !== null) {
                    if (! $cuentas->contains($otra->id)) {
                        throw new RuntimeException("La mesa {$mesa->nombre} acaba de cambiar. Inténtalo otra vez.");
                    }

                    $this->absorber($comanda, $otra, $usuario);
                }

                $mesa->update(['unida_comanda_id' => $comanda->id]);
            }

            $this->recalcular($comanda);

            return $comanda->unsetRelation('mesasUnidas');
        });
    }

    /** Suelta una mesa unida que ya no se usa; lo pedido se queda en la cuenta. */
    public function separar(Empresa $empresa, int $comandaId, User $usuario, int $mesaId): Mesa
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para separar mesas.');

        return DB::transaction(function () use ($empresa, $comandaId, $mesaId) {
            $comanda = $this->bloquear($empresa, $comandaId);
            $mesa = $comanda->mesasUnidas()->lockForUpdate()->find($mesaId)
                ?? throw new RuntimeException('Esa mesa no está unida a esta cuenta.');
            $mesa->update(['unida_comanda_id' => null]);

            return $mesa;
        });
    }

    /** Pasa a $comanda todo lo de $otra (artículos, mesas y personas) y cierra $otra sin venta. */
    private function absorber(Comanda $comanda, Comanda $otra, User $usuario): void
    {
        // Los envíos a cocina se numeran detrás de los de esta cuenta, para que no se mezclen al reimprimir.
        $otra->detalles()->reorder()->where('envio', '>', 0)->increment('envio', $comanda->ultimo_envio);
        $otra->detalles()->reorder()->update(['comanda_id' => $comanda->id, 'cuenta' => 1]);
        Mesa::where('unida_comanda_id', $otra->id)->orWhere('id', $otra->mesa_id)->update(['unida_comanda_id' => $comanda->id]);

        $comanda->update([
            'ultimo_envio' => $comanda->ultimo_envio + $otra->ultimo_envio,
            'comensales' => min(999, $comanda->comensales + $otra->comensales),
            // La cuenta impresa ya no vale: hay que imprimirla de nuevo.
            'estado' => EstadoComanda::ABIERTA,
        ]);
        $otra->update([
            'estado' => EstadoComanda::CANCELADA, 'total' => 0, 'ultimo_envio' => 0, 'cuentas' => 1, 'cerrada_en' => now(), 'cerrada_por' => $usuario->id,
            'motivo_cancelacion' => "Unida a {$comanda->etiquetaNumero()}",
        ]);
    }

    /**
     * Cobra la cuenta: registra la venta, cierra la comanda y libera la mesa en una transacción. Lo
     * que no se había enviado a cocina se envía aquí (para llevar: se cobra y sale la comanda).
     *
     * Con `cuenta` (cuenta dividida) se cobra solo esa parte: sale en su propia comanda ya cobrada, con
     * su factura, y la mesa sigue abierta hasta que se cobre la última. Con forma_pago `varios` es UNA
     * factura que pagan entre varios (`pagos`).
     *
     * @param  array{forma_pago: string, cuenta?: ?int, pagos?: array<int, array{forma?: string, monto?: mixed, recibido?: mixed}>, efectivo?: ?string, tarjeta?: ?string, comprobante?: ?string, cliente_id?: ?int, turno_id?: ?int, cobra_motorista?: bool}  $pago
     * @return array{venta: Venta, envio: ?int}
     */
    public function cobrar(Empresa $empresa, int $comandaId, User $cajero, array $pago): array
    {
        $this->exigir($cajero, 'comandas.cobrar', 'No tienes permiso para cobrar cuentas.');

        if (($pago['forma_pago'] ?? null) === self::PAGO_VARIOS) {
            $this->exigir($cajero, 'comandas.dividir', 'No tienes permiso para dividir cuentas.');
        }

        return DB::transaction(function () use ($empresa, $comandaId, $cajero, $pago) {
            $comanda = $this->bloquear($empresa, $comandaId);
            $arqueo = app(ArqueoCajaService::class)->arqueoAbiertoDe($cajero->id, $empresa);

            if ($arqueo === null) {
                throw new RuntimeException('Debes abrir la caja antes de cobrar.');
            }

            $envio = $this->enviarPendientes($comanda);
            $cuenta = $pago['cuenta'] ?? null;

            if ($cuenta !== null && ! $comanda->dividida()) {
                throw new RuntimeException('Esta cuenta ya no está dividida. Vuelve a abrir el cobro.');
            }

            $lineas = $this->lineasParaVenta($comanda, $cuenta);

            if ($lineas === []) {
                throw new RuntimeException($cuenta === null ? 'La cuenta no tiene productos.' : "La cuenta {$cuenta} ya se cobró o no tiene artículos.");
            }

            $total = $this->ventas->previsualizar(['lineas' => $lineas], $empresa)['total'];

            $venta = $this->ventas->registrar([
                'origen' => OrigenVenta::RESTAURANTE,
                'user_id' => $cajero->id,
                'cliente_id' => $pago['cliente_id'] ?? null,
                'arqueo_caja_id' => $arqueo->id,
                'caja_id' => $arqueo->caja_id,
                'lineas' => $lineas,
                ...ComprobanteVenta::aDatosVenta($pago['comprobante'] ?? null, $empresa),
                ...$this->desglose($pago, $total),
            ], $empresa);

            if ($comanda->tipo === TipoComanda::DELIVERY && filled($pago['turno_id'] ?? null)) {
                app(DeliveryService::class)->asignar($empresa, $venta, [
                    'turno_id' => $pago['turno_id'],
                    'direccion' => $comanda->direccion,
                    'telefono' => $comanda->telefono,
                    'cliente_nombre' => $comanda->cliente_nombre,
                    'cobra_motorista' => (bool) ($pago['cobra_motorista'] ?? false),
                ]);
            }

            $cierre = [
                'estado' => EstadoComanda::COBRADA, 'venta_id' => $venta->id, 'total' => $venta->total,
                'cerrada_en' => now(), 'cerrada_por' => $cajero->id,
            ];
            $quedan = $cuenta !== null && $comanda->detalles()->whereNull('anulado_en')->where('cuenta', '!=', $cuenta)->exists();

            if ($quedan) {
                // Nace cobrada: la mesa solo admite una cuenta abierta y esa sigue siendo la original.
                $parte = $this->crear($empresa, $comanda->mesero, [
                    'tipo' => $comanda->tipo, 'mesa_id' => $comanda->mesa_id, 'cliente_nombre' => $comanda->cliente_nombre,
                    'telefono' => $comanda->telefono, 'dividida_de' => $comanda->id, ...$cierre,
                ]);
                $comanda->detalles()->reorder()->whereNull('anulado_en')->where('cuenta', $cuenta)->update(['comanda_id' => $parte->id]);
                $this->reagrupar($comanda);
            } else {
                $comanda->update($cierre);
            }

            return ['venta' => $venta, 'envio' => $envio];
        });
    }

    /**
     * Cuenta separada: cada quien paga lo que consumió, con su factura. Un artículo con varias cuentas se
     * comparte en partes iguales. Todo tiene que quedar repartido.
     *
     * @param  array<int, mixed>  $reparto  viene del navegador: [['linea' => id, 'cuentas' => [1, 3]], ...], una entrada por unidad (ver unidades())
     */
    public function dividir(Empresa $empresa, int $comandaId, User $usuario, array $reparto): Comanda
    {
        $this->exigir($usuario, 'comandas.dividir', 'No tienes permiso para dividir cuentas.');

        return DB::transaction(function () use ($empresa, $comandaId, $reparto) {
            $comanda = $this->bloquear($empresa, $comandaId);

            if ($comanda->tipo === TipoComanda::DELIVERY) {
                throw new RuntimeException('Un delivery no se divide: haz una orden por persona.');
            }

            if ($comanda->dividida()) {
                throw new RuntimeException('Esta cuenta ya está dividida. Quita la división para repartirla de nuevo.');
            }

            $lineas = $comanda->detalles()->whereNull('anulado_en')->get()->keyBy('id');

            if ($lineas->contains(fn (ComandaDetalle $d) => ! $d->enviado())) {
                throw new RuntimeException('Hay artículos sin enviar. Envíalos o quítalos antes de dividir la cuenta.');
            }

            $porLinea = [];
            foreach ($reparto as $r) {
                $cuentas = collect(is_array($r) && is_array($r['cuentas'] ?? null) ? $r['cuentas'] : [])
                    ->filter(fn ($c) => is_numeric($c) && (int) $c >= 1 && (int) $c <= self::MAX_CUENTAS)
                    ->map(fn ($c) => (int) $c)->unique()->sort()->values()->all();

                if ($cuentas === []) {
                    throw new RuntimeException('Queda un artículo sin asignar a ninguna cuenta.');
                }

                $porLinea[(int) ($r['linea'] ?? 0)][] = $cuentas;
            }

            // Pudo cambiar mientras repartían (otro mesero agregó o anularon algo).
            if (array_diff(array_keys($porLinea), $lineas->keys()->all()) !== []
                || $lineas->contains(fn (ComandaDetalle $d) => count($porLinea[$d->id] ?? []) !== count(self::unidades($d)))) {
                throw new RuntimeException('La cuenta cambió mientras la dividías. Vuelve a repartirla.');
            }

            // Cuentas corridas: si nadie usó la 2, la 3 pasa a ser la 2.
            $numeros = collect($porLinea)->flatten()->unique()->sort()->values()->flip()->map(fn (int $i) => $i + 1);

            if ($numeros->count() < 2) {
                throw new RuntimeException('Reparte los artículos en dos cuentas o más.');
            }

            foreach ($lineas as $linea) {
                $cantidades = [];
                foreach (self::unidades($linea) as $i => $unidad) {
                    $entre = $porLinea[$linea->id][$i];
                    $parte = bcdiv($unidad, (string) count($entre), 3);
                    $queda = $unidad;

                    foreach ($entre as $j => $cuenta) {
                        // La última se lleva el resto: 1 entre 3 = 0.333 + 0.333 + 0.334.
                        $toca = $j === count($entre) - 1 ? $queda : $parte;
                        $queda = bcsub($queda, $toca, 3);
                        $cantidades[$numeros[$cuenta]] = bcadd($cantidades[$numeros[$cuenta]] ?? '0', $toca, 3);
                    }
                }

                ksort($cantidades);
                $primera = array_key_first($cantidades);

                foreach ($cantidades as $cuenta => $cantidad) {
                    $cuenta === $primera
                        ? $linea->update(['cuenta' => $cuenta, 'cantidad' => $cantidad])
                        : $linea->replicate()->fill(['cuenta' => $cuenta, 'cantidad' => $cantidad])->save();
                }
            }

            $comanda->update(['cuentas' => $numeros->count()]);
            $this->recalcular($comanda);

            return $comanda;
        });
    }

    /** Vuelve a juntar en una sola cuenta lo que falta por cobrar. */
    public function quitarDivision(Empresa $empresa, int $comandaId, User $usuario): Comanda
    {
        $this->exigir($usuario, 'comandas.dividir', 'No tienes permiso para dividir cuentas.');

        return DB::transaction(function () use ($empresa, $comandaId) {
            $comanda = $this->bloquear($empresa, $comandaId);
            $this->juntarLineas($comanda);

            return $comanda;
        });
    }

    /** Una por una para repartirlas: 2.667 => ['1', '1', '0.667']. @return array<int, string> */
    public static function unidades(ComandaDetalle $detalle): array
    {
        $entero = (int) $detalle->cantidad;
        $resto = bcsub((string) $detalle->cantidad, (string) $entero, 3);

        return [...array_fill(0, $entero, '1'), ...(bccomp($resto, '0', 3) > 0 ? [$resto] : [])];
    }

    /** @return array<int, string> número de cuenta => total, solo las que faltan por cobrar */
    public function totalesPorCuenta(Comanda $comanda): array
    {
        return $comanda->detalles()->whereNull('anulado_en')->reorder()->distinct()->orderBy('cuenta')->pluck('cuenta')
            ->mapWithKeys(fn (int $c) => [$c => $this->totales($comanda, $c)['total']])->all();
    }

    /** Después de cobrar una parte: si ya solo queda una cuenta, deja de estar dividida. */
    private function reagrupar(Comanda $comanda): void
    {
        $quedan = $comanda->detalles()->whereNull('anulado_en')->reorder()->distinct()->count('cuenta');
        $quedan <= 1 ? $this->juntarLineas($comanda) : $this->recalcular($comanda);
    }

    private function juntarLineas(Comanda $comanda): void
    {
        $comanda->detalles()->reorder()->update(['cuenta' => 1]);

        $comanda->detalles()->whereNull('anulado_en')->whereNotNull('envio')->get()
            ->groupBy(fn (ComandaDetalle $d) => $d->claveDePlato().'|'.$d->envio)
            ->filter(fn (Collection $iguales) => $iguales->count() > 1)
            ->each(function (Collection $iguales): void {
                $iguales->first()->update(['cantidad' => $iguales->reduce(fn (string $s, ComandaDetalle $d) => bcadd($s, (string) $d->cantidad, 3), '0')]);
                $iguales->skip(1)->each->delete();
            });

        $comanda->cuentas = 1;
        $this->recalcular($comanda);
    }

    /** Cierra la cuenta sin venta. Si ya había salido algo a cocina exige el permiso de anular. */
    public function cancelar(Empresa $empresa, int $comandaId, User $usuario, string $motivo, bool $preparada = false): void
    {
        $this->exigir($usuario, 'comandas.tomar', 'No tienes permiso para cancelar cuentas.');

        DB::transaction(function () use ($empresa, $comandaId, $usuario, $motivo, $preparada) {
            $comanda = $this->bloquear($empresa, $comandaId);

            if ($comanda->detalles()->where('envio', '>', 0)->exists()) {
                $this->exigir($usuario, 'comandas.anular', 'Ya se envió comida a cocina: solo un supervisor puede cancelar esta cuenta.');
                $motivo = $this->motivo($motivo);

                if ($preparada) {
                    $this->mermar($empresa, $comanda, $comanda->detalles()->where('envio', '>', 0)->whereNull('anulado_en')->get(), $usuario, $motivo);
                }
            }

            $comanda->update([
                'estado' => EstadoComanda::CANCELADA, 'cerrada_en' => now(), 'cerrada_por' => $usuario->id,
                'motivo_cancelacion' => mb_substr(trim($motivo), 0, 255) ?: null,
            ]);
        });
    }

    // ---------------------------------------------------------------- Internos

    /** @param array<string, mixed> $datos */
    private function crear(Empresa $empresa, User $mesero, array $datos): Comanda
    {
        // Serializa la numeración por empresa.
        Empresa::whereKey($empresa->id)->lockForUpdate()->first();

        return Comanda::create([
            'empresa_id' => $empresa->id,
            'numero' => (int) Comanda::where('empresa_id', $empresa->id)->max('numero') + 1,
            'mesero_id' => $mesero->id,
            ...$datos,
        ]);
    }

    private function bloquear(Empresa $empresa, int $comandaId): Comanda
    {
        $comanda = Comanda::where('empresa_id', $empresa->id)->lockForUpdate()->find($comandaId);

        if ($comanda === null) {
            throw new RuntimeException('Esa cuenta no existe.');
        }

        if (! in_array($comanda->estado, EstadoComanda::vivas(), true)) {
            throw new RuntimeException("La cuenta {$comanda->etiquetaNumero()} ya está ".mb_strtolower($comanda->estado->etiqueta()).'.');
        }

        return $comanda->setRelation('empresa', $empresa);
    }

    private function lineaSinEnviar(Comanda $comanda, int $detalleId): ComandaDetalle
    {
        return $comanda->detalles()->whereNull('envio')->whereNull('anulado_en')->find($detalleId)
            ?? throw new RuntimeException('Esa línea ya se envió a cocina: para quitarla hay que anularla.');
    }

    private function enviarPendientes(Comanda $comanda): ?int
    {
        $pendientes = $comanda->detalles()->whereNull('envio')->whereNull('anulado_en');

        if ((clone $pendientes)->doesntExist()) {
            return null;
        }

        $envio = $comanda->ultimo_envio + 1;
        $pendientes->reorder()->update(['envio' => $envio, 'enviado_en' => now()]);
        $comanda->update(['ultimo_envio' => $envio]);

        return $envio;
    }

    /** @return array<int, array<string, mixed>> */
    private function lineasParaVenta(Comanda $comanda, ?int $cuenta = null): array
    {
        return $comanda->detalles()->whereNull('anulado_en')->when($cuenta !== null, fn ($q) => $q->where('cuenta', $cuenta))->get()->map(fn (ComandaDetalle $d) => [
            'producto_id' => $d->producto_id,
            'presentacion_id' => $d->presentacion_id,
            'cantidad' => (float) $d->cantidad,
            'precio_unitario' => (string) $d->precio_unitario,
            'extras' => $d->extras ?? [],
            'pedido_en' => $d->pedido_en ?? $d->created_at,
        ])->all();
    }

    /** Desglose de la cuenta como se cobrará. @return array<string, string> */
    public function totales(Comanda $comanda, ?int $cuenta = null): array
    {
        // Dividida: la suma de las partes. Una oferta 2x1 cuenta dentro de cada cuenta, que es lo que paga cada quien.
        if ($cuenta === null && $comanda->dividida()) {
            $suma = ['subtotal' => '0.00', 'total_itbis' => '0.00', 'total' => '0.00', 'ofertas' => []];

            foreach ($comanda->detalles()->whereNull('anulado_en')->reorder()->distinct()->pluck('cuenta') as $n) {
                $parte = $this->totales($comanda, (int) $n);
                foreach (['subtotal', 'total_itbis', 'total'] as $campo) {
                    $suma[$campo] = bcadd($suma[$campo], (string) $parte[$campo], 2);
                }
                foreach ($parte['ofertas'] as $nombre => $monto) {
                    $suma['ofertas'][$nombre] = bcadd($suma['ofertas'][$nombre] ?? '0', $monto, 2);
                }
            }

            return $suma;
        }

        $lineas = $this->lineasParaVenta($comanda, $cuenta);

        return $lineas === [] ? ['subtotal' => '0.00', 'total_itbis' => '0.00', 'total' => '0.00', 'ofertas' => []]
            : $this->ventas->previsualizar(['lineas' => $lineas], $comanda->empresa);
    }

    /** Pudieron editar o apagar una oferta con la mesa abierta: lo que se enseña debe ser lo que se cobra. */
    public function actualizarTotal(Empresa $empresa, int $comandaId): void
    {
        DB::transaction(fn () => $this->recalcular($this->bloquear($empresa, $comandaId)));
    }

    /** Total con ITBIS según la empresa: el mismo que se cobrará. */
    private function recalcular(Comanda $comanda): void
    {
        $comanda->total = $this->totales($comanda)['total'];
        $comanda->save();
    }

    /** @return array<string, mixed> */
    private function desglose(array $pago, string $total): array
    {
        if (($pago['forma_pago'] ?? null) === self::PAGO_VARIOS) {
            return $this->desgloseVarios(is_array($pago['pagos'] ?? null) ? $pago['pagos'] : [], $total);
        }

        $forma = FormaPago::tryFrom((string) ($pago['forma_pago'] ?? '')) ?? throw new RuntimeException('Elige la forma de pago.');
        $efectivo = $this->monto($pago['efectivo'] ?? null);
        $tarjeta = $this->monto($pago['tarjeta'] ?? null);

        if ($forma === FormaPago::TARJETA) {
            return ['forma_pago' => $forma, 'monto_tarjeta' => $total, 'aprobacion_tarjeta' => $pago['aprobacion'] ?? null];
        }

        if ($forma === FormaPago::TRANSFERENCIA) {
            return ['forma_pago' => $forma, 'monto_transferencia' => $total];
        }

        if ($forma === FormaPago::EFECTIVO) {
            $tarjeta = '0.00';
        } elseif (bccomp($tarjeta, $total, 2) > 0) {
            throw new RuntimeException('El monto en tarjeta no puede pasar del total.');
        }

        $vuelto = bcsub(bcadd($efectivo, $tarjeta, 2), $total, 2);

        if (bccomp($vuelto, '0', 2) < 0) {
            throw new RuntimeException('Lo recibido no cubre el total de RD$ '.number_format((float) $total, 2).'.');
        }

        return [
            'forma_pago' => $forma,
            'monto_efectivo' => $efectivo,
            'monto_tarjeta' => $forma === FormaPago::MIXTO ? $tarjeta : null,
            'aprobacion_tarjeta' => $forma === FormaPago::MIXTO ? ($pago['aprobacion'] ?? null) : null,
            'vuelto' => bccomp($vuelto, '0', 2) > 0 ? $vuelto : null,
        ];
    }

    /** Una factura pagada entre varios: suma lo de cada quien y devuelve el cambio de los que dieron de más. */
    private function desgloseVarios(array $pagos, string $total): array
    {
        $por = ['efectivo' => '0.00', 'tarjeta' => '0.00', 'transferencia' => '0.00'];
        $vuelto = '0.00';
        $aprobaciones = [];

        foreach (array_slice($pagos, 0, 100) as $p) {
            $forma = is_array($p) && is_string($p['forma'] ?? null) ? $p['forma'] : '';
            $monto = $this->monto(is_array($p) ? ($p['monto'] ?? null) : null);

            if (! isset($por[$forma]) || bccomp($monto, '0', 2) <= 0) {
                throw new RuntimeException('Uno de los pagos no es válido. Quítalo y agrégalo otra vez.');
            }

            $por[$forma] = bcadd($por[$forma], $monto, 2);

            if ($forma === 'tarjeta' && is_scalar($p['aprobacion'] ?? null)) {
                $aprobaciones[] = (string) $p['aprobacion'];
            }

            if ($forma === 'efectivo' && filled($p['recibido'] ?? null)) {
                $cambio = bcsub($this->monto($p['recibido']), $monto, 2);

                if (bccomp($cambio, '0', 2) < 0) {
                    throw new RuntimeException('Un efectivo recibido no cubre lo que le toca pagar.');
                }

                $vuelto = bcadd($vuelto, $cambio, 2);
            }
        }

        $pagado = bcadd(bcadd($por['efectivo'], $por['tarjeta'], 2), $por['transferencia'], 2);

        if (bccomp($pagado, $total, 2) !== 0) {
            throw new RuntimeException('Lo pagado (RD$ '.number_format((float) $pagado, 2).') no es igual al total de RD$ '.number_format((float) $total, 2).'.');
        }

        $usadas = array_filter($por, fn (string $m) => bccomp($m, '0', 2) > 0);

        return [
            'forma_pago' => count($usadas) === 1 ? FormaPago::from(array_key_first($usadas)) : FormaPago::MIXTO,
            'monto_efectivo' => isset($usadas['efectivo']) ? bcadd($por['efectivo'], $vuelto, 2) : null,
            'monto_tarjeta' => $usadas['tarjeta'] ?? null,
            'aprobacion_tarjeta' => implode(',', $aprobaciones),
            'monto_transferencia' => $usadas['transferencia'] ?? null,
            'vuelto' => bccomp($vuelto, '0', 2) > 0 ? $vuelto : null,
        ];
    }

    private function monto(mixed $valor): string
    {
        if (blank($valor)) {
            return '0.00';
        }

        if (! is_numeric($valor) || (float) $valor < 0 || (float) $valor > 99999999) {
            throw new RuntimeException('El monto recibido no es válido.');
        }

        return number_format((float) $valor, 2, '.', '');
    }

    /**
     * Se revisa al PEDIR, contando lo que ya está en otras cuentas abiertas: que falte un producto al
     * cobrar, cuando ya se sirvió, no tiene arreglo. Cuenta lo que trae un combo y los extras que son
     * mercancía; los ingredientes no frenan la orden (ver VentaService::registrar()).
     */
    private function exigirExistencia(Empresa $empresa, User $usuario, Producto $producto, ?ProductoPresentacion $presentacion, string $cantidad, array $extras): void
    {
        if ($empresa->config()->permite_stock_negativo) {
            return;
        }

        $necesita = app(ConsumoService::class)->mercancia($empresa, $producto, $presentacion, $cantidad, $extras);

        if ($producto->controla_stock) {
            $propia = bcmul((string) ($presentacion?->factor ?? 1), $cantidad, 3);
            $necesita[$producto->id] = ['producto' => $producto, 'cantidad' => bcadd($necesita[$producto->id]['cantidad'] ?? '0', $propia, 3)];
        }

        if ($necesita === []) {
            return;
        }

        $localidad = $this->localidadDeVenta($empresa, $usuario);

        foreach ($necesita as ['producto' => $p, 'cantidad' => $falta]) {
            $hay = (string) (StockLocalidad::where('empresa_id', $empresa->id)->where('localidad_id', $localidad->id)
                ->where('producto_id', $p->id)->value('cantidad') ?? 0);

            if (bccomp(bcadd($this->pedidoEnCuentas($empresa, $p), $falta, 3), $hay, 3) > 0) {
                throw new RuntimeException("No queda suficiente «{$p->nombre}» en existencia.");
            }
        }
    }

    /** Cuánto de un producto está pedido sin cobrar: solo, dentro de combos y como extra. */
    private function pedidoEnCuentas(Empresa $empresa, Producto $producto): string
    {
        $lineas = fn () => ComandaDetalle::query()
            ->join('comandas as c', 'c.id', '=', 'comanda_detalles.comanda_id')
            ->leftJoin('producto_presentaciones as pp', 'pp.id', '=', 'comanda_detalles.presentacion_id')
            ->where('c.empresa_id', $empresa->id)
            ->whereIn('c.estado', array_map(fn (EstadoComanda $e) => $e->value, EstadoComanda::vivas()))
            ->whereNull('comanda_detalles.anulado_en');

        $solo = $lineas()->where('comanda_detalles.producto_id', $producto->id)
            ->sum(DB::raw('comanda_detalles.cantidad * COALESCE(pp.factor, 1)'));
        $enCombo = $lineas()
            ->join('producto_componentes as pc', 'pc.producto_id', '=', 'comanda_detalles.producto_id')
            ->leftJoin('producto_presentaciones as cp', 'cp.id', '=', 'pc.componente_presentacion_id')
            ->where('pc.tipo', ProductoComponente::COMBO)->where('pc.componente_id', $producto->id)
            ->sum(DB::raw('comanda_detalles.cantidad * COALESCE(pp.factor, 1) * pc.cantidad * COALESCE(cp.factor, 1)'));
        $comoExtra = $lineas()
            ->crossJoin(DB::raw("LATERAL jsonb_array_elements(COALESCE(comanda_detalles.extras, '[]'::jsonb)) as x"))
            ->whereRaw("(x->>'producto_id')::bigint = ?", [$producto->id])
            ->sum(DB::raw("comanda_detalles.cantidad * (x->>'cantidad')::numeric"));

        return array_reduce([$solo, $enCombo, $comoExtra], fn (string $s, $v) => bcadd($s, (string) ($v ?: 0), 3), '0');
    }

    private function localidadDeVenta(Empresa $empresa, User $usuario): Localidad
    {
        $caja = app(ArqueoCajaService::class)->arqueoAbiertoDe($usuario->id, $empresa)?->caja;

        return $this->localidades->localidadDeVenta($this->localidades->sucursalDe($empresa, $usuario, $caja));
    }

    /** @param Collection<int, ComandaDetalle> $detalles */
    private function mermar(Empresa $empresa, Comanda $comanda, Collection $detalles, User $usuario, string $motivo): void
    {
        $consumo = app(ConsumoService::class);
        $gasto = [];

        foreach ($detalles as $d) {
            $presentacion = ProductoPresentacion::find($d->presentacion_id);
            $lineas = $consumo->deLinea($empresa, $d->producto, $presentacion, (string) $d->cantidad, $d->extras ?? []);
            $lineas[] = ['producto' => $d->producto, 'cantidad' => bcmul((string) $d->cantidad, (string) ($presentacion?->factor ?? 1), 3)];

            foreach ($lineas as ['producto' => $p, 'cantidad' => $cantidad]) {
                $gasto[$p->id] = ['producto' => $p, 'cantidad' => bcadd($gasto[$p->id]['cantidad'] ?? '0', $cantidad, 3)];
            }
        }

        ksort($gasto);
        $localidad = $this->localidadDeVenta($empresa, $usuario);

        foreach ($gasto as ['producto' => $p, 'cantidad' => $cantidad]) {
            app(InventarioService::class)->registrarMovimiento(
                $p, TipoMovimiento::SALIDA, OrigenMovimiento::MERMA, $cantidad, userId: $usuario->id,
                observacion: mb_substr("Preparado y anulado, {$comanda->etiquetaNumero()}: {$motivo}", 0, 255),
                permitirNegativo: true, motivo: MotivoMerma::OTRO, localidad: $localidad,
            );
        }
    }

    private function motivo(string $motivo): string
    {
        $motivo = trim($motivo);

        if (mb_strlen($motivo) < 3) {
            throw new RuntimeException('Escribe el motivo.');
        }

        return mb_substr($motivo, 0, 255);
    }

    private function exigir(User $usuario, string $permiso, string $mensaje): void
    {
        if (! $usuario->can($permiso)) {
            throw new RuntimeException($mensaje);
        }
    }
}
