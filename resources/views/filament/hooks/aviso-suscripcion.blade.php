{{-- Aviso de mensualidad (SuscripcionService). Por vencer: solo a quien administra la empresa.
     Vencida: a todos, porque cambia lo que el sistema deja hacer. --}}
@php
    $empresa = \Filament\Facades\Filament::getTenant();
    $servicio = app(\App\Services\SuscripcionService::class);
    $estado = $empresa ? $servicio->estado($empresa) : null;
    $usuario = auth()->user();
    $administra = $usuario && ($usuario->es_super_admin || $usuario->can('empresa.administrar') || $usuario->can('usuarios.gestionar'));
    $dias = $empresa ? $servicio->diasRestantes($empresa) : null;
    $contacto = $empresa ? $servicio->enlaceContacto($empresa) : null;
    $texto = match ($estado) {
        \App\Enums\EstadoSuscripcion::POR_VENCER => $administra
            ? ($dias === 0 ? 'La mensualidad de Vendix vence hoy.' : 'La mensualidad de Vendix vence en '.$dias.' '.($dias === 1 ? 'día' : 'días').' ('.$empresa->suscripcion_vence_en->format('d/m/Y').').')
            : null,
        \App\Enums\EstadoSuscripcion::EN_GRACIA => 'La mensualidad de Vendix está vencida. El '.$servicio->soloLecturaDesde($empresa)->format('d/m/Y').' el sistema pasa a solo lectura si no se registra el pago.',
        \App\Enums\EstadoSuscripcion::VENCIDA => 'Mensualidad vencida: el sistema está en solo lectura. Se puede consultar, pero no vender ni registrar nada hasta que se pague.',
        default => null,
    };
    $fondo = $estado === \App\Enums\EstadoSuscripcion::POR_VENCER ? '#B45309' : '#B91C1C';
@endphp
@if ($texto)
<div id="vx-aviso-suscripcion" role="status"
  style="position:sticky;top:0;z-index:59;display:flex;gap:.75rem;align-items:center;justify-content:center;flex-wrap:wrap;padding:.4rem 1rem;font-size:.85rem;font-weight:600;color:#fff;background:{{ $fondo }}">
  <span>{{ $texto }}</span>
  @if ($contacto && $administra)
    <a href="{{ $contacto }}" target="_blank" rel="noopener" style="background:#fff;color:{{ $fondo }};border-radius:6px;padding:.15rem .6rem;font-weight:700;text-decoration:none">Pagar por WhatsApp</a>
  @endif
</div>
@endif
