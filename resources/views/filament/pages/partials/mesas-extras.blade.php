{{-- Extras del plato tocado ($plato). La selección vive en el navegador; el servidor vuelve a validar reglas y precios. --}}
@php
  $grupos = $plato['grupos']->map(fn ($g) => ['id' => $g->id, 'min' => $g->minimo, 'max' => $g->maximo,
    'ops' => $g->opciones->map(fn ($o) => ['id' => $o->id, 'precio' => (float) $o->precio])->values()])->values();
@endphp
<div class="ms-elige" role="dialog" aria-modal="true" aria-label="{{ $plato['nombre'] }}" wire:key="elige-{{ $plato['producto_id'] }}-{{ $plato['presentacion_id'] }}"
  x-data="{
    grupos: @js($grupos), sel: [], nota: '',
    de(g) { return g.ops.filter((o) => this.sel.includes(o.id)); },
    tocar(gid, id) {
      const g = this.grupos.find((x) => x.id === gid);
      if (this.sel.includes(id)) { this.sel = this.sel.filter((x) => x !== id); return; }
      if (g.max === 1) { const ids = g.ops.map((o) => o.id); this.sel = this.sel.filter((x) => ! ids.includes(x)); }
      else if (g.max && this.de(g).length >= g.max) return;
      this.sel = [...this.sel, id];
    },
    get listo() { return this.grupos.every((g) => this.de(g).length >= g.min); },
    get total() { return {{ (float) $plato['precio'] }} + this.grupos.flatMap((g) => this.de(g)).reduce((s, o) => s + o.precio, 0); },
  }"
  x-on:click.self="$wire.set('eligiendo', null)" x-on:keydown.escape.window="$wire.set('eligiendo', null)">
  <div class="ms-hoja">
    <div class="ms-cab ms-fila">
      <h2>{{ $plato['nombre'] }}</h2>
      <button type="button" class="ms-btn ms-ico" style="border:0" wire:click="$set('eligiendo', null)" aria-label="Cerrar"><x-filament::icon icon="heroicon-o-x-mark" /></button>
    </div>
    <div class="ms-grupos">
      @foreach ($plato['grupos'] as $g)
        <div style="padding-top:.8rem" role="group" aria-label="{{ $g->nombre }}">
          <div class="ms-fila"><strong>{{ $g->nombre }}</strong><span class="ms-gris" style="font-size:.82rem">{{ $g->regla() }}</span></div>
          <div class="ms-ops">
            @foreach ($g->opciones as $o)
              <button type="button" class="ms-op" role="{{ $g->maximo === 1 ? 'radio' : 'checkbox' }}" x-bind:aria-checked="sel.includes({{ $o->id }}) ? 'true' : 'false'" x-on:click="tocar({{ $g->id }}, {{ $o->id }})">
                <span>{{ $o->nombre }}</span>@if ((float) $o->precio > 0)<span class="ms-num ms-gris">+{{ number_format((float) $o->precio, 2) }}</span>@endif
              </button>
            @endforeach
          </div>
        </div>
      @endforeach
      <input type="text" class="ms-campo" style="margin-top:1.1rem;min-height:44px" maxlength="150" x-model="nota" placeholder="Nota para cocina" aria-label="Nota para cocina">
    </div>
    <div class="ms-pie">
      <button type="button" class="ms-btn ms-btn-p" x-bind:disabled="! listo" wire:loading.attr="disabled" wire:target="agregar"
        x-on:click="$wire.agregar({{ $plato['producto_id'] }}, {{ $plato['presentacion_id'] ?? 'null' }}, sel, nota)">
        <span x-text="'Agregar, RD$ ' + total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })">Agregar</span>
      </button>
    </div>
  </div>
</div>
