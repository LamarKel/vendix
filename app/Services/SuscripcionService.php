<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EstadoSuscripcion;
use App\Models\Empresa;
use App\Models\PagoSuscripcion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Cobro mensual de cada empresa en el VPS: vencimiento, aviso, gracia, solo lectura y suspensión.
 *
 * - Sin `suscripcion_vence_en` no hay control (pago único, demos).
 * - Faltando `dias_aviso` o menos: aviso al administrador de la empresa.
 * - Vencida dentro de `dias_gracia`: todo funciona, aviso en rojo a todos.
 * - Pasada la gracia: solo lectura (mismo candado que la licencia) hasta registrar el pago.
 * - Suspendida a mano: nadie de la empresa entra; registrar un pago la reactiva.
 *
 * El super-admin nunca queda bloqueado (VerificarLicencia lo deja pasar).
 */
class SuscripcionService
{
    public function estado(Empresa $empresa, ?Carbon $hoy = null): EstadoSuscripcion
    {
        if ($empresa->suscripcion_suspendida_en !== null) {
            return EstadoSuscripcion::SUSPENDIDA;
        }

        $vence = $empresa->suscripcion_vence_en;

        if ($vence === null) {
            return EstadoSuscripcion::SIN_CONTROL;
        }

        $dias = $this->diasRestantes($empresa, $hoy);

        return match (true) {
            $dias > (int) config('suscripciones.dias_aviso') => EstadoSuscripcion::AL_DIA,
            $dias >= 0 => EstadoSuscripcion::POR_VENCER,
            -$dias <= (int) config('suscripciones.dias_gracia') => EstadoSuscripcion::EN_GRACIA,
            default => EstadoSuscripcion::VENCIDA,
        };
    }

    /** Días hasta el vencimiento (0 = vence hoy, negativo = días vencida). null sin control. */
    public function diasRestantes(Empresa $empresa, ?Carbon $hoy = null): ?int
    {
        $vence = $empresa->suscripcion_vence_en;

        if ($vence === null) {
            return null;
        }

        $hoy = ($hoy ?? now())->copy()->startOfDay();

        return (int) $hoy->diffInDays($vence->copy()->startOfDay(), false);
    }

    /** Día en que la empresa pasa a solo lectura si no paga. */
    public function soloLecturaDesde(Empresa $empresa): ?Carbon
    {
        return $empresa->suscripcion_vence_en?->copy()->addDays((int) config('suscripciones.dias_gracia') + 1);
    }

    /**
     * Registra un pago y corre el vencimiento. Se cuenta desde el vencimiento anterior (pagar
     * tarde no regala días), salvo que llevara más de un mes vencida: ahí arranca hoy.
     * Si estaba suspendida, el pago la reactiva.
     */
    public function registrarPago(Empresa $empresa, int $meses, ?string $monto = null, ?string $nota = null, ?User $usuario = null): PagoSuscripcion
    {
        if ($meses < 1 || $meses > 24) {
            throw new InvalidArgumentException('Los meses pagados deben estar entre 1 y 24.');
        }

        return DB::transaction(function () use ($empresa, $meses, $monto, $nota, $usuario): PagoSuscripcion {
            $empresa = Empresa::query()->lockForUpdate()->findOrFail($empresa->id);
            $hoy = now()->startOfDay();
            $vence = $empresa->suscripcion_vence_en?->copy()->startOfDay();

            $desde = ($vence === null || $vence->lt($hoy->copy()->subMonth())) ? $hoy->copy() : $vence->copy();
            $hasta = $desde->copy()->addMonthsNoOverflow($meses);

            $empresa->forceFill([
                'suscripcion_vence_en' => $hasta,
                'suscripcion_suspendida_en' => null,
                'suscripcion_motivo' => null,
            ])->save();

            return PagoSuscripcion::create([
                'empresa_id' => $empresa->id,
                'monto' => filled($monto) ? $monto : ($empresa->suscripcion_precio !== null ? bcmul((string) $empresa->suscripcion_precio, (string) $meses, 2) : null),
                'meses' => $meses,
                'desde' => $desde,
                'hasta' => $hasta,
                'nota' => $nota,
                'registrado_por' => $usuario?->id,
            ]);
        });
    }

    public function suspender(Empresa $empresa, string $motivo): void
    {
        $empresa->forceFill([
            'suscripcion_suspendida_en' => now(),
            'suscripcion_motivo' => trim($motivo) !== '' ? trim($motivo) : 'Falta de pago',
        ])->save();
    }

    public function reactivar(Empresa $empresa): void
    {
        $empresa->forceFill(['suscripcion_suspendida_en' => null, 'suscripcion_motivo' => null])->save();
    }

    /** Enlace de WhatsApp de quien cobra, o null si no está configurado. */
    public function enlaceContacto(?Empresa $empresa = null): ?string
    {
        $numero = preg_replace('/\D/', '', (string) config('suscripciones.contacto_whatsapp'));

        if ($numero === '') {
            return null;
        }

        if (strlen($numero) === 10) {
            $numero = '1'.$numero;
        }

        $texto = $empresa ? 'Hola, quiero pagar la mensualidad de Vendix de '.($empresa->nombre_comercial ?: $empresa->razon_social).'.' : '';

        return 'https://wa.me/'.$numero.($texto !== '' ? '?text='.rawurlencode($texto) : '');
    }
}
