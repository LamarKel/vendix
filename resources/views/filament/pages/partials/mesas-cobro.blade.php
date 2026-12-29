{{-- Cobro de la cuenta. Ningún campo de dinero abre el teclado de la tablet: se usa el de la pantalla. --}}
@php $cobro = $this->datosCobro($comanda); @endphp
<div class="ms-elige" role="dialog" aria-modal="true" aria-label="Cobrar {{ $comanda->titulo() }}" wire:key="cobro-{{ $comanda->id }}-{{ $comanda->total }}"
  x-data="cobroMesa({ total: {{ (float) $comanda->total }}, comprobante: @js($cobro['comprobante']) })"
  x-on:keydown.window="teclado($event)" x-on:keydown.escape.window="buscando ? buscando = false : $wire.set('cobrando', false)">
  <div class="ms-cobro" x-show="! buscando">
    <div>
      <div class="ms-fila">
        <h2 style="font-family:Manrope,Inter,sans-serif;font-size:1.15rem;font-weight:700">{{ $comanda->titulo() }}</h2>
        <button type="button" class="ms-btn ms-ico" style="border:0" wire:click="$set('cobrando', false)" aria-label="Cerrar"><x-filament::icon icon="heroicon-o-x-mark" /></button>
      </div>
      <div class="ms-fila"><span class="ms-gris">Total a cobrar</span><span class="ms-total ms-num">{{ $dinero($comanda->total) }}</span></div>
      <div class="ms-formas" role="radiogroup" aria-label="Forma de pago">
        @foreach (['efectivo' => 'Efectivo', 'tarjeta' => 'Tarjeta', 'transferencia' => 'Transferencia', 'mixto' => 'Efectivo y tarjeta'] as $valor => $texto)
          <button type="button" class="ms-op" role="radio" x-bind:aria-checked="forma === '{{ $valor }}' ? 'true' : 'false'" x-on:click="elegir('{{ $valor }}')">{{ $texto }}</button>
        @endforeach
      </div>
      <label>Comprobante
        <select class="ms-campo" x-model="comprobante">
          @foreach ($cobro['comprobantes'] as $valor => $texto)<option value="{{ $valor }}" @selected((string) $valor === $cobro['comprobante'])>{{ $texto }}</option>@endforeach
        </select>
      </label>
      <label>Cliente
        <button type="button" class="ms-btn ms-fila" x-on:click="buscando = true; $nextTick(() => $refs.cliente.focus())"><span x-text="cliente ? cliente.nombre : 'Al portador'">Al portador</span><span class="ms-gris">Cambiar</span></button>
      </label>
      @if ($comanda->tipo === \App\Enums\TipoComanda::DELIVERY)
        <label>Motorista
          <select class="ms-campo" x-model="turno">
            <option value="">Sin motorista asignado</option>
            @foreach ($cobro['motoristas'] as $id => $nombre)<option value="{{ $id }}">{{ $nombre }}</option>@endforeach
          </select>
        </label>
        <button type="button" class="ms-op" role="checkbox" x-cloak x-show="turno !== ''" x-bind:aria-checked="cobraMotorista ? 'true' : 'false'" x-on:click="cobraMotorista = ! cobraMotorista"><span>El motorista cobra al entregar</span><span x-text="cobraMotorista ? 'Sí' : 'No'"></span></button>
      @endif
    </div>
    <div>
      <button type="button" class="ms-monto" x-cloak x-show="forma === 'mixto'" x-on:click="campo = 'tarjeta'" x-bind:aria-pressed="campo === 'tarjeta' ? 'true' : 'false'"><span class="ms-gris">En tarjeta</span><b class="ms-num" x-text="tarjeta || '0'"></b></button>
      <button type="button" class="ms-monto" x-show="conMonto" x-on:click="campo = 'efectivo'" x-bind:aria-pressed="campo === 'efectivo' ? 'true' : 'false'"><span class="ms-gris">Efectivo recibido</span><b class="ms-num" x-text="efectivo || '0'">0</b></button>
      <div class="ms-fila" x-show="conMonto" style="min-height:1.8rem" aria-live="polite">
        <span class="ms-gris" x-text="dif < 0 ? 'Falta' : 'Devuelta'">Falta</span>
        <b class="ms-num" style="font-size:1.2rem" x-bind:style="dif < 0 ? 'color:#B42318' : 'color:var(--verde)'" x-text="dinero(Math.abs(dif))"></b>
      </div>
      <div class="ms-teclas" x-show="conMonto">
        @foreach (['7', '8', '9', 500, '4', '5', '6', 1000, '1', '2', '3', 2000, '.', '0', 'borrar', 'exacto'] as $t)
          @if (is_int($t))<button type="button" class="ms-bill" x-on:click="poner({{ $t }})">{{ number_format($t) }}</button>
          @elseif ($t === 'exacto')<button type="button" class="ms-bill" x-on:click="exacto()">Exacto</button>
          @elseif ($t === 'borrar')<button type="button" x-on:click="tecla('borrar')" aria-label="Borrar"><x-filament::icon icon="heroicon-o-backspace" style="width:24px;height:24px;margin:auto" /></button>
          @else<button type="button" x-on:click="tecla('{{ $t }}')">{{ $t }}</button>@endif
        @endforeach
      </div>
      <p class="ms-vacio" x-cloak x-show="! conMonto" style="flex:1;align-content:center">Se cobra el total completo.</p>
      <button type="button" class="ms-btn ms-btn-p" style="min-height:50px;font-size:1.05rem;flex-shrink:0" x-bind:disabled="! listo || enviando" x-on:click="cobrar()" x-text="enviando ? 'Cobrando...' : 'Cobrar'">Cobrar</button>
    </div>
  </div>
  <div class="ms-hoja" x-cloak x-show="buscando" style="align-self:start">
    <div class="ms-cab ms-fila">
      <input type="search" class="ms-campo" style="min-height:44px" x-ref="cliente" x-model="texto" x-on:input.debounce.350ms="buscar()" placeholder="Nombre, RNC o cédula" aria-label="Buscar cliente">
      <button type="button" class="ms-btn" style="min-height:44px" x-on:click="buscando = false">Volver</button>
    </div>
    <div class="ms-grupos" style="display:grid;gap:.4rem;padding-top:.8rem">
      <button type="button" class="ms-op" x-on:click="cliente = null; buscando = false">Al portador</button>
      <template x-for="c in clientes" x-bind:key="c.id">
        <button type="button" class="ms-op" x-on:click="cliente = c; buscando = false"><span x-text="c.nombre"></span><span class="ms-gris ms-num" x-text="c.documento ?? ''"></span></button>
      </template>
    </div>
  </div>
</div>
