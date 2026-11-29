{{-- Delivery en el POS: se marca, se elige el motorista (con delivery abierto), la dirección y si él cobra. --}}
@if ($this->puedeHacerDelivery())
  <div class="{{ $clase ?? 'vx-card' }}">
    <label style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;cursor:pointer">
      <span class="vx-titulo" style="margin:0"><span>Delivery</span></span>
      <input type="checkbox" wire:model.live="esDelivery" />
    </label>
    @if ($esDelivery)
      <div style="display:grid;gap:.4rem;margin-top:.5rem">
        <select class="form-select" wire:model="deliveryTurnoId">
          <option value="">Motorista…</option>
          @foreach ($this->turnosDeliveryAbiertos() as $turno)
            <option value="{{ $turno->id }}">{{ $turno->motorista?->name }} ({{ $turno->pendientes_count }} pend.)</option>
          @endforeach
        </select>
        <input type="text" class="form-input" placeholder="Nombre de quien recibe" wire:model="deliveryNombre" />
        <input type="text" class="form-input" placeholder="Teléfono" wire:model="deliveryTelefono" />
        <input type="text" class="form-input" placeholder="Dirección / sector / referencia" wire:model="deliveryDireccion" />
        <label style="display:flex;gap:.4rem;align-items:center;font-size:.85rem">
          <input type="checkbox" wire:model="deliveryCobraMotorista" /> Cobra el motorista (al entregar)
        </label>
        <p class="vx-muted" style="font-size:.75rem;margin:0">
          Si cobra el motorista en efectivo, pon en el cobro con cuánto paga el cliente: el vuelto lo lleva él.
          El cargo por envío ya está en el carrito (su precio se cambia en Productos → ENVIO).
        </p>
      </div>
    @endif
  </div>
@endif

{{-- Ferretería: se cobra ahora y la mercancía sale después, por partes, con conduce. --}}
@if ($this->puedeMandarADespacho() && ! $esDelivery)
  <div class="{{ $clase ?? 'vx-card' }}">
    <label style="display:flex;align-items:center;justify-content:space-between;gap:.5rem;cursor:pointer">
      <span>
        <span class="vx-titulo" style="margin:0"><span>Se despacha después</span></span>
        <span class="vx-muted" style="font-size:.75rem">Patio o camión, con conduce</span>
      </span>
      <input type="checkbox" wire:model="despachoPosterior" />
    </label>
  </div>
@endif
