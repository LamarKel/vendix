{{-- Cobro de la cuenta. Ningún campo de dinero abre el teclado de la tablet: se usa el de la pantalla. --}}
@php
  $cobro = $this->datosCobro($comanda);
  $aCobrar = $cuentaCobro ? ($this->totalesPorCuenta($comanda)[$cuentaCobro] ?? 0) : $comanda->total;
  $tituloCobro = $comanda->titulo().($cuentaCobro ? " - Cuenta {$cuentaCobro}" : '');
@endphp
<div class="ms-elige" role="dialog" aria-modal="true" aria-label="Cobrar {{ $tituloCobro }}" wire:key="cobro-{{ $comanda->id }}-{{ $cuentaCobro }}-{{ $personasCobro }}-{{ $aCobrar }}"
  x-data="cobroMesa({ total: {{ (float) $aCobrar }}, personas: {{ $personasCobro }}, comprobante: @js($cobro['comprobante']) })"
  x-on:keydown.window="teclado($event)" x-on:keydown.escape.window="buscando ? buscando = false : $wire.set('cobrando', false)">
  <div class="ms-cobro" x-show="! buscando">
    <div>
      <div class="ms-fila">
        <h2 style="font-family:Manrope,Inter,sans-serif;font-size:1.15rem;font-weight:700">{{ $tituloCobro }}</h2>
        <button type="button" class="ms-btn ms-ico" style="border:0" wire:click="$set('cobrando', false)" aria-label="Cerrar"><x-filament::icon icon="heroicon-o-x-mark" /></button>
      </div>
      <div class="ms-fila"><span class="ms-gris">Total a cobrar</span><span class="ms-total ms-num">{{ $dinero($aCobrar) }}</span></div>
      <div class="ms-formas" role="radiogroup" aria-label="Forma de pago">
        @foreach (['efectivo' => 'Efectivo', 'tarjeta' => 'Tarjeta', 'transferencia' => 'Transferencia', 'mixto' => 'Efectivo y tarjeta', ...($comanda->tipo === \App\Enums\TipoComanda::DELIVERY || ! $this->puede('comandas.dividir') ? [] : ['varios' => 'Entre varias personas'])] as $valor => $texto)
          <button type="button" class="ms-op" role="radio" x-bind:aria-checked="forma === '{{ $valor }}' ? 'true' : 'false'" x-on:click="elegir('{{ $valor }}')" @if ($valor === 'varios') style="grid-column:1/-1" @endif>{{ $texto }}</button>
        @endforeach
      </div>
      <div x-cloak x-show="forma === 'varios'" class="ms-pila">
        <div class="ms-fila"><span>Personas</span><span class="ms-cant"><button type="button" x-on:click="personas = Math.max(2, pagos.length + (falta > 0 ? 1 : 0), personas - 1)" aria-label="Menos">&minus;</button><span x-text="personas"></span><button type="button" x-on:click="personas = Math.min(20, personas + 1)" aria-label="Más">+</button></span></div>
        <template x-for="(p, i) in pagos" x-bind:key="i">
          <div class="ms-fila"><span><span x-text="i + 1"></span>. <span x-text="{ efectivo: 'Efectivo', tarjeta: 'Tarjeta', transferencia: 'Transferencia' }[p.forma]"></span> <span class="ms-gris" x-show="p.recibido > p.monto" x-text="'devuelta ' + dinero(n(p.recibido - p.monto))"></span> <span class="ms-gris" x-show="p.aprobacion" x-text="'aprob. ' + p.aprobacion"></span></span>
            <span><b class="ms-num" x-text="dinero(p.monto)"></b> <button type="button" class="ms-enlace" style="padding:.4rem" x-on:click="pagos.splice(i, 1)">Quitar</button></span></div>
        </template>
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
      <div x-cloak x-show="forma === 'varios' && falta > 0" class="ms-pila">
        <div class="ms-fila"><b x-text="'Pago ' + (pagos.length + 1) + ' de ' + Math.max(personas, pagos.length + 1)"></b><span class="ms-gris">Falta <span class="ms-num" x-text="dinero(falta)"></span></span></div>
        <div class="ms-tres-f" role="radiogroup" aria-label="Cómo paga esta persona">
          @foreach (['efectivo' => 'Efectivo', 'tarjeta' => 'Tarjeta', 'transferencia' => 'Transfer.'] as $valor => $texto)<button type="button" class="ms-op" role="radio" x-bind:aria-checked="con === '{{ $valor }}' ? 'true' : 'false'" x-on:click="conForma('{{ $valor }}')">{{ $texto }}</button>@endforeach
        </div>
        <button type="button" class="ms-monto" x-on:click="campo = 'cuota'" x-bind:aria-pressed="campo === 'cuota' ? 'true' : 'false'"><span class="ms-gris">Le toca pagar</span><b class="ms-num" x-text="cuota === '' ? toca.toFixed(2) : cuota"></b></button>
      </div>
      <div x-cloak x-show="pideAprobacion"><div style="display:grid;grid-auto-flow:column;grid-auto-columns:minmax(0,1fr);gap:.5rem">
        <button type="button" class="ms-monto" x-cloak x-show="forma === 'mixto'" x-on:click="campo = 'tarjeta'" x-bind:aria-pressed="campo === 'tarjeta' ? 'true' : 'false'"><span class="ms-gris">En tarjeta</span><b class="ms-num" x-text="tarjeta || '0'"></b></button>
        <button type="button" class="ms-monto" x-cloak x-show="pideAprobacion" x-on:click="campo = 'aprobacion'" x-bind:aria-pressed="campo === 'aprobacion' ? 'true' : 'false'"><span class="ms-gris"><span x-text="forma === 'mixto' ? 'Aprobación' : 'Aprobación del voucher'"></span></span><b class="ms-num" x-bind:style="aprobacion ? '' : 'font-size:.95rem;font-weight:400;color:var(--gris)'" x-text="aprobacion || 'Opcional'"></b></button>
      </div></div>
      <button type="button" class="ms-monto" x-show="conMonto && (forma !== 'varios' || con === 'efectivo')" x-on:click="campo = 'efectivo'" x-bind:aria-pressed="campo === 'efectivo' ? 'true' : 'false'"><span class="ms-gris">Efectivo recibido</span><b class="ms-num" x-text="efectivo || (forma === 'varios' ? 'Exacto' : '0')">0</b></button>
      <div class="ms-fila" x-cloak x-show="forma === 'varios' && falta > 0 && (cambio !== 0 || toca > falta)" aria-live="polite"><span class="ms-gris" x-text="toca > falta ? 'Pasa de lo que falta' : (cambio < 0 ? 'Le falta' : 'Devuelta')"></span><b class="ms-num" x-bind:style="cambio < 0 || toca > falta ? 'color:#B42318' : 'color:var(--verde)'" x-text="dinero(Math.abs(toca > falta ? toca - falta : cambio))"></b></div>
      <div class="ms-fila" x-show="conMonto && forma !== 'varios'" style="min-height:1.8rem" aria-live="polite">
        <span class="ms-gris" x-text="dif < 0 ? 'Falta' : 'Devuelta'">Falta</span>
        <b class="ms-num" style="font-size:1.2rem" x-bind:style="dif < 0 ? 'color:#B42318' : 'color:var(--verde)'" x-text="dinero(Math.abs(dif))"></b>
      </div>
      <div class="ms-teclas" x-show="conMonto || pideAprobacion">
        @foreach (['7', '8', '9', 500, '4', '5', '6', 1000, '1', '2', '3', 2000, '.', '0', 'borrar', 'exacto'] as $t)
          @if (is_int($t))<button type="button" class="ms-bill" x-bind:disabled="campo === 'aprobacion'" x-on:click="poner({{ $t }})">{{ number_format($t) }}</button>
          @elseif ($t === 'exacto')<button type="button" class="ms-bill" x-bind:disabled="campo === 'aprobacion'" x-on:click="exacto()">Exacto</button>
          @elseif ($t === 'borrar')<button type="button" x-on:click="tecla('borrar')" aria-label="Borrar"><x-filament::icon icon="heroicon-o-backspace" style="width:24px;height:24px;margin:auto" /></button>
          @else<button type="button" x-on:click="tecla('{{ $t }}')">{{ $t }}</button>@endif
        @endforeach
      </div>
      <p class="ms-vacio" x-cloak x-show="! conMonto && ! pideAprobacion" style="flex:1;align-content:center" x-text="forma === 'varios' ? 'Ya pagaron todos. Dale a Cobrar para sacar la factura.' : 'Se cobra el total completo.'"></p>
      <button type="button" class="ms-btn ms-btn-p" style="min-height:50px;font-size:1.05rem;flex-shrink:0" x-bind:disabled="enviando || ! (forma === 'varios' && falta > 0 ? pagoListo : listo)" x-on:click="seguir()" x-text="enviando ? 'Cobrando...' : (forma === 'varios' && falta > 0 ? 'Agregar pago' : 'Cobrar')">Cobrar</button>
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
