<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EstadoArqueoCaja;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Enums\FormaReembolso;
use App\Enums\MotivoMovimientoCaja;
use App\Enums\TipoPago;
use App\Models\ArqueoCaja;
use App\Models\Caja;
use App\Models\Empresa;
use App\Models\MovimientoCaja;
use App\Models\User;
use App\Models\Venta;
use App\Support\Respaldo\OperacionesRespaldo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ArqueoCajaService
{
    /**
     * Abre un turno de caja nuevo para el usuario. Un usuario solo puede tener uno abierto a la
     * vez. $empresa la resuelve el llamador explícitamente (Filament::getTenant() en el panel) —
     * este service no asume ningún tenant ambiente, igual que VentaService/CompraService.
     *
     * $caja (multi-caja, POS táctil) es opcional: Caja/Facturación siguen abriendo turnos sin
     * caja física. Si viene, además una caja física solo puede tener UN turno abierto a la vez
     * (dos cajeros no pueden cuadrar la misma gaveta), y se revalida que sea de $empresa y esté
     * activa — el id llega de un selector del navegador (client-controllable).
     */
    public function abrir(string $fondoInicial, int $userId, Empresa $empresa, ?Caja $caja = null): ArqueoCaja
    {
        return DB::transaction(function () use ($fondoInicial, $userId, $empresa, $caja) {
            if ($caja !== null) {
                // Se relee de la BD (no se confía en la instancia recibida) y se bloquea la fila:
                // serializa aperturas concurrentes sobre la misma caja — sin el lock, dos cajeros
                // abriendo a la vez podían pasar ambos la verificación de abajo.
                $caja = Caja::query()
                    ->whereKey($caja->id)
                    ->where('empresa_id', $empresa->id)
                    ->where('activo', true)
                    ->lockForUpdate()
                    ->first();

                if ($caja === null) {
                    throw new RuntimeException('La caja indicada no existe o está inactiva.');
                }

                $abiertoEnCaja = $this->arqueoAbiertoEnCaja($caja);

                if ($abiertoEnCaja !== null) {
                    throw new RuntimeException(
                        $abiertoEnCaja->user_id === $userId
                            ? 'Ya tienes un arqueo de caja abierto.'
                            : "La caja {$caja->nombre} ya tiene un arqueo abierto por otro cajero."
                    );
                }
            }

            if ($this->arqueoAbiertoDe($userId, $empresa) !== null) {
                throw new RuntimeException('Ya tienes un arqueo de caja abierto.');
            }

            $arqueo = ArqueoCaja::create([
                'empresa_id' => $empresa->id,
                'caja_id' => $caja?->id,
                'user_id' => $userId,
                'fondo_inicial' => $this->aMoneda($fondoInicial),
                'abierto_en' => now(),
                'estado' => EstadoArqueoCaja::ABIERTO,
            ]);

            // Sin internet en una PC de respaldo: el VPS abrirá la misma caja al subirse.
            OperacionesRespaldo::anotar('abrir_caja', [
                'arqueo_local_id' => $arqueo->id,
                'fondo_inicial' => (string) $arqueo->fondo_inicial,
                'user_id' => $userId,
                'caja_id' => $caja?->id,
                'abierto_en' => $arqueo->abierto_en->toIso8601String(),
            ], $arqueo->id);

            return $arqueo;
        });
    }

    /**
     * Cierra el turno: calcula (y guarda, como snapshot) las ventas del turno agrupadas por
     * forma de pago, excluyendo anuladas, y compara el efectivo esperado (fondo inicial + ventas
     * en efectivo) contra lo contado físicamente. Por defecto solo quien abrió el turno puede
     * cerrarlo; $puedeCerrarAjena la resuelve el llamador a partir del permiso
     * 'arqueo.cerrar_ajeno' (Administrador), para que un supervisor pueda cerrar la caja de un
     * cajero que ya se fue o se le olvidó.
     */
    /** Billetes y monedas dominicanos para el conteo del cierre. */
    public const DENOMINACIONES = [2000, 1000, 500, 200, 100, 50, 25, 10, 5, 1];

    /**
     * @param  array<int|string, int|string|null>|null  $conteoBilletes  denominación => cantidad. Si
     *                                                                   viene, el efectivo contado es la suma del conteo (se ignora $efectivoContado).
     */
    public function cerrar(ArqueoCaja $arqueo, string $efectivoContado, ?string $notas, int $userId, bool $puedeCerrarAjena = false, ?array $conteoBilletes = null): ArqueoCaja
    {
        [$conteo, $efectivoContado] = $this->validarCierre($arqueo, $efectivoContado, $userId, $puedeCerrarAjena, $conteoBilletes);

        return DB::transaction(function () use ($arqueo, $efectivoContado, $notas, $conteo) {
            // Bloquea el turno: nadie registra un movimiento mientras se cierra.
            $actual = ArqueoCaja::whereKey($arqueo->id)->lockForUpdate()->first();

            $r = $this->resumen($arqueo);
            $efectivoContadoNormalizado = $this->aMoneda($efectivoContado);

            $arqueo->update([
                'total_ventas_efectivo' => $r['ventas_efectivo'],
                'total_ventas_tarjeta' => $r['ventas_tarjeta'],
                'total_ventas_transferencia' => $r['ventas_transferencia'],
                'total_devoluciones_efectivo' => $r['devoluciones_efectivo'],
                'total_entradas_efectivo' => $r['entradas'],
                'total_salidas_efectivo' => $r['salidas'],
                'efectivo_esperado' => $r['efectivo_esperado'],
                'efectivo_contado' => $efectivoContadoNormalizado,
                'conteo_billetes' => $conteo,
                'diferencia' => $diferencia = bcsub($efectivoContadoNormalizado, $r['efectivo_esperado'], 2),
                'primera_diferencia' => $actual?->primera_diferencia ?? $diferencia,
                'notas' => $notas,
                'cerrado_en' => now(),
                'estado' => EstadoArqueoCaja::CERRADO,
            ]);

            return $arqueo->refresh();
        });
    }

    /** @return array{0: array<string, int>|null, 1: string} conteo por billete y efectivo contado */
    private function validarCierre(ArqueoCaja $arqueo, string $efectivoContado, int $userId, bool $puedeCerrarAjena, ?array $conteoBilletes): array
    {
        // El cuadre necesita todas las ventas del turno, y las de antes del corte están en el VPS.
        if (OperacionesRespaldo::activo()) {
            throw new RuntimeException('Sin internet no se puede cerrar la caja: ciérrala cuando vuelva la conexión.');
        }

        if ($arqueo->estaCerrado()) {
            throw new RuntimeException('Este arqueo ya fue cerrado.');
        }

        if ($arqueo->user_id !== $userId && ! $puedeCerrarAjena) {
            throw new RuntimeException('Solo quien abrió la caja puede cerrarla.');
        }

        $conteo = null;
        if ($conteoBilletes !== null) {
            $conteo = [];
            $suma = '0';
            foreach (self::DENOMINACIONES as $denominacion) {
                $cantidad = (int) ($conteoBilletes[$denominacion] ?? $conteoBilletes[(string) $denominacion] ?? 0);
                if ($cantidad < 0 || $cantidad > 100000) {
                    throw new RuntimeException("Cantidad inválida de billetes de {$denominacion}.");
                }
                if ($cantidad > 0) {
                    $conteo[(string) $denominacion] = $cantidad;
                    $suma = bcadd($suma, bcmul((string) $denominacion, (string) $cantidad, 2), 2);
                }
            }
            $efectivoContado = $suma;
        }

        return [$conteo, $efectivoContado];
    }

    /**
     * Paso anterior al cierre: ya contó, y ahora ve lo que debería haber para contar otra vez si se
     * equivocó. La diferencia del primer conteo queda guardada: contar «a la medida» deja huella.
     *
     * @return array{lineas: array<int, array{texto: string, monto: string}>, aparte: array<int, array{texto: string, monto: string}>, esperado: string, contado: string, diferencia: string}
     */
    public function revisarCierre(ArqueoCaja $arqueo, string $efectivoContado, int $userId, bool $puedeCerrarAjena = false, ?array $conteoBilletes = null, bool $anotar = true): array
    {
        [, $contado] = $this->validarCierre($arqueo, $efectivoContado, $userId, $puedeCerrarAjena, $conteoBilletes);
        $contado = $this->aMoneda($contado);
        $desglose = $this->desgloseCierre($arqueo);
        $diferencia = bcsub($contado, $desglose['esperado'], 2);

        if ($anotar) {
            ArqueoCaja::whereKey($arqueo->id)->where('estado', EstadoArqueoCaja::ABIERTO)->whereNull('primera_diferencia')
                ->update(['primera_diferencia' => $diferencia]);
        }

        return [...$desglose, 'contado' => $contado, 'diferencia' => $diferencia];
    }

    /**
     * De dónde sale lo que debe haber en la gaveta, listo para mostrar.
     *
     * @return array{lineas: array<int, array{texto: string, monto: string}>, aparte: array<int, array{texto: string, monto: string}>, esperado: string}
     */
    public function desgloseCierre(ArqueoCaja $arqueo): array
    {
        $r = $this->resumen($arqueo);
        $lineas = [
            ['texto' => 'Monto de apertura', 'monto' => $this->aMoneda((string) $arqueo->fondo_inicial)],
            ['texto' => 'Vendido en efectivo', 'monto' => bcsub($r['ventas_efectivo'], $r['vuelto'], 2)],
        ];
        foreach ([['Entradas de efectivo', $r['entradas'], false], ['Salidas de efectivo', $r['salidas'], true], ['Devoluciones en efectivo', $r['devoluciones_efectivo'], true]] as [$texto, $monto, $resta]) {
            if (bccomp($monto, '0', 2) !== 0) {
                $lineas[] = ['texto' => $texto, 'monto' => $resta ? bcsub('0', $monto, 2) : $monto];
            }
        }

        $aparte = [];
        foreach (['Vendido con tarjeta' => 'ventas_tarjeta', 'Vendido por transferencia' => 'ventas_transferencia', 'Vendido a crédito' => 'ventas_credito', 'Lo tiene el motorista' => 'efectivo_en_delivery'] as $texto => $clave) {
            if (bccomp($r[$clave], '0', 2) !== 0) {
                $aparte[] = ['texto' => $texto, 'monto' => $r[$clave]];
            }
        }

        return ['lineas' => $lineas, 'aparte' => $aparte, 'esperado' => $r['efectivo_esperado']];
    }

    /**
     * Cobros con tarjeta del turno, para cuadrarlos con el cierre de lote del verifone.
     *
     * @return Collection<int, Venta>
     */
    public function cobrosConTarjeta(ArqueoCaja $arqueo): Collection
    {
        return $arqueo->ventas()
            ->where('estado', '!=', EstadoVenta::ANULADA)
            ->where('tipo_pago', TipoPago::CONTADO)
            ->whereNull('venta_modificada_id')
            ->where(fn ($q) => $q->where('forma_pago', FormaPago::TARJETA)->orWhere('monto_tarjeta', '>', 0))
            ->orderBy('fecha')->orderBy('id')
            ->get();
    }

    /**
     * Totales del turno calculados de las ventas y movimientos (sirve con la caja abierta o
     * cerrada). Efectivo esperado = fondo + cobrado en efectivo − vuelto − devoluciones en
     * efectivo + entradas − salidas.
     *
     * @return array<string, string|int>
     */
    public function resumen(ArqueoCaja $arqueo): array
    {
        // Calcula los totales REALES por método de pago, usando las columnas de desglose
        // (monto_efectivo, monto_tarjeta, monto_transferencia) cuando existen (pago MIXTO), y
        // cayendo al total de la venta cuando forma_pago es pura. Las ventas a crédito no son
        // dinero recibido hoy y las notas (devoluciones) se restan aparte.
        $baseVentas = fn () => $arqueo->ventas()
            ->where('estado', '!=', EstadoVenta::ANULADA)
            ->where('tipo_pago', TipoPago::CONTADO)
            ->whereNull('venta_modificada_id');

        $sumas = $baseVentas()->selectRaw(<<<'SQL'
            COUNT(*) as cantidad,
            COALESCE(SUM(total), 0) as sum_total,
            COALESCE(SUM(
                CASE
                    WHEN forma_pago = 'mixto' THEN COALESCE(monto_efectivo, 0)
                    WHEN forma_pago = 'efectivo' THEN COALESCE(monto_efectivo, total)
                    ELSE 0
                END
            ), 0) as sum_efectivo,
            COALESCE(SUM(
                CASE
                    WHEN forma_pago = 'mixto' THEN COALESCE(monto_tarjeta, 0)
                    WHEN forma_pago = 'tarjeta' THEN COALESCE(monto_tarjeta, total)
                    ELSE 0
                END
            ), 0) as sum_tarjeta,
            COALESCE(SUM(
                CASE
                    WHEN forma_pago = 'transferencia' THEN COALESCE(monto_transferencia, total)
                    ELSE COALESCE(monto_transferencia, 0)
                END
            ), 0) as sum_transferencia,
            COALESCE(SUM(vuelto), 0) as sum_vuelto
        SQL)->first();

        $credito = $arqueo->ventas()
            ->where('estado', '!=', EstadoVenta::ANULADA)
            ->where('tipo_pago', TipoPago::CREDITO)
            ->whereNull('venta_modificada_id');

        $devolucionesEfectivo = $this->aMoneda((string) $arqueo->ventas()
            ->where('estado', '!=', EstadoVenta::ANULADA)
            ->whereNotNull('venta_modificada_id')
            ->where('forma_reembolso', FormaReembolso::EFECTIVO)
            ->sum('monto_reembolso'));

        $entradas = $this->aMoneda((string) $arqueo->movimientos()->where('tipo', 'entrada')->sum('monto'));
        $salidas = $this->aMoneda((string) $arqueo->movimientos()->where('tipo', 'salida')->sum('monto'));

        $ventasEfectivo = $this->aMoneda((string) ($sumas->sum_efectivo ?? '0'));
        $vuelto = $this->aMoneda((string) ($sumas->sum_vuelto ?? '0'));

        // Delivery que cobra el motorista: ese efectivo (y el vuelto que él da) no está en la
        // gaveta; entra cuando se liquida el turno del motorista (movimiento de entrada).
        $enDelivery = $baseVentas()
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('entregas_delivery as ed')
                ->whereColumn('ed.venta_id', 'ventas.id')->where('ed.cobra_motorista', true))
            ->selectRaw(<<<'SQL'
                COALESCE(SUM(
                    CASE
                        WHEN forma_pago = 'mixto' THEN COALESCE(monto_efectivo, 0)
                        WHEN forma_pago = 'efectivo' THEN COALESCE(monto_efectivo, total)
                        ELSE 0
                    END
                ), 0) as efectivo,
                COALESCE(SUM(vuelto), 0) as vuelto
            SQL)->first();
        $efectivoDelivery = bcsub($this->aMoneda((string) ($enDelivery->efectivo ?? '0')), $this->aMoneda((string) ($enDelivery->vuelto ?? '0')), 2);
        $ventasEfectivo = bcsub($ventasEfectivo, $this->aMoneda((string) ($enDelivery->efectivo ?? '0')), 2);
        $vuelto = bcsub($vuelto, $this->aMoneda((string) ($enDelivery->vuelto ?? '0')), 2);

        $esperado = (string) $arqueo->fondo_inicial;
        foreach ([[$ventasEfectivo, 1], [$vuelto, -1], [$devolucionesEfectivo, -1], [$entradas, 1], [$salidas, -1]] as [$monto, $signo]) {
            $esperado = $signo > 0 ? bcadd($esperado, $monto, 2) : bcsub($esperado, $monto, 2);
        }

        return [
            'cantidad_ventas' => (int) ($sumas->cantidad ?? 0),
            'total_contado' => $this->aMoneda((string) ($sumas->sum_total ?? '0')),
            'ventas_efectivo' => $ventasEfectivo,
            'ventas_tarjeta' => $this->aMoneda((string) ($sumas->sum_tarjeta ?? '0')),
            'ventas_transferencia' => $this->aMoneda((string) ($sumas->sum_transferencia ?? '0')),
            'vuelto' => $vuelto,
            'cantidad_credito' => (clone $credito)->count(),
            'ventas_credito' => $this->aMoneda((string) (clone $credito)->sum('total')),
            'cantidad_anuladas' => $arqueo->ventas()->where('estado', EstadoVenta::ANULADA)->count(),
            'devoluciones_efectivo' => $devolucionesEfectivo,
            'efectivo_en_delivery' => $efectivoDelivery,
            'entradas' => $entradas,
            'salidas' => $salidas,
            'efectivo_esperado' => $esperado,
        ];
    }

    /**
     * Entrada o salida de efectivo durante el turno. Una salida no puede dejar la gaveta en
     * negativo y, si quien la registra no tiene caja.autorizar_salida, necesita el supervisor
     * que la autorizó con su PIN (ver AutorizacionSupervisorService).
     */
    public function registrarMovimiento(ArqueoCaja $arqueo, Empresa $empresa, User $usuario, string $tipo, MotivoMovimientoCaja $motivo, string $monto, string $concepto, ?User $autorizadoPor = null): MovimientoCaja
    {
        if (OperacionesRespaldo::activo()) {
            throw new RuntimeException('Sin internet no se registran entradas ni salidas de caja: hazlo cuando vuelva la conexión.');
        }

        if ((int) $arqueo->empresa_id !== (int) $empresa->id) {
            throw new RuntimeException('Ese turno de caja no pertenece a esta empresa.');
        }

        if (! in_array($tipo, ['entrada', 'salida'], true)) {
            throw new RuntimeException('Tipo de movimiento inválido.');
        }

        if (! array_key_exists($motivo->value, MotivoMovimientoCaja::opciones($tipo))) {
            throw new RuntimeException('Ese motivo no aplica a una '.$tipo.'.');
        }

        $monto = $this->aMoneda($monto);
        if (bccomp($monto, '0', 2) <= 0 || bccomp($monto, '9999999', 2) > 0) {
            throw new RuntimeException('El monto debe ser mayor que cero.');
        }

        $concepto = trim($concepto);
        if (mb_strlen($concepto) < 3) {
            throw new RuntimeException('Escriba en qué se usó o de dónde vino el dinero.');
        }

        if ($arqueo->user_id !== $usuario->id && ! $usuario->can('arqueo.cerrar_ajeno')) {
            throw new RuntimeException('Solo quien tiene la caja abierta puede registrar movimientos en ella.');
        }

        if ($tipo === 'salida' && ! $usuario->can('caja.autorizar_salida') && $autorizadoPor === null) {
            throw new RuntimeException('Una salida de efectivo necesita el PIN de un supervisor.');
        }

        return DB::transaction(function () use ($arqueo, $empresa, $usuario, $tipo, $motivo, $monto, $concepto, $autorizadoPor) {
            $bloqueado = ArqueoCaja::whereKey($arqueo->id)->lockForUpdate()->first();

            if ($bloqueado === null || ! $bloqueado->estaAbierto()) {
                throw new RuntimeException('La caja ya está cerrada.');
            }

            if ($tipo === 'salida') {
                $disponible = $this->resumen($bloqueado)['efectivo_esperado'];
                if (bccomp($monto, (string) $disponible, 2) > 0) {
                    throw new RuntimeException('No hay tanto efectivo en la caja (debería haber RD$ '.number_format((float) $disponible, 2).').');
                }
            }

            return MovimientoCaja::create([
                'empresa_id' => $empresa->id,
                'arqueo_caja_id' => $bloqueado->id,
                'user_id' => $usuario->id,
                'autorizado_por' => $tipo === 'salida' ? ($autorizadoPor?->id ?? $usuario->id) : null,
                'tipo' => $tipo,
                'motivo' => $motivo,
                'monto' => $monto,
                'concepto' => mb_substr($concepto, 0, 255),
            ]);
        });
    }

    public function arqueoAbiertoDe(int $userId, Empresa $empresa): ?ArqueoCaja
    {
        return ArqueoCaja::query()
            ->where('empresa_id', $empresa->id)
            ->where('user_id', $userId)
            ->where('estado', EstadoArqueoCaja::ABIERTO)
            ->first();
    }

    /** Cajas registradoras activas, cada una con su turno abierto (y quién lo tiene) si está ocupada. */
    public function cajasRegistradoras(Empresa $empresa): Collection
    {
        return Caja::query()->where('empresa_id', $empresa->id)->where('activo', true)
            ->with(['arqueos' => fn ($q) => $q->where('estado', EstadoArqueoCaja::ABIERTO)->with('user')])
            ->orderBy('nombre')->get();
    }

    /**
     * La caja registradora con la que se abre un turno que exige una. Con una sola no hay que
     * elegir; con varias, $cajaId viene del navegador y aquí se revalida. Una empresa que nunca ha
     * creado ninguna estrena «Caja 1», para que el turno nunca quede suelto.
     */
    public function cajaParaAbrir(Empresa $empresa, ?int $cajaId = null): Caja
    {
        $cajas = $this->cajasRegistradoras($empresa);

        if ($cajas->isEmpty()) {
            if (Caja::query()->where('empresa_id', $empresa->id)->exists()) {
                throw new RuntimeException('No hay ninguna caja registradora activa. Actívala en Configuración, Cajas registradoras.');
            }

            return Caja::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Caja 1']);
        }

        if ($cajaId === null && $cajas->count() === 1) {
            return $cajas->first();
        }

        return $cajas->firstWhere('id', $cajaId)
            ?? throw new RuntimeException($cajaId === null ? 'Elige la caja registradora que vas a abrir.' : 'La caja indicada no existe o está inactiva.');
    }

    public function arqueoAbiertoEnCaja(Caja $caja): ?ArqueoCaja
    {
        return ArqueoCaja::query()
            ->where('empresa_id', $caja->empresa_id)
            ->where('caja_id', $caja->id)
            ->where('estado', EstadoArqueoCaja::ABIERTO)
            ->first();
    }

    /** Normaliza un valor de dinero (string|int|float) a una cadena con escala 2, vía bcmath. */
    private function aMoneda(string|int|float $valor): string
    {
        return bcadd((string) $valor, '0', 2);
    }
}
