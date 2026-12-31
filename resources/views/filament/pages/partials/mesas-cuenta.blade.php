{{-- Cuenta de la mesa u orden: cajón sobre el plano ($cajon) o columna fija junto al menú. --}}
<aside class="ms-panel {{ $cajon ? 'ms-cajon' : '' }}" aria-label="Cuenta" x-data="{ anulando: false }" wire:key="cuenta-{{ $cajon ? 'cajon' : 'menu' }}">
  <div class="ms-cab">
    <div class="ms-fila">
      <h2>{{ $comanda ? $comanda->titulo() : 'Mesa '.$libre->nombre }}</h2>
      @if ($cajon)
        <button type="button" class="ms-btn ms-ico" style="border:0" wire:click="cerrarCuenta" aria-label="Cerrar"><x-filament::icon icon="heroicon-o-x-mark" /></button>
      @else
        <button type="button" class="ms-btn ms-ver" style="margin:0;min-height:38px" x-on:click="viendo = false">Seguir agregando</button>
      @endif
    </div>
    @if ($comanda)
      <div class="ms-gris">{{ $comanda->etiquetaNumero() }}, atiende {{ $comanda->mesero?->name }}@if ($comanda->tipo === \App\Enums\TipoComanda::MESA), {{ $comanda->comensales }} {{ $comanda->comensales === 1 ? 'persona' : 'personas' }}@endif</div>
      @if ($comanda->direccion)<div class="ms-gris">{{ $comanda->direccion }}@if ($comanda->telefono), {{ $comanda->telefono }}@endif</div>@endif
    @else
      <div class="ms-gris">Libre, {{ $libre->capacidad }} puestos</div>
    @endif
  </div>

  @if ($comanda)
    @php
      $vivas = $comanda->detalles->whereNull('anulado_en');
      $nuevas = $vivas->whereNull('envio');
      $enviadas = $comanda->detalles->whereNotNull('envio')->sortBy([['cuenta', 'asc'], ['id', 'asc']]);
      $partes = $comanda->dividida() ? $this->totalesPorCuenta($comanda) : [];
    @endphp
    <div class="ms-lineas">
      @if ($comanda->detalles->isEmpty())<p class="ms-vacio">Todavía no hay artículos.</p>@endif
      @if ($nuevas->isNotEmpty())
        <div class="ms-sec">Sin enviar</div>
        @foreach ($nuevas as $d)
          <div class="ms-linea" wire:key="d-{{ $d->id }}">
            <div class="ms-fila"><span>{{ $d->descripcion }}</span><span class="ms-num">{{ number_format((float) $d->importe(), 2) }}</span></div>
            @include('filament.pages.partials.mesas-detalle')
            @if ($toma)
              <div class="ms-fila" style="margin-top:.45rem">
                <span class="ms-cant"><button type="button" wire:click="sumar({{ $d->id }}, -1)" aria-label="Quitar uno">&minus;</button><span>{{ $d->cantidadTexto() }}</span><button type="button" wire:click="sumar({{ $d->id }}, 1)" aria-label="Agregar uno">+</button></span>
                <input type="text" class="ms-campo" maxlength="150" value="{{ $d->nota }}" placeholder="Nota para cocina" aria-label="Nota para cocina" wire:change="anotar({{ $d->id }}, $event.target.value)">
              </div>
            @endif
          </div>
        @endforeach
      @endif
      @if ($enviadas->isNotEmpty())
        @if ($nuevas->isNotEmpty())<div class="ms-sec">En cocina</div>@endif
        @foreach ($enviadas as $d)
          <div class="ms-linea" wire:key="d-{{ $d->id }}">
            <div class="ms-fila {{ $d->anulado() ? 'ms-anulada' : '' }}"><span>{{ $d->cantidadTexto() }} x {{ $d->descripcion }}</span><span class="ms-num">{{ number_format((float) $d->importe(), 2) }}</span></div>
            @include('filament.pages.partials.mesas-detalle')
            @if ($partes && ! $d->anulado())<div class="ms-parte">Cuenta {{ $d->cuenta }}</div>@endif
            @if ($d->anulado() || $d->nota)<div class="ms-gris" style="font-size:.82rem">{{ $d->anulado() ? 'Anulado: '.$d->motivo_anulacion : $d->nota }}</div>@endif
            @if ($cajon && ! $d->anulado() && $this->puede('comandas.anular'))
              <button type="button" class="ms-btn" style="min-height:34px;margin-top:.4rem;color:#B42318" x-cloak x-show="anulando" wire:click="mountAction('anularLinea', { linea: {{ $d->id }} })">Anular este artículo</button>
            @endif
          </div>
        @endforeach
      @endif
    </div>

    <div class="ms-pie">
      @foreach ($this->ofertasDe($comanda) as $nombreOferta => $montoOferta)
        <div class="ms-fila" wire:key="oferta-{{ $loop->index }}"><span style="color:var(--verde);font-weight:600">{{ $nombreOferta }}</span><span class="ms-num" style="color:var(--verde);font-weight:600">-{{ $dinero($montoOferta) }}</span></div>
      @endforeach
      <div class="ms-fila"><span class="ms-gris">Total</span><span class="ms-total ms-num">{{ $dinero($comanda->total) }}</span></div>
      @if ($toma && $nuevas->isNotEmpty())
        <button type="button" class="ms-btn ms-btn-p" wire:click="enviar" wire:loading.attr="disabled" wire:target="enviar">Enviar comanda</button>
      @endif
      @if ($cajon)
        @if ($partes)
          <div class="ms-partes">
            @foreach ($partes as $n => $total)
              <div class="ms-fila" wire:key="parte-{{ $n }}">
                <span>Cuenta {{ $n }}</span><b class="ms-num" style="margin-left:auto">{{ $dinero($total) }}</b>
                <span style="display:flex;gap:.4rem">
                  @if ($toma && $nuevas->isEmpty())<button type="button" class="ms-btn" wire:click="imprimirCuenta({{ $n }})" aria-label="Imprimir cuenta {{ $n }}">Imprimir</button>@endif
                  @if ($this->puedeCobrar())<button type="button" class="ms-btn ms-btn-p" wire:click="abrirCobro({{ $n }})" aria-label="Cobrar cuenta {{ $n }}">Cobrar</button>@endif
                </span>
              </div>
            @endforeach
          </div>
        @endif
        @php $cobra = ! ($partes && $this->puedeCobrar()) && $vivas->isNotEmpty() && $this->puede('comandas.cobrar'); @endphp
        <div class="{{ $toma && $cobra ? 'ms-dos' : '' }}">
          @if ($toma)<button type="button" class="ms-btn" wire:click="verMenu">Agregar artículos</button>@endif
          @if ($cobra && $this->puedeCobrar())<button type="button" class="ms-btn ms-btn-p" wire:click="abrirCobro">Cobrar</button>@elseif ($cobra)<button type="button" class="ms-btn ms-btn-p" wire:click="verCaja">Abrir caja</button>@endif
        </div>
        @php $divide = $this->puede('comandas.dividir'); @endphp
        @if ($toma || $divide)
          <div class="ms-enlaces">
            @if ($toma && ! $partes && $vivas->isNotEmpty() && $nuevas->isEmpty())<button type="button" class="ms-enlace" wire:click="imprimirCuenta">Imprimir cuenta</button>@endif
            @if ($divide && $partes)<button type="button" class="ms-enlace" wire:click="quitarDivision">Quitar división</button>
            @elseif ($divide && $vivas->isNotEmpty() && $nuevas->isEmpty() && $comanda->tipo !== \App\Enums\TipoComanda::DELIVERY)<button type="button" class="ms-enlace" wire:click="abrirDivision">Dividir cuenta</button>@endif
            @if ($toma)
            @if ($comanda->ultimo_envio > 0)<button type="button" class="ms-enlace" wire:click="reimprimir">Reimprimir comanda</button>@endif
            @if ($comanda->tipo === \App\Enums\TipoComanda::MESA)<button type="button" class="ms-enlace" wire:click="mountAction('unir')">Unir mesa</button>@endif
            @if ($comanda->mesasUnidas->isNotEmpty())<button type="button" class="ms-enlace" wire:click="mountAction('separar')">Separar mesa</button>@endif
            @if ($comanda->tipo === \App\Enums\TipoComanda::MESA)<button type="button" class="ms-enlace" wire:click="mountAction('mover')">Mover de mesa</button>@endif
            @if ($enviadas->whereNull('anulado_en')->isNotEmpty() && $this->puede('comandas.anular'))<button type="button" class="ms-enlace" x-on:click="anulando = ! anulando" x-text="anulando ? 'Terminar de anular' : 'Anular artículo'">Anular artículo</button>@endif
            @if ($comanda->ultimo_envio === 0 || $this->puede('comandas.anular'))<button type="button" class="ms-enlace" wire:click="mountAction('cancelar')">Cancelar cuenta</button>@endif
            @endif
          </div>
        @endif
      @endif
    </div>
  @elseif ($toma)
    <div class="ms-pie" style="border:0" x-data="{ n: 2 }">
      <div class="ms-fila">
        <span>Personas</span>
        <span class="ms-cant"><button type="button" x-on:click="n = Math.max(1, n - 1)" aria-label="Menos">&minus;</button><span x-text="n">2</span><button type="button" x-on:click="n = Math.min(99, n + 1)" aria-label="Más">+</button></span>
      </div>
      <button type="button" class="ms-btn ms-btn-p" x-on:click="$wire.abrirMesa(n)">Abrir mesa y tomar orden</button>
    </div>
  @endif
</aside>
