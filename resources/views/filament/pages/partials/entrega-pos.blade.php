{{-- Cómo sale la mercancía: se la lleva ahora, delivery (motorista) o despacho después (ferretería). --}}
@php
  $hayDelivery = $this->puedeHacerDelivery();
  $hayDespacho = $this->puedeMandarADespacho();
@endphp
@if ($hayDelivery || $hayDespacho)
  <div class="pt-seccion">
    <label>Entrega</label>
    <div class="pt-opciones">
      <button type="button" class="{{ ! $esDelivery && ! $despachoPosterior ? 'pt-primario' : '' }}"
        wire:click="elegirEntrega('ahora')">Se lo lleva ahora</button>
      @if ($hayDelivery)
        <button type="button" class="{{ $esDelivery ? 'pt-primario' : '' }}"
          wire:click="elegirEntrega('delivery')">🛵 Delivery</button>
      @endif
      @if ($hayDespacho)
        <button type="button" class="{{ $despachoPosterior && ! $esDelivery ? 'pt-primario' : '' }}"
          wire:click="elegirEntrega('despacho')">🚚 Se despacha después</button>
      @endif
    </div>

    @if ($esDelivery)
      <div class="pt-entrega-campos">
        <select wire:model="deliveryTurnoId">
          <option value="">Motorista…</option>
          @foreach ($this->turnosDeliveryAbiertos() as $turno)
            <option value="{{ $turno->id }}">{{ $turno->motorista?->name }} ({{ $turno->pendientes_count }} pend.)</option>
          @endforeach
        </select>
        <input type="text" placeholder="Teléfono" wire:model="deliveryTelefono" />
        <input type="text" placeholder="Nombre de quien recibe" wire:model="deliveryNombre" style="grid-column: 1 / -1" />
        <input type="text" placeholder="Dirección / sector / referencia" wire:model="deliveryDireccion" style="grid-column: 1 / -1" />
        <label class="pt-check" style="grid-column: 1 / -1">
          <input type="checkbox" wire:model="deliveryCobraMotorista" /> Cobra el motorista al entregar
        </label>
      </div>
      <p class="pt-muted" style="margin-top:.35rem;font-size:.8rem">El cargo de envío ya se agregó al carrito.</p>
    @elseif ($despachoPosterior)
      <p class="pt-muted" style="margin-top:.4rem;font-size:.85rem">Se cobra ahora; la mercancía sale del patio después, con conduce (Ventas → Despachos).</p>
    @endif
  </div>
@endif
