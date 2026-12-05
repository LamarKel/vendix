<x-filament-panels::page>
  <style>
    .dl-grid { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(380px, 1fr)); }
    .dl-card { background: #fff; border: 1px solid #E5E7EB; border-radius: 12px; padding: 1rem; }
    .dark .dl-card { background: #111827; border-color: #374151; }
    .dl-cab { display: flex; justify-content: space-between; align-items: flex-start; gap: .5rem; margin-bottom: .75rem; }
    .dl-nombre { font-weight: 700; font-size: 1.05rem; }
    .dl-muted { color: #6B7280; font-size: .8rem; }
    .dl-cifras { display: grid; grid-template-columns: repeat(3, 1fr); gap: .5rem; margin-bottom: .75rem; }
    .dl-cifra { background: #F9FAFB; border-radius: 8px; padding: .5rem; }
    .dark .dl-cifra { background: #1F2937; }
    .dl-cifra b { display: block; font-variant-numeric: tabular-nums; }
    .dl-ent { border-top: 1px solid #F3F4F6; padding: .55rem 0; display: grid; gap: .3rem; }
    .dl-fila { display: flex; justify-content: space-between; gap: .5rem; align-items: center; }
    .dl-badge { font-size: .7rem; font-weight: 700; padding: .1rem .45rem; border-radius: 999px; background: #F3F4F6; }
    .dl-pendiente { background: #FEF3C7; color: #92400E; } .dl-en_camino { background: #DBEAFE; color: #1E40AF; }
    .dl-entregado { background: #D1FAE5; color: #065F46; } .dl-devuelto { background: #FEE2E2; color: #991B1B; }
    .dl-btn { font-size: .75rem; font-weight: 600; padding: .25rem .55rem; border-radius: 6px; border: 1px solid #E5E7EB; background: #fff; cursor: pointer; }
    .dl-btn:hover { border-color: var(--primary-600); color: var(--primary-700); }
    .dl-tabla { width: 100%; font-size: .85rem; border-collapse: collapse; }
    .dl-tabla th, .dl-tabla td { padding: .45rem .5rem; border-bottom: 1px solid #F3F4F6; text-align: left; }
    .dl-num { text-align: right !important; font-variant-numeric: tabular-nums; }
  </style>

  <div class="flex justify-end">{{ $this->abrirTurnoAction }}</div>

  @php $abiertos = $this->turnosAbiertos(); @endphp
  @if ($abiertos->isEmpty())
    <div class="dl-card dl-muted">No hay deliverys abiertos. Ábrele uno a un motorista para poder asignarle ventas desde la caja.</div>
  @else
    <div class="dl-grid">
      @foreach ($abiertos as $turno)
        @php $r = $this->resumenDe($turno); @endphp
        <div class="dl-card" wire:key="turno-{{ $turno->id }}">
          <div class="dl-cab">
            <div>
              <div class="dl-nombre">{{ $turno->motorista?->name }}</div>
              <div class="dl-muted">Desde {{ $turno->abierto_en->format('h:i A') }} · {{ $r['entregadas'] }} entregadas · {{ $r['abiertas'] }} pendientes</div>
            </div>
            <span style="display:flex;gap:.4rem;align-items:center">
              <a href="{{ \App\Support\DocumentoImprimible::url('delivery', $turno) }}" target="_blank" class="dl-btn" title="Imprimir hoja del motorista" aria-label="Imprimir"><x-filament::icon icon="heroicon-o-printer" style="width:16px;height:16px;display:inline" /></a>
              {{ ($this->cerrarTurnoAction)(['turno' => $turno->id]) }}
            </span>
          </div>
          <div class="dl-cifras">
            <div class="dl-cifra"><span class="dl-muted">Fondo</span><b>RD$ {{ number_format((float) $r['fondo'], 2) }}</b></div>
            <div class="dl-cifra"><span class="dl-muted">Efectivo sin entregar</span><b>RD$ {{ number_format((float) $r['efectivo_cobrado'], 2) }}</b></div>
            @if ((float) $r['rendido'] > 0)
              <div class="dl-cifra"><span class="dl-muted">Ya entregó</span><b>RD$ {{ number_format((float) $r['rendido'], 2) }}</b></div>
            @endif
            <div class="dl-cifra"><span class="dl-muted">Debe traer</span><b>RD$ {{ number_format((float) $r['esperado'], 2) }}</b></div>
          </div>

          @forelse ($turno->entregas as $e)
            <div class="dl-ent" wire:key="ent-{{ $e->id }}">
              <div class="dl-fila">
                <span><strong>{{ $e->cliente_nombre ?: $e->venta?->nombreCliente() }}</strong>
                  <span class="dl-muted">{{ $e->venta?->ncf ?? '#'.$e->venta_id }}</span></span>
                <span class="dl-badge dl-{{ $e->estado->value }}">{{ $e->estado->etiqueta() }}</span>
              </div>
              <div class="dl-muted">{{ $e->direccion }}@if ($e->telefono) · {{ $e->telefono }}@endif</div>
              <div class="dl-fila">
                <span style="font-size:.85rem">
                  RD$ {{ number_format((float) $e->venta?->total, 2) }}
                  @if ($e->cobra_motorista)
                    · <strong>cobra él</strong> ({{ $e->venta?->forma_pago?->value ?? $e->venta?->forma_pago }})
                    @if ((float) $e->venta?->vuelto > 0) · lleva RD$ {{ number_format((float) $e->venta->vuelto, 2) }} de vuelto @endif
                  @else
                    · pagado en caja
                  @endif
                </span>
                @if ($e->estado === \App\Enums\EstadoEntrega::ENTREGADO && $e->cobra_motorista)
                  @if ($e->rendido_en)
                    <span class="dl-muted" style="font-size:.8rem">Entregó RD$ {{ number_format((float) $e->rendido_monto, 2) }} · {{ $e->rendido_en->format('h:i A') }}
                      @if ((float) $e->rendido_diferencia < 0)<strong style="color:#B91C1C"> (faltó {{ number_format(abs((float) $e->rendido_diferencia), 2) }})</strong>@endif
                    </span>
                  @elseif ((float) $this->efectivoDeEntrega($e) > 0)
                    <span style="display:flex;gap:.4rem;align-items:center">
                      @if ($this->rindeCadaEntrega())<strong style="font-size:.8rem;color:#B45309">Debe RD$ {{ number_format((float) $this->efectivoDeEntrega($e), 2) }}</strong>@endif
                      {{ ($this->rendirEntregaAction)(['entrega' => $e->id]) }}
                    </span>
                  @endif
                @endif
                @if ($e->estado->abierta())
                  <span style="display:flex;gap:.3rem">
                    @if ($e->estado === \App\Enums\EstadoEntrega::PENDIENTE)
                      <button type="button" class="dl-btn" wire:click="marcar({{ $e->id }}, 'en_camino')">Salió</button>
                    @endif
                    <button type="button" class="dl-btn" wire:click="marcar({{ $e->id }}, 'entregado')">Entregado</button>
                    @if ($this->puedeGestionar())
                      <button type="button" class="dl-btn" wire:click="marcar({{ $e->id }}, 'devuelto')" wire:confirm="¿Devuelto? La venta se anula y la mercancía vuelve al inventario.">Devuelto</button>
                    @endif
                  </span>
                @endif
              </div>
            </div>
          @empty
            <p class="dl-muted">Sin entregas todavía. Asígnale ventas desde la caja marcando "Delivery".</p>
          @endforelse
        </div>
      @endforeach
    </div>
  @endif

  @php $cerrados = $this->turnosCerrados(); @endphp
  @if ($cerrados->isNotEmpty())
    <div class="dl-card">
      <h3 style="font-weight:700;margin-bottom:.5rem">Cuadres recientes</h3>
      <table class="dl-tabla">
        <thead><tr><th>Motorista</th><th>Cerrado</th><th class="dl-num">Entregas</th><th class="dl-num">Debía</th><th class="dl-num">Entregó</th><th class="dl-num">Diferencia</th><th>Recibió</th><th></th></tr></thead>
        <tbody>
          @foreach ($cerrados as $t)
            <tr>
              <td>{{ $t->motorista?->name }}</td>
              <td>{{ $t->cerrado_en?->format('d/m h:i A') }}</td>
              <td class="dl-num">{{ $t->entregadas_count }}</td>
              <td class="dl-num">{{ number_format((float) $t->efectivo_esperado, 2) }}</td>
              <td class="dl-num">{{ number_format((float) $t->efectivo_contado, 2) }}</td>
              <td class="dl-num" style="font-weight:700;color:{{ (float) $t->diferencia < 0 ? '#B91C1C' : ((float) $t->diferencia > 0 ? '#047857' : 'inherit') }}">{{ number_format((float) $t->diferencia, 2) }}</td>
              <td>{{ $t->cerradoPor?->name }}</td>
              <td><a href="{{ \App\Support\DocumentoImprimible::url('delivery', $t) }}" target="_blank" title="Imprimir cuadre" aria-label="Imprimir cuadre"><x-filament::icon icon="heroicon-o-printer" style="width:16px;height:16px" /></a></td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @endif
</x-filament-panels::page>
