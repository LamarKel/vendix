<x-filament-panels::page>
  <style>
    .dp-grid { display: grid; gap: 1rem; grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr); align-items: start; }
    @media (max-width: 1024px) { .dp-grid { grid-template-columns: 1fr; } }
    .dp-card { background: #fff; border: 1px solid #E5E7EB; border-radius: 12px; padding: 1rem; }
    .dark .dp-card { background: #111827; border-color: #374151; }
    .dp-muted { color: #6B7280; font-size: .8rem; }
    .dp-in { width: 100%; height: 38px; border: 1px solid #D1D5DB; border-radius: 8px; padding: 0 .7rem; font-size: .9rem; background: transparent; }
    .dp-lista button { width: 100%; text-align: left; display: flex; justify-content: space-between; gap: .5rem; padding: .6rem .5rem; border-bottom: 1px solid #F3F4F6; }
    .dp-lista button:hover, .dp-lista .dp-sel { background: #ECFDF6; }
    .dp-badge { font-size: .7rem; font-weight: 700; padding: .1rem .45rem; border-radius: 999px; }
    .dp-pendiente { background: #FEF3C7; color: #92400E; } .dp-parcial { background: #DBEAFE; color: #1E40AF; } .dp-completo { background: #D1FAE5; color: #065F46; }
    .dp-tabla { width: 100%; font-size: .875rem; border-collapse: collapse; }
    .dp-tabla th, .dp-tabla td { padding: .45rem .5rem; border-bottom: 1px solid #F3F4F6; text-align: left; }
    .dp-tabla th { font-size: .72rem; text-transform: uppercase; color: #6B7280; }
    .dp-num { text-align: right !important; font-variant-numeric: tabular-nums; }
    .dp-btn { height: 34px; padding: 0 .8rem; border-radius: 8px; border: 1px solid #D1D5DB; font-size: .85rem; font-weight: 600; background: #fff; }
    .dp-btn-primario { background: var(--primary-600); border-color: var(--primary-600); color: #fff; }
    .dp-form { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; margin-top: .75rem; }
  </style>

  <div x-data x-on:abrir-conduce.window="window.open($event.detail.url, '_blank')"></div>

  <div class="dp-grid">
    {{-- Izquierda: facturas por entregar --}}
    <div class="dp-card">
      <input type="text" class="dp-in" placeholder="Buscar por cliente, NCF o número…" wire:model.live.debounce.300ms="busqueda" />
      <div class="dp-lista" style="margin-top:.5rem">
        @forelse ($this->pendientes() as $v)
          <button type="button" wire:key="pv-{{ $v->id }}" wire:click="seleccionar({{ $v->id }})" @class(['dp-sel' => $ventaId === $v->id])>
            <span>
              <strong>{{ $v->nombreCliente() }}</strong><br>
              <span class="dp-muted">{{ $v->ncf ?? '#'.$v->id }} · {{ $v->fecha?->format('d/m/Y') }} · {{ $v->despachos_count }} conduce(s)</span>
            </span>
            <span class="dp-badge dp-{{ $v->estado_despacho->value }}">{{ $v->estado_despacho->etiqueta() }}</span>
          </button>
        @empty
          <p class="dp-muted" style="padding:.75rem 0">No hay mercancía pendiente de entrega{{ $busqueda !== '' ? ' con esa búsqueda' : '' }}.</p>
        @endforelse
      </div>

      @if ($this->puedeDespachar())
        <div style="margin-top:1rem;border-top:1px solid #F3F4F6;padding-top:.75rem">
          <p class="dp-muted" style="margin-bottom:.35rem">¿Una factura que no se marcó "se despacha después"?</p>
          <div style="display:flex;gap:.4rem">
            <input type="text" class="dp-in" placeholder="NCF o número de factura" wire:model="ncfParaDespacho" wire:keydown.enter="mandarADespacho" />
            <button type="button" class="dp-btn" wire:click="mandarADespacho">Mandar a despacho</button>
          </div>
        </div>
      @endif
    </div>

    {{-- Derecha: la factura elegida --}}
    <div class="dp-card">
      @if ($venta = $this->ventaSeleccionada())
        <div style="display:flex;justify-content:space-between;gap:.5rem;align-items:flex-start">
          <div>
            <h3 style="font-weight:700;font-size:1.05rem">{{ $venta->nombreCliente() }}</h3>
            <p class="dp-muted">{{ $venta->etiquetaComprobante() }} {{ $venta->ncf }} · {{ $venta->fecha?->format('d/m/Y h:i A') }} · RD$ {{ number_format((float) $venta->total, 2) }}</p>
          </div>
          <button type="button" class="dp-btn" wire:click="cerrarSeleccion">Cerrar</button>
        </div>

        <table class="dp-tabla" style="margin-top:.75rem">
          <thead><tr><th>Artículo</th><th class="dp-num">Vendido</th><th class="dp-num">Entregado</th><th class="dp-num">Pendiente</th>@if ($this->puedeDespachar())<th class="dp-num">Sale ahora</th>@endif</tr></thead>
          <tbody>
            @foreach ($this->lineas() as $l)
              @php $q = fn ($n) => rtrim(rtrim($n, '0'), '.'); $hay = bccomp($l['pendiente'], '0', 3) > 0; @endphp
              <tr wire:key="dl-{{ $l['detalle_id'] }}">
                <td>{{ $l['descripcion'] }}</td>
                <td class="dp-num">{{ $q($l['vendido']) }}</td>
                <td class="dp-num">{{ $q($l['despachado']) }}</td>
                <td class="dp-num" style="font-weight:700">{{ $q($l['pendiente']) }}</td>
                @if ($this->puedeDespachar())
                  <td class="dp-num">
                    @if ($hay)
                      <input type="number" min="0" step="0.001" max="{{ $l['pendiente'] }}" class="dp-in" style="width:100px;text-align:right" wire:model="cantidades.{{ $l['detalle_id'] }}" placeholder="0" />
                    @else
                      <span class="dp-muted">Completo</span>
                    @endif
                  </td>
                @endif
              </tr>
            @endforeach
          </tbody>
        </table>

        @if ($this->puedeDespachar())
          <div style="display:flex;justify-content:flex-end;margin-top:.4rem">
            <button type="button" class="dp-btn" wire:click="todoLoPendiente">Llenar con todo lo pendiente</button>
          </div>

          <div class="dp-form">
            <select class="dp-in" wire:model.live="tipo">
              <option value="retiro">Retira el cliente (patio)</option>
              <option value="envio">Envío en camión</option>
            </select>
            <input type="text" class="dp-in" placeholder="Quién recibe" wire:model="recibe" />
            @if ($tipo === 'envio')
              <input type="text" class="dp-in" placeholder="Chofer" wire:model="chofer" />
              <input type="text" class="dp-in" placeholder="Vehículo / placa" wire:model="vehiculo" />
              <input type="text" class="dp-in" style="grid-column: span 2" placeholder="Dirección de entrega" wire:model="direccion" />
            @endif
            <input type="text" class="dp-in" style="grid-column: span 2" placeholder="Notas (opcional)" wire:model="notas" />
          </div>
          <div style="display:flex;justify-content:flex-end;margin-top:.75rem">
            <button type="button" class="dp-btn dp-btn-primario" wire:click="despachar" wire:loading.attr="disabled">Despachar e imprimir conduce</button>
          </div>
        @endif

        @if ($venta->despachos->isNotEmpty())
          <h4 style="font-weight:700;margin-top:1.25rem">Conduces de esta factura</h4>
          <table class="dp-tabla">
            @foreach ($venta->despachos as $d)
              <tr>
                <td><strong>{{ $d->numero() }}</strong></td>
                <td>{{ $d->created_at->format('d/m h:i A') }}</td>
                <td>{{ $d->esEnvio() ? 'Envío' : 'Retiro' }}{{ $d->recibe ? ' · '.$d->recibe : '' }}</td>
                <td>{{ $d->user?->name }}</td>
                <td class="dp-num"><a href="{{ route('despachos.pdf', $d) }}" target="_blank" style="color:var(--primary-700);font-weight:600">Imprimir</a></td>
              </tr>
            @endforeach
          </table>
        @endif
      @else
        <p class="dp-muted">Elige una factura de la izquierda para ver qué falta por entregar.</p>

        @php $recientes = $this->recientes(); @endphp
        @if ($recientes->isNotEmpty())
          <h4 style="font-weight:700;margin-top:1rem">Últimos conduces</h4>
          <table class="dp-tabla">
            @foreach ($recientes as $d)
              <tr>
                <td><strong>{{ $d->numero() }}</strong></td>
                <td>{{ $d->venta?->cliente?->nombre ?? 'Al portador' }}</td>
                <td>{{ $d->created_at->format('d/m h:i A') }}</td>
                <td>{{ $d->esEnvio() ? 'Envío' : 'Retiro' }}</td>
                <td class="dp-num"><a href="{{ route('despachos.pdf', $d) }}" target="_blank" style="color:var(--primary-700);font-weight:600">Imprimir</a></td>
              </tr>
            @endforeach
          </table>
        @endif
      @endif
    </div>
  </div>
</x-filament-panels::page>
