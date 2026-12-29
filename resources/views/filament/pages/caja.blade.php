<x-filament-panels::page>
  <div
    class="pos-screen"
    x-data="{ modalCobro: false }"
    x-on:abrir-ticket.window="modalCobro = false; window.open($event.detail.url, '_blank')"
    x-on:producto-escaneado.window="$nextTick(() => $refs.buscadorProducto?.focus())"
    x-on:keydown.escape.window="modalCobro = false"
  >
    @if ($this->arqueoAbierto() === null)
      {{-- Sin caja abierta: se bloquea la pantalla de venta hasta abrirla --}}
      <div class="card pos-apertura-caja" style="max-width:460px;margin:3rem auto;text-align:center" x-data="{ fondoInicial: '' }">
        <h3 class="card-title" style="font-size:1.4rem;font-weight:800">Abrir caja</h3>
        <p class="pos-muted">Debes abrir la caja con un fondo inicial antes de poder cobrar.</p>
        <input type="number" min="0" step="0.01" placeholder="0.00" class="form-input" aria-label="Fondo inicial"
          style="margin-top:1rem;width:100%;height:3.25rem;font-size:1.6rem;text-align:right;font-weight:600"
          x-model="fondoInicial" x-init="$el.focus()" x-on:keydown.enter="$wire.abrirCaja(fondoInicial || '0')" />
        <button type="button" class="btn btn-primary" style="margin-top:.75rem;width:100%;height:3rem;font-size:1.05rem;justify-content:center"
          x-on:click="$wire.abrirCaja(fondoInicial || '0')">
          Abrir caja <kbd style="margin-left:.4rem;font-size:.7rem;opacity:.8">Enter</kbd>
        </button>
      </div>
    @else
      {{-- Arriba y pequeño: pedidos en espera, cotización y efectivo (cada uno abre su menú) --}}
      <div class="caja-barra" x-data="{ menu: null }" x-on:keydown.escape.window="menu = null">
        @if ($pedidoId || $cotizacionId)
          <span class="caja-cargado">
            <span class="badge badge-success">{{ $pedidoId ? 'Cobrando pedido' : 'Cobrando cotización' }}</span>
            <strong>{{ $pedidoId ? $pedidoEtiqueta : $cotizacionEtiqueta }}</strong>
            <button type="button" class="caja-mini" wire:click="{{ $pedidoId ? 'soltarPedido' : 'limpiarCarrito' }}">Soltar</button>
          </span>
        @endif
        <span style="flex:1"></span>
        @if ($this->puedeCobrarPedidos())
          @php $pedidos = $this->pedidosPendientes(); @endphp
          <span class="caja-menu" wire:poll.15s>
            <button type="button" class="caja-mini" title="Pedidos en espera" x-on:click="menu = menu === 'p' ? null : 'p'; $nextTick(() => $refs.bPed?.focus())">
              <x-filament::icon icon="heroicon-o-clipboard-document-list" class="caja-ic" /> Pedidos
              @if ($pedidos->isNotEmpty())<span class="caja-cuenta">{{ $pedidos->count() }}</span>@endif
            </button>
            <div class="caja-pop" x-show="menu === 'p'" x-cloak x-on:click.outside="if (menu === 'p') menu = null">
              <input type="text" class="form-input" x-ref="bPed" placeholder="Pedidos en espera: nombre del cliente o número…" wire:model.live.debounce.300ms="busquedaPedido" />
              <ul class="pos-resultados" style="position:static;margin-top:.4rem;box-shadow:none">
                @forelse ($pedidos as $pedido)
                  <li wire:key="pedido-{{ $pedido->id }}">
                    <button type="button" wire:click="cargarPedido({{ $pedido->id }})" x-on:click="menu = null">
                      <span><strong>{{ $pedido->nombre_cliente }}</strong> <span class="pos-muted">{{ $pedido->etiquetaNumero() }}</span>
                        @if ($pedido->cotizacion_id)<span class="badge badge-success">Cotización</span>@endif</span>
                      <span class="pos-muted">{{ $pedido->detalles_count }} art. · RD$ {{ number_format((float) $pedido->total_estimado, 2) }} · {{ $pedido->vendedor?->name }} · {{ $pedido->created_at->diffForHumans() }}</span>
                    </button>
                  </li>
                @empty
                  <li class="pos-vacio">{{ $busquedaPedido !== '' ? 'No hay pedidos pendientes con ese nombre.' : 'No hay pedidos en espera.' }}</li>
                @endforelse
              </ul>
            </div>
          </span>
        @endif
        <span class="caja-menu">
          <button type="button" class="caja-mini" title="Halar una cotización" x-on:click="menu = menu === 'c' ? null : 'c'; $nextTick(() => $refs.bCot?.focus())">
            <x-filament::icon icon="heroicon-o-document-text" class="caja-ic" /> Cotización
          </button>
          <div class="caja-pop" x-show="menu === 'c'" x-cloak x-on:click.outside="if (menu === 'c') menu = null">
            <input type="text" class="form-input" x-ref="bCot" placeholder="Número o nombre del cliente…" wire:model.live.debounce.300ms="busquedaCotizacion" />
            <ul class="pos-resultados" style="position:static;margin-top:.4rem;box-shadow:none">
              @if ($busquedaCotizacion === '')
                <li class="pos-vacio">Escriba el número o el nombre del cliente.</li>
              @else
                @forelse ($this->cotizacionesBuscadas() as $cot)
                  <li wire:key="cot-{{ $cot->id }}">
                    <button type="button" wire:click="cargarCotizacion({{ $cot->id }})" x-on:click="menu = null">
                      <span><strong>{{ $cot->numero }}</strong> <span class="pos-muted">{{ $cot->cliente?->nombre ?? 'Cliente general' }}</span>
                        @if ($cot->vencida())<span class="badge badge-danger">Vencida</span>@endif</span>
                      <span class="pos-muted">RD$ {{ number_format((float) $cot->total, 2) }} · {{ $cot->fecha->format('d/m/Y') }}</span>
                    </button>
                  </li>
                @empty
                  <li class="pos-vacio">No hay cotizaciones abiertas con eso.</li>
                @endforelse
              @endif
            </ul>
          </div>
        </span>
        {{ $this->movimientoCajaAction }}
      </div>
      <style>
        .caja-barra { display: flex; align-items: center; gap: .4rem; margin-bottom: .5rem; flex-wrap: wrap; }
        .caja-cargado { display: inline-flex; align-items: center; gap: .4rem; font-size: .85rem; }
        .caja-mini { display: inline-flex; align-items: center; gap: .35rem; height: 32px; padding: 0 .65rem; border: 1px solid #E5E7EB;
          border-radius: 8px; background: #fff; font-size: .8rem; font-weight: 600; color: #374151; white-space: nowrap; cursor: pointer; }
        .caja-mini:hover { border-color: var(--primary-600); color: var(--primary-700); }
        .caja-ic { width: 16px; height: 16px; }
        .caja-cuenta { display: inline-grid; place-items: center; min-width: 18px; height: 18px; padding: 0 4px; border-radius: 999px; background: var(--primary-600); color: #fff; font-size: .7rem; font-weight: 800; }
        .caja-menu { position: relative; }
        .caja-pop { position: absolute; z-index: 30; top: 38px; right: 0; width: min(440px, 90vw); max-height: 60vh; overflow-y: auto;
          background: #fff; border: 1px solid #E5E7EB; border-radius: 12px; box-shadow: 0 18px 40px rgba(15,23,42,.18); padding: .5rem; }
        .caja-barra .fi-btn { height: 32px; font-size: .8rem; }
      </style>
      <div class="pos-grid">
      <div class="pos-main">
        {{-- Fila superior compacta: buscar cliente + buscar producto, solo sobre el carrito --}}
        <div class="pos-top-row">
          <div class="card pos-buscador-compacto">
            <h3 class="card-title">Cliente</h3>

            @if ($this->clienteSeleccionado())
              <div class="flex items-center justify-between">
                <div>
                  <p class="font-semibold">{{ $this->clienteSeleccionado()->nombre }}</p>
                  @if ($this->clienteSeleccionado()->documento)
                    <p class="pos-muted">{{ $this->clienteSeleccionado()->documento }}</p>
                  @endif
                </div>
                <button type="button" class="btn btn-secondary" wire:click="quitarCliente">Cambiar</button>
              </div>

              @if ($this->mensajeFaltaRncComprador())
                <p class="mt-2 pos-alerta">{{ $this->mensajeFaltaRncComprador() }}</p>
              @endif
            @else
              <div class="space-y-2">
                <div class="flex gap-2">
                  <input
                    type="text"
                    class="form-input"
                    placeholder="Buscar cliente por nombre o documento..."
                    wire:model.live.debounce.300ms="busquedaCliente"
                  />
                  <button type="button" class="btn btn-secondary pos-nowrap" wire:click="seleccionarConsumidorFinal">
                    Consumidor Final
                  </button>
                </div>

                @if ($busquedaCliente !== '')
                  <ul class="pos-resultados">
                    @forelse ($this->clientesSugeridos() as $cliente)
                      <li>
                        <button type="button" wire:click="seleccionarCliente({{ $cliente->id }})">
                          <span>{{ $cliente->nombre }}</span>
                          @if ($cliente->documento)
                            <span class="pos-muted">{{ $cliente->documento }}</span>
                          @endif
                        </button>
                      </li>
                    @empty
                      <li class="pos-vacio">
                        Sin resultados locales.
                        <button type="button" class="btn btn-secondary pos-nowrap" wire:click="buscarClienteEnDgii">
                          Buscar en DGII/JCE
                        </button>
                      </li>
                    @endforelse
                  </ul>
                @endif
              </div>
            @endif

            <div class="mt-2">
              <label class="form-label">
                <input type="checkbox" wire:model.live="creditoFiscal" />
                ¿Con comprobante de crédito fiscal? (para el negocio del cliente)
              </label>
            </div>
          </div>

          <div class="card pos-buscador-compacto">
            <h3 class="card-title">Productos</h3>
            <input
              type="text"
              class="form-input"
              placeholder="Buscar por código, nombre o escanear código de barras..."
              wire:model.live.debounce.300ms="busquedaProducto"
              wire:keydown.enter="escanearOBuscar($event.target.value)"
            />

            @if ($busquedaProducto !== '')
              <ul class="pos-resultados">
                @forelse ($this->resultadosBusqueda() as $fila)
                  <li>
                    @if ($fila['tipo'] === 'pesado')
                      <div class="flex items-center justify-between gap-2 pos-resultado-pesado" x-data="{ peso: '1.000', modo: 'peso', agregar() { this.modo === 'monto' ? $wire.agregarProductoPorMonto({{ $fila['producto_id'] }}, this.peso) : $wire.agregarProductoPorPeso({{ $fila['producto_id'] }}, this.peso) } }">
                        <span>
                          {{ $fila['etiqueta'] }}
                          <span class="pos-muted">({{ $fila['precio_texto'] }})</span>
                        </span>
                        <span class="flex items-center gap-2">
                          <span class="flex gap-1">
                            @foreach (['0.25' => '¼', '0.5' => '½', '1' => '1'] as $v => $t)
                              <button type="button" class="btn btn-secondary" x-on:click="$wire.agregarProductoPorPeso({{ $fila['producto_id'] }}, '{{ $v }}')" title="{{ $t }} {{ $fila['unidad'] }}">{{ $t }}</button>
                            @endforeach
                          </span>
                          <select class="form-input" style="width:auto" x-model="modo" title="Peso o monto en pesos">
                            <option value="peso">{{ $fila['unidad'] }}</option>
                            <option value="monto">RD$</option>
                          </select>
                          <input type="number" min="0.001" step="0.001" class="form-input pos-input-sm" x-model="peso" x-on:keydown.enter.stop="agregar()" />
                          <button
                            type="button"
                            class="btn btn-secondary pos-nowrap"
                            x-on:click="agregar()"
                          >
                            Agregar
                          </button>
                        </span>
                      </div>
                    @else
                      <button
                        type="button"
                        wire:click="{{ $fila['presentacion_id'] ? 'agregarPresentacion('.$fila['presentacion_id'].')' : 'agregarProducto('.$fila['producto_id'].')' }}"
                      >
                        <span>{{ $fila['etiqueta'] }}</span>
                        <span class="flex items-center gap-2 pos-muted">
                          {{ $fila['precio_texto'] }}
                          @if ($fila['controla_stock'])
                            <span class="badge {{ $fila['stock'] > 0 ? 'badge-success' : 'badge-danger' }}">
                              stock {{ number_format($fila['stock'], 2) }}
                            </span>
                          @endif
                        </span>
                      </button>
                    @endif
                  </li>
                @empty
                  <li class="pos-vacio">Sin resultados.</li>
                @endforelse
              </ul>
            @endif
          </div>
        </div>

        {{-- Carrito --}}
        <div class="card">
          @if (empty($carrito))
            <div class="pos-carrito-vacio">
              <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/>
                <path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>
              </svg>
              <p>Escanea un código de barras o busca productos arriba para comenzar.</p>
            </div>
          @else
            <h3 class="card-title">Carrito ({{ count($carrito) }})</h3>
            <div class="overflow-x-auto">
              <table class="table">
                <thead>
                  <tr>
                    <th>Descripción</th>
                    <th class="pos-num">Cant.</th>
                    <th class="pos-num">Precio</th>
                    <th class="pos-num">Subtotal</th>
                    <th></th>
                  </tr>
                </thead>
                <tbody>
                  @foreach ($carrito as $indice => $linea)
                    <tr wire:key="linea-{{ $indice }}">
                      <td>
                        {{ $linea['codigo'] }} — {{ $linea['nombre'] }}
                        @if ($this->lineaConStockInsuficiente($linea))
                          <div class="mt-1">
                            <span class="badge badge-danger">
                              Stock insuficiente (disponible {{ number_format((float) $this->stockDeLinea($linea), 2) }})
                            </span>
                          </div>
                        @endif
                      </td>
                      <td class="pos-num">
                        <input
                          type="number"
                          min="0"
                          step="1"
                          class="form-input"
                          wire:model.live="carrito.{{ $indice }}.cantidad"
                        />
                      </td>
                      <td class="pos-num">RD$ {{ number_format((float) $linea['precio_unitario'], 2) }}</td>
                      <td class="pos-num">RD$ {{ number_format((float) $this->subtotalLinea($linea), 2) }}</td>
                      <td>
                        <button type="button" class="btn btn-danger" wire:click="quitarLinea({{ $indice }})">
                          Quitar
                        </button>
                      </td>
                    </tr>
                  @endforeach
                </tbody>
              </table>
            </div>
          @endif
        </div>
      </div>

      <div class="pos-side">
        @include('filament.pages.partials.delivery-pos', ['clase' => 'card'])

        {{-- Totales --}}
        <div class="card pos-totales">
          <h3 class="card-title">Totales</h3>

          <div class="mb-2">
            <label class="form-label">Descuento global</label>
            <select class="form-select" wire:model.live="descuentoId">
              <option value="">Sin descuento</option>
              @foreach ($this->descuentosDisponibles() as $descuento)
                <option value="{{ $descuento->id }}">{{ $descuento->nombre }} ({{ number_format((float) $descuento->porcentaje, 2) }}%)</option>
              @endforeach
            </select>
            {{-- Solo descuentos de la tabla maestra y con PIN de supervisor (ver PuntoDeVenta). --}}
            @if (filled($descuentoId))
              @if ($this->descuentoAutorizado())
                <p class="pos-muted mt-1">Autorizado por <strong>{{ $descuentoAutorizadoNombre }}</strong></p>
              @else
                <div class="flex gap-2 mt-1" x-data="{ pin: '' }">
                  <input type="password" inputmode="numeric" maxlength="8" class="form-input" placeholder="PIN del supervisor" x-model="pin" autocomplete="off"
                    x-on:keydown.enter.prevent="$wire.autorizarDescuento(pin); pin = ''" />
                  <button type="button" class="btn btn-primary" x-on:click="$wire.autorizarDescuento(pin); pin = ''">Autorizar</button>
                </div>
                <p class="pos-alerta mt-1" style="font-size:.8rem">El descuento no se aplica hasta que un supervisor lo autorice.</p>
              @endif
            @endif
          </div>

          <dl>
            <div>
              <dt>Subtotal</dt>
              <dd>RD$ {{ number_format((float) $totales['subtotal'], 2) }}</dd>
            </div>
            @if ((float) $totales['itbis_18'] > 0)
            <div>
              <dt>ITBIS 18%</dt>
              <dd>RD$ {{ number_format((float) $totales['itbis_18'], 2) }}</dd>
            </div>
            @endif
            @if ((float) $totales['itbis_16'] > 0)
            <div>
              <dt>ITBIS 16%</dt>
              <dd>RD$ {{ number_format((float) $totales['itbis_16'], 2) }}</dd>
            </div>
            @endif
            <div>
              <dt>Descuento</dt>
              <dd>-RD$ {{ number_format((float) $totales['descuento'], 2) }}</dd>
            </div>
          </dl>

          <div class="pos-total-final">
            <span class="pos-total-label">Total</span>
            <span class="pos-total-valor">RD$ {{ number_format((float) $totales['total'], 2) }}</span>
          </div>

          @if ($this->hayLineasConStockInsuficiente())
            <p class="mt-2 pos-alerta">
              Hay líneas con stock insuficiente; corrígelas para poder cobrar.
            </p>
          @endif

          <button
            type="button"
            class="btn btn-cobrar-caja mt-2"
            x-on:click="modalCobro = true"
            @disabled(empty($carrito) || $this->hayLineasConStockInsuficiente())
          >
            Cobrar — RD$ {{ number_format((float) ($totales['total'] ?? 0), 2) }}
          </button>
        </div>
      </div>
      </div>

      {{-- ============ MODAL DE COBRO ============ --}}
      <div
        class="pos-modal-overlay"
        x-show="modalCobro"
        x-cloak
        x-transition:enter="pos-modal-enter"
        x-transition:enter-start="pos-modal-enter-start"
        x-transition:enter-end="pos-modal-enter-end"
        x-transition:leave="pos-modal-leave"
        x-transition:leave-start="pos-modal-leave-start"
        x-transition:leave-end="pos-modal-leave-end"
        x-on:click.self="modalCobro = false"
      >
        <div class="pos-modal" x-on:click.stop>
          <div class="pos-modal-header">
            <h3>Cobrar</h3>
            <button type="button" class="pos-modal-close" x-on:click="modalCobro = false">&times;</button>
          </div>

          <div class="pos-modal-body">
            {{-- Resumen del total --}}
            <div class="pos-modal-total">
              <span>Total a cobrar</span>
              <span class="pos-total-valor">RD$ {{ number_format((float) $totales['total'], 2) }}</span>
            </div>

            {{-- Forma de pago --}}
            <div class="mt-2">
              <label class="form-label">Forma de pago</label>
              <select class="form-select" wire:model.live="formaPago">
                @foreach ($this->formasPago() as $valor => $etiqueta)
                  <option value="{{ $valor }}">{{ $etiqueta }}</option>
                @endforeach
              </select>
            </div>

            @if ($formaPago === \App\Enums\FormaPago::EFECTIVO->value)
              <div class="mt-2">
                <label class="form-label">Monto recibido (efectivo)</label>
                <input type="number" step="0.01" min="0" max="99999999.99" class="form-input" wire:model.live.debounce.400ms="montoEfectivo"
                  placeholder="{{ $totales['total'] ?? '0.00' }}" />
              </div>
              @if (bccomp($this->vueltoCalculado(), '0.00', 2) > 0)
                <div class="pos-modal-vuelto">
                  Vuelto: RD$ {{ number_format((float) $this->vueltoCalculado(), 2) }}
                </div>
              @endif
            @endif

            @if ($formaPago === \App\Enums\FormaPago::MIXTO->value)
              <div class="mt-2" style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <div>
                  <label class="form-label">Efectivo</label>
                  <input type="number" step="0.01" min="0" max="99999999.99" class="form-input" wire:model.live.debounce.400ms="montoEfectivo" />
                </div>
                <div>
                  <label class="form-label">Tarjeta</label>
                  <input type="number" step="0.01" min="0" max="99999999.99" class="form-input" wire:model.live.debounce.400ms="montoTarjeta" />
                </div>
              </div>
              @if (bccomp($this->vueltoCalculado(), '0.00', 2) > 0)
                <div class="pos-modal-vuelto">
                  Vuelto: RD$ {{ number_format((float) $this->vueltoCalculado(), 2) }}
                </div>
              @endif
            @endif

            @if (! $ventaACredito && in_array($formaPago, [\App\Enums\FormaPago::TARJETA->value, \App\Enums\FormaPago::MIXTO->value], true))
              <div class="mt-2">
                <label class="form-label">Número de aprobación (opcional)</label>
                <input type="text" maxlength="12" autocomplete="off" class="form-input" wire:model.blur="aprobacionTarjeta" placeholder="El que sale en el voucher" />
              </div>
            @endif

            <div class="mt-2">
              <label class="form-label">
                <input type="checkbox" wire:model.live="ventaACredito" />
                Vender a crédito (fiar al cliente)
              </label>
            </div>

            @if ($ventaACredito)
              <div class="mt-2">
                <label class="form-label">Fecha límite de pago</label>
                <input type="date" class="form-input" wire:model.live="fechaLimitePago" />
                <p style="color:var(--text-muted);font-size:0.8125rem;margin-top:0.25rem;">Si la dejas vacía, se usan 30 días desde hoy.</p>
              </div>
            @endif
          </div>

          <div class="pos-modal-footer">
            <button
              type="button"
              class="btn btn-secondary"
              x-on:click="modalCobro = false"
            >
              Cancelar
            </button>
            <button
              type="button"
              class="btn btn-cobrar-caja"
              wire:click="cobrar"
              @disabled(! $this->puedeCobrar())
            >
              Confirmar cobro — RD$ {{ number_format((float) ($totales['total'] ?? 0), 2) }}
            </button>
          </div>
        </div>
      </div>
    @endif
  </div>
</x-filament-panels::page>
