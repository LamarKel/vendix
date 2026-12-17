<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\EstadoSuscripcion;
use App\Models\Empresa;
use App\Services\SuscripcionService;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

/**
 * Solo para el super-admin: empresas cuya mensualidad hay que cobrar (por vencer, vencidas,
 * suspendidas), con su teléfono para escribirles por WhatsApp.
 */
class CobrosSuscripcionWidget extends Widget
{
    protected static ?int $sort = -1;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.cobros-suscripcion';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->es_super_admin;
    }

    /** @return Collection<int, array{empresa: Empresa, estado: EstadoSuscripcion, dias: ?int, whatsapp: ?string}> */
    public function getCobros(): Collection
    {
        $servicio = app(SuscripcionService::class);
        $limite = now()->addDays((int) config('suscripciones.dias_aviso'));

        return Empresa::query()
            ->where('activa', true)
            ->where(fn ($q) => $q->whereNotNull('suscripcion_suspendida_en')
                ->orWhere(fn ($q) => $q->whereNotNull('suscripcion_vence_en')->whereDate('suscripcion_vence_en', '<=', $limite)))
            ->orderBy('suscripcion_vence_en')
            ->get()
            ->map(function (Empresa $empresa) use ($servicio): array {
                $telefono = preg_replace('/\D/', '', (string) $empresa->telefono);

                return [
                    'empresa' => $empresa,
                    'estado' => $servicio->estado($empresa),
                    'dias' => $servicio->diasRestantes($empresa),
                    'whatsapp' => strlen($telefono) >= 10 ? 'https://wa.me/'.(strlen($telefono) === 10 ? '1'.$telefono : $telefono) : null,
                ];
            });
    }
}
