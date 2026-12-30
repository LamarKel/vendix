{{-- Caja del turno sin salir de Mesas: abrir con el fondo, mover efectivo y cerrar. Primero cuenta y después ve lo que debe haber, para contar otra vez si no cuadra. --}}
@php $abierta = $this->arqueoAbierto(); $sinCobrar = $abierta ? $this->cuentasAbiertas() : 0;
  $registradoras = $abierta ? collect() : $this->cajasRegistradoras(); $libres = $registradoras->filter(fn ($c) => $c->arqueos->isEmpty()); @endphp
<div class="ms-elige" role="dialog" aria-modal="true" aria-label="Caja" wire:key="caja-{{ $abierta?->id ?? 'cerrada' }}"
  x-data="cajaMesa({ abierta: @js($abierta !== null), billetes: @js(\App\Services\ArqueoCajaService::DENOMINACIONES), elegir: @js($registradoras->count() > 1), registradora: @js($libres->count() === 1 ? $libres->first()->id : null) })"
  x-on:keydown.window="teclado($event)" x-on:keydown.escape.window="if (! document.querySelector('.fi-modal-open')) $wire.set('viendoCaja', false)">
  @if ($abierta)
    <div class="ms-hoja" style="width:min(400px,100%)" x-show="vista === 'menu'">
      <div class="ms-cab ms-fila">
        <h2 style="font-family:Manrope,Inter,sans-serif;font-size:1.15rem;font-weight:700">{{ $abierta->caja?->nombre ?? 'Caja' }}</h2>
        <button type="button" class="ms-btn ms-ico" style="border:0" wire:click="$set('viendoCaja', false)" aria-label="Cerrar ventana"><x-filament::icon icon="heroicon-o-x-mark" /></button>
      </div>
      <div style="display:grid;gap:.6rem;padding:1rem">
        <p class="ms-gris">Abierta {{ $abierta->abierto_en->format('d/m/Y h:i A') }} con {{ 'RD$ '.number_format((float) $abierta->fondo_inicial, 2) }} de fondo.</p>
        @if ($this->puede('caja.movimientos'))<button type="button" class="ms-op" wire:click="mountAction('movimientoCaja')">Entrada o salida de efectivo</button>@endif
        @php $gaveta = $this->tieneGaveta(); @endphp
        @if ($gaveta)
          <button type="button" class="ms-op" wire:click="abrirGaveta" wire:loading.attr="disabled" wire:target="abrirGaveta">Abrir gaveta</button>
          <p class="ms-gris">Queda anotado cada vez que se abre sin cobrar.</p>
        @endif
        <button type="button" class="ms-op" x-on:click="vista = 'cerrar'; @if ($gaveta) $wire.abrirGaveta() @endif">Cerrar caja</button>
      </div>
    </div>
  @endif
  @if ($abierta && $revision)
    <div class="ms-hoja" style="width:min(460px,100%)" x-cloak x-show="vista === 'revisar'">
      <div class="ms-cab"><h2 style="font-family:Manrope,Inter,sans-serif;font-size:1.15rem;font-weight:700">Revisa antes de cerrar</h2></div>
      <div style="padding:1rem;overflow-y:auto">@include('filament.arqueo.revision', ['r' => $revision])</div>
      <div class="ms-pie ms-dos">
        <button type="button" class="ms-btn" style="min-height:46px" x-on:click="vista = 'cerrar'">Volver a contar</button>
        <button type="button" class="ms-btn ms-btn-p" style="min-height:46px" x-bind:disabled="enviando" x-on:click="guardar()">Cerrar caja</button>
      </div>
    </div>
  @endif
  <div class="ms-cobro" x-cloak x-show="vista === 'abrir' || vista === 'cerrar'">
    <div>
      <div class="ms-fila">
        <h2 style="font-family:Manrope,Inter,sans-serif;font-size:1.15rem;font-weight:700">{{ $abierta ? 'Cerrar caja' : 'Abrir caja' }}</h2>
        <button type="button" class="ms-btn ms-ico" style="border:0" wire:click="$set('viendoCaja', false)" aria-label="Cerrar ventana"><x-filament::icon icon="heroicon-o-x-mark" /></button>
      </div>
      @if ($abierta)
        @if ($sinCobrar > 0)<p style="color:var(--ambar);font-weight:600">{{ $sinCobrar === 1 ? 'Queda 1 cuenta sin cobrar.' : "Quedan {$sinCobrar} cuentas sin cobrar." }}</p>@endif
        <div class="ms-formas" role="radiogroup" aria-label="Forma de contar">
          <button type="button" class="ms-op" role="radio" x-bind:aria-checked="porBillete ? 'true' : 'false'" x-on:click="porBillete = true">Por billetes</button>
          <button type="button" class="ms-op" role="radio" x-bind:aria-checked="porBillete ? 'false' : 'true'" x-on:click="porBillete = false">Solo el total</button>
        </div>
        <div class="ms-billetes" x-show="porBillete">
          @foreach (\App\Services\ArqueoCajaService::DENOMINACIONES as $b)
            <button type="button" class="ms-op" role="radio" x-bind:aria-checked="billete === {{ $b }} ? 'true' : 'false'" x-on:click="billete = {{ $b }}"><span class="ms-num">{{ number_format($b) }}</span><b class="ms-num" x-text="cuenta[{{ $b }}] || '0'">0</b></button>
          @endforeach
        </div>
        <p class="ms-gris" x-show="! porBillete">Cuenta todo el efectivo de la gaveta y escribe el total.</p>
      @else
        @if ($registradoras->count() > 1)
          <div class="ms-ops" role="radiogroup" aria-label="Caja registradora" style="margin:0">
            @foreach ($registradoras as $r)
              @php $turno = $r->arqueos->first(); @endphp
              <button type="button" class="ms-op" role="radio" @disabled($turno) @if ($turno) style="opacity:.6" @endif x-bind:aria-checked="registradora === {{ $r->id }} ? 'true' : 'false'" x-on:click="registradora = {{ $r->id }}"><span>{{ $r->nombre }}</span>@if ($turno)<span class="ms-gris">La tiene {{ $turno->user?->name }}</span>@endif</button>
            @endforeach
          </div>
        @elseif ($r = $registradoras->first())
          <p style="font-weight:600">{{ $r->nombre }}</p>
          @if ($turno = $r->arqueos->first())<p style="color:var(--ambar);font-weight:600">La tiene abierta {{ $turno->user?->name }}. Tiene que cerrarla primero.</p>@endif
        @endif
        <p class="ms-gris">Escribe el efectivo con el que empiezas el turno. Si empiezas sin dinero, déjalo en 0.</p>
      @endif
    </div>
    <div>
      <div class="ms-monto" aria-live="polite"><span class="ms-gris">{{ $abierta ? 'Total contado' : 'Fondo inicial' }}</span><b class="ms-num" x-text="{{ $abierta ? 'dinero(contado)' : 'dinero(fondo)' }}">RD$ 0.00</b></div>
      @if ($abierta)
        <div class="ms-fila" x-show="porBillete"><span class="ms-gris">Cantidad de <span x-text="billete.toLocaleString('en-US')"></span></span><button type="button" class="ms-btn" x-on:click="siguiente()">Siguiente</button></div>
      @endif
      <div class="ms-teclas ms-tres">
        @foreach (['7', '8', '9', '4', '5', '6', '1', '2', '3', '.', '0', 'borrar'] as $t)
          @if ($t === 'borrar')<button type="button" x-on:click="tecla('borrar')" aria-label="Borrar"><x-filament::icon icon="heroicon-o-backspace" style="width:24px;height:24px;margin:auto" /></button>
          @else<button type="button" x-on:click="tecla('{{ $t }}')">{{ $t }}</button>@endif
        @endforeach
      </div>
      <button type="button" class="ms-btn ms-btn-p" style="min-height:50px;font-size:1.05rem;flex-shrink:0" x-bind:disabled="! listo || enviando" x-on:click="guardar()">{{ $abierta ? 'Revisar' : 'Abrir caja' }}</button>
    </div>
  </div>
</div>
