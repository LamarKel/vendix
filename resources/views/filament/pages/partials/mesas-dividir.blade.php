{{-- Dividir la cuenta: cada quien lo suyo (una factura por cuenta) o partes iguales (una factura entre varios). --}}
<div class="ms-elige" role="dialog" aria-modal="true" aria-label="Dividir cuenta" wire:key="dividir-{{ $comanda->id }}-{{ $comanda->total }}"
  x-data="dividirCuenta({ total: {{ (float) $comanda->total }}, personas: {{ max(2, min(20, $comanda->comensales)) }}, unidades: @js($this->unidadesPorDividir($comanda)) })"
  x-on:keydown.escape.window="$wire.set('dividiendo', false)">
  <div class="ms-hoja" style="width:min(720px,100%)">
    <div class="ms-cab" style="display:grid;gap:.7rem">
      <div class="ms-fila">
        <h2>Dividir cuenta</h2>
        <button type="button" class="ms-btn ms-ico" style="border:0" wire:click="$set('dividiendo', false)" aria-label="Cerrar"><x-filament::icon icon="heroicon-o-x-mark" /></button>
      </div>
      <div class="ms-formas" role="radiogroup" aria-label="Cómo se divide">
        <button type="button" class="ms-op" role="radio" x-bind:aria-checked="modo === 'suyo' ? 'true' : 'false'" x-on:click="modo = 'suyo'">Cada quien lo suyo</button>
        <button type="button" class="ms-op" role="radio" x-bind:aria-checked="modo === 'iguales' ? 'true' : 'false'" x-on:click="modo = 'iguales'">Partes iguales</button>
      </div>
      <div x-show="modo === 'suyo'" class="ms-pila">
        <div class="ms-fichas" role="tablist" aria-label="Cuentas">
          <template x-for="n in cuentas" x-bind:key="n"><button type="button" class="ms-btn" role="tab" x-bind:aria-selected="activa === n ? 'true' : 'false'" x-on:click="activa = n" x-text="'Cuenta ' + n"></button></template>
          <button type="button" class="ms-btn" x-show="cuentas < 20" x-on:click="cuentas++; activa = cuentas">+ Otra</button>
        </div>
        <span class="ms-gris">Toca lo que paga la <b x-text="'Cuenta ' + activa"></b>. Si lo tocas en dos cuentas, se comparte.</span>
      </div>
    </div>
    <div class="ms-grupos" x-show="modo === 'suyo'" style="padding-top:.8rem">
      <div style="display:grid;gap:.4rem">
        <template x-for="(u, i) in unidades" x-bind:key="i">
          <button type="button" class="ms-op" role="checkbox" x-bind:aria-checked="u.cuentas.includes(activa) ? 'true' : 'false'" x-on:click="tocar(u)">
            <span><span x-text="u.texto"></span><br><span class="ms-gris" style="font-weight:400" x-bind:style="u.cuentas.length ? '' : 'color:var(--ambar)'" x-text="quien(u)"></span></span>
            <span class="ms-num" x-text="u.precio"></span>
          </button>
        </template>
      </div>
    </div>
    <div class="ms-grupos" x-cloak x-show="modo === 'iguales'" style="padding:1.2rem 1.1rem"><div class="ms-pila" style="gap:1rem">
      <div class="ms-fila"><span>Personas</span><span class="ms-cant"><button type="button" x-on:click="personas = Math.max(2, personas - 1)" aria-label="Menos">&minus;</button><span x-text="personas"></span><button type="button" x-on:click="personas = Math.min(20, personas + 1)" aria-label="Más">+</button></span></div>
      <div class="ms-fila"><span class="ms-gris">Cada una paga</span><span class="ms-total ms-num" x-text="cadaUna"></span></div>
      <p class="ms-gris">Sale una sola factura y cada persona paga su parte en efectivo, tarjeta o transferencia. Si cada una quiere su factura, usa «Cada quien lo suyo» y comparte los artículos.</p>
    </div></div>
    <div class="ms-pie">
      <div class="ms-dos" x-show="modo === 'suyo'">
        <button type="button" class="ms-btn" x-bind:disabled="faltan === 0" x-on:click="compartirResto()" x-text="faltan ? 'Lo que falta (' + faltan + '), entre todas' : 'Todo repartido'"></button>
        <button type="button" class="ms-btn ms-btn-p" x-bind:disabled="! listo || enviando" x-on:click="guardar()">Dividir cuenta</button>
      </div>
      @if ($this->puedeCobrar())
        <button type="button" class="ms-btn ms-btn-p" x-cloak x-show="modo === 'iguales'" x-on:click="$wire.cobrarEntre(personas)" x-text="'Cobrar entre ' + personas"></button>
      @endif
    </div>
  </div>
</div>
