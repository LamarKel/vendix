<x-filament::section heading="Mensualidades por cobrar">
    @php $cobros = $this->getCobros(); @endphp

    @if ($cobros->isEmpty())
        <p class="dashboard-widget-empty">Ninguna empresa vence en los próximos {{ config('suscripciones.dias_aviso') }} días.</p>
    @else
        <ul class="alertas-list">
            @foreach ($cobros as $c)
                <li class="alertas-item">
                    <span class="alertas-dot alertas-dot-{{ $c['estado']->color() }}" aria-hidden="true"></span>
                    <div class="alertas-item-texto">
                        <span class="alertas-item-titulo">{{ $c['empresa']->nombre_comercial ?: $c['empresa']->razon_social }} · {{ $c['estado']->etiqueta() }}</span>
                        <span class="alertas-item-detalle">
                            @if ($c['dias'] === null) Sin fecha
                            @elseif ($c['dias'] > 0) Vence el {{ $c['empresa']->suscripcion_vence_en->format('d/m/Y') }} (faltan {{ $c['dias'] }} {{ $c['dias'] === 1 ? 'día' : 'días' }})
                            @elseif ($c['dias'] === 0) Vence hoy
                            @else Vencida hace {{ -$c['dias'] }} {{ -$c['dias'] === 1 ? 'día' : 'días' }}
                            @endif
                            @if ($c['empresa']->suscripcion_precio) · RD$ {{ number_format((float) $c['empresa']->suscripcion_precio, 2) }} @endif
                        </span>
                    </div>
                    @if ($c['whatsapp'])
                        <x-filament::link :href="$c['whatsapp']" target="_blank" icon="heroicon-o-chat-bubble-left-right" size="sm">WhatsApp</x-filament::link>
                    @endif
                </li>
            @endforeach
        </ul>
        <p style="margin-top:.5rem;font-size:.8rem"><x-filament::link :href="\App\Filament\Resources\EmpresaResource::getUrl('index', ['filters' => ['cobro' => ['value' => 'pendiente']]])" size="sm">Registrar pagos en Empresas</x-filament::link></p>
    @endif
</x-filament::section>
