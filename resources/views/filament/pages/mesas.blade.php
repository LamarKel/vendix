@php
  use App\Enums\EstadoComanda;
  use App\Enums\TipoComanda;
  $comanda = $this->comanda();
  $libre = $comanda ? null : $this->mesaLibre();
  $areas = $this->areas();
  $enOrdenes = $zona === \App\Filament\Pages\Mesas::ZONA_ORDENES;
  $area = $this->area();
  $mesas = $enOrdenes ? collect() : app(\App\Services\PlanoService::class)->colocar($this->mesas()->all());
  $ordenes = $this->ordenes();
  $toma = $this->puede('comandas.tomar');
  $administra = $this->puede('mesas.administrar');
  $enMenu = $agregando && $comanda;
  $clase = fn ($c) => $c === null ? 'libre' : ($c->estado === EstadoComanda::POR_COBRAR ? 'cobrar' : 'ocupada');
  $tiempo = function ($c) { $m = (int) $c->created_at->diffInMinutes(now()); return $m < 60 ? $m.' min' : intdiv($m, 60).' h '.($m % 60); };
  $dinero = fn ($v) => 'RD$ '.number_format((float) $v, 2);
  $caja = fn ($p) => '--x:'.(int) $p['x'].';--y:'.(int) $p['y'].';--w:'.(int) $p['ancho'].';--h:'.(int) $p['alto'].';--r:'.(int) $p['giro'].'deg';
  $marca = $this->nombreNegocio();
@endphp
<div class="ms" @if (! $editando) wire:poll.15s.visible @endif
  x-data="{ completa() { document.fullscreenElement ? document.exitFullscreen?.() : document.documentElement.requestFullscreen?.() } }"
  x-on:abrir-ticket.window="window.open($event.detail.url, '_blank')">
  <style>
    .ms { --linea: #DDE1E6; --tinta: #1C2430; --gris: #66707D; --verde: #0B6E51; --ambar: #A85507;
      position: fixed; inset: 0; z-index: 10; display: flex; flex-direction: column; height: 100dvh; background: #EDEFF1; color: var(--tinta);
      font-family: Inter, system-ui, sans-serif; font-size: .9rem; color-scheme: light; -webkit-tap-highlight-color: transparent; }
    .ms button, .ms-salir { cursor: pointer; touch-action: manipulation; }
    .ms :focus-visible { outline: 2px solid var(--verde); outline-offset: 2px; }
    .ms-gris { color: var(--gris); } .ms-num { font-variant-numeric: tabular-nums; white-space: nowrap; }
    .ms-fila { display: flex; justify-content: space-between; align-items: center; gap: .75rem; }

    /* Barra superior */
    .ms-barra { display: flex; align-items: stretch; gap: 1.25rem; padding: 0 1rem; min-height: 54px; background: #fff; border-bottom: 1px solid var(--linea); flex-shrink: 0; overflow-x: auto; }
    .ms-barra > * { flex-shrink: 0; }
    .ms-salir { display: flex; align-items: center; gap: .5rem; font-weight: 600; }
    .ms-salir svg, .ms-ico svg { width: 20px; height: 20px; }
    .ms-tabs { display: flex; gap: 1.25rem; }
    .ms-tab { border-bottom: 2px solid transparent; border-top: 2px solid transparent; color: var(--gris); font-weight: 500; white-space: nowrap; }
    .ms-tab[aria-selected="true"] { color: var(--tinta); border-bottom-color: var(--verde); font-weight: 600; }
    .ms-der { margin-left: auto; display: flex; align-items: center; gap: .6rem; }
    .ms-conteo { display: flex; gap: 1rem; font-size: .82rem; color: var(--gris); margin-right: .4rem; }
    .ms-conteo b { color: var(--tinta); font-weight: 600; }
    .ms-conteo i { display: inline-block; width: 9px; height: 9px; border-radius: 2px; margin-right: .4rem; background: #fff; border: 1.5px solid #8D97A3; }
    .ms-conteo .o { background: var(--verde); border-color: var(--verde); } .ms-conteo .c { background: var(--ambar); border-color: var(--ambar); }
    .ms-btn { min-height: 38px; padding: 0 .9rem; border: 1px solid #C6CCD3; border-radius: 6px; background: #fff; font-weight: 500; white-space: nowrap; }
    .ms-btn:hover { border-color: #8D97A3; } .ms-btn:disabled { opacity: .45; cursor: default; }
    .ms-btn-p { background: var(--verde); border-color: var(--verde); color: #fff; font-weight: 600; } .ms-btn-p:hover { background: #095942; border-color: #095942; }
    .ms-ico { display: grid; place-items: center; width: 38px; padding: 0; }

    /* Plano: 1200 x 700 unidades que se escalan al espacio que haya */
    .ms-lienzo { flex: 1; min-height: 0; min-width: 0; overflow: auto; display: grid; place-items: center; padding: 16px; }
    .ms-plano { container-type: inline-size; position: relative; aspect-ratio: 1200 / 700; width: min(100%, calc((100dvh - 88px) * 1200 / 700)); background: #FAFAF8; border: 1px solid #CBD1D7; }
    .ms-pieza { --u: calc(100cqw / 1200); position: absolute; left: calc(var(--x) * var(--u)); top: calc(var(--y) * var(--u)); width: calc(var(--w) * var(--u)); height: calc(var(--h) * var(--u)); transform: rotate(var(--r)); }
    .ms-mesa { display: block; padding: 0; }
    .ms-tapa { position: absolute; inset: 0; border-radius: calc(8 * var(--u)); background: #fff; border: max(1.5px, calc(1.6 * var(--u))) solid #9AA4AF; display: grid; place-content: center; text-align: center; line-height: 1.2; }
    .ms-redonda .ms-tapa { border-radius: 50%; }
    .ms-tapa > span { transform: rotate(calc(var(--r) * -1)); display: grid; }
    .ms-tapa b { font-family: Manrope, Inter, sans-serif; font-weight: 700; font-size: calc(24 * var(--u)); overflow-wrap: anywhere; }
    .ms-tapa small { font-size: calc(13.5 * var(--u)); font-variant-numeric: tabular-nums; }
    .ms-silla { position: absolute; width: calc(34 * var(--u)); height: calc(11 * var(--u)); border-radius: calc(4 * var(--u)); background: #C3CAD1; }
    .ms-arriba { left: var(--p); top: calc(-16 * var(--u)); transform: translateX(-50%); }
    .ms-abajo { left: var(--p); bottom: calc(-16 * var(--u)); transform: translateX(-50%); }
    .ms-izq { top: var(--p); left: calc(-27.5 * var(--u)); transform: translateY(-50%) rotate(90deg); }
    .ms-der-s { top: var(--p); right: calc(-27.5 * var(--u)); transform: translateY(-50%) rotate(90deg); }
    .ms-giro { left: 50%; top: 50%; transform: translate(-50%, -50%) rotate(var(--p)) translateY(calc((var(--h) / -2 - 10.5) * var(--u))); }
    .ms-ocupada .ms-tapa { background: var(--verde); border-color: var(--verde); color: #fff; } .ms-ocupada .ms-silla { background: #7FA597; }
    .ms-cobrar .ms-tapa { background: var(--ambar); border-color: var(--ambar); color: #fff; } .ms-cobrar .ms-silla { background: #CFA67E; }
    button.ms-mesa:hover .ms-tapa { box-shadow: 0 2px 8px rgba(28, 36, 48, .22); }
    .ms-sel .ms-tapa { outline: max(2px, calc(3 * var(--u))) solid var(--tinta); outline-offset: calc(3 * var(--u)); }
    .ms-elem { display: grid; place-items: center; font-size: calc(14 * var(--u)); color: #57616D; background: #E3E6E9; border: 1px solid #C3C9D0; overflow: hidden; text-align: center; }
    .ms-pared { background: #4A5360; border: 0; } .ms-entrada { background: #FAFAF8; border: 1.5px dashed #9AA4AF; }
    .ms-planta { background: #A9C0A4; border: calc(5 * var(--u)) solid #C5D5C1; border-radius: 50%; } .ms-barra-e, .ms-caja { background: #D3C8B8; border-color: #B9AB96; color: #4D4334; }

    /* Cuenta: solo al tocar una mesa */
    .ms-velo { position: absolute; inset: 0; z-index: 2; background: rgba(28, 36, 48, .28); }
    .ms-panel { width: 400px; max-width: 100%; background: #fff; display: flex; flex-direction: column; min-height: 0; }
    .ms-cajon { position: absolute; top: 0; right: 0; bottom: 0; z-index: 3; box-shadow: -8px 0 28px rgba(28, 36, 48, .18); animation: ms-entra .16s ease-out; }
    @keyframes ms-entra { from { transform: translateX(24px); opacity: 0; } }
    @media (prefers-reduced-motion: reduce) { .ms-cajon { animation: none; } }
    .ms-cab { padding: 1rem 1.1rem .8rem; border-bottom: 1px solid var(--linea); }
    .ms-cab h2 { font-family: Manrope, Inter, sans-serif; font-size: 1.3rem; font-weight: 700; overflow-wrap: anywhere; }
    .ms-lineas { flex: 1; min-height: 80px; overflow-y: auto; padding: .3rem 1.1rem; }
    .ms-linea { padding: .6rem 0; } .ms-linea + .ms-linea { border-top: 1px solid #EEF0F2; }
    .ms-anulada { text-decoration: line-through; color: #98A1AB; }
    .ms-sec { font-size: .78rem; font-weight: 600; color: var(--gris); padding-top: .6rem; }
    .ms-cant { display: inline-flex; align-items: center; border: 1px solid #C6CCD3; border-radius: 6px; }
    .ms-cant button { width: 36px; height: 34px; font-size: 1.05rem; } .ms-cant span { min-width: 1.7rem; text-align: center; font-weight: 600; }
    .ms-campo { width: 100%; min-height: 36px; border: 1px solid #C6CCD3; border-radius: 6px; padding: 0 .6rem; background: #fff; color: var(--tinta); font-size: .88rem; }
    .ms-pie { padding: .9rem 1.1rem 1.1rem; border-top: 1px solid var(--linea); display: grid; gap: .7rem; }
    .ms-total { font-family: Manrope, Inter, sans-serif; font-size: 1.55rem; font-weight: 700; }
    .ms-dos { display: grid; grid-template-columns: 1fr 1fr; gap: .6rem; } .ms-pie .ms-btn { min-height: 46px; width: 100%; }
    .ms-pie .fi-btn { min-height: 46px; width: 100%; border-radius: 6px; background: var(--verde); }
    .ms-enlaces { display: flex; gap: .4rem 1.1rem; flex-wrap: wrap; } .ms-enlace { color: var(--gris); font-weight: 500; font-size: .86rem; } .ms-enlace:hover { color: var(--tinta); text-decoration: underline; }

    /* Menú con fotos */
    .ms-cuerpo { flex: 1; min-height: 0; position: relative; display: flex; }
    .ms-menu { flex: 1; min-width: 0; display: flex; flex-direction: column; border-right: 1px solid var(--linea); }
    .ms-cats { display: flex; gap: 1.1rem; padding: 0 1rem; overflow-x: auto; background: #fff; border-bottom: 1px solid var(--linea); min-height: 46px; flex-shrink: 0; }
    .ms-prods { flex: 1; overflow-y: auto; padding: 1rem; display: grid; grid-template-columns: repeat(auto-fill, minmax(165px, 1fr)); gap: .8rem; align-content: start; grid-auto-rows: max-content; }
    .ms-prod { background: #fff; border: 1px solid var(--linea); border-radius: 8px; overflow: hidden; text-align: left; display: flex; flex-direction: column; }
    .ms-prod:hover { border-color: #8D97A3; } .ms-prod:active { border-color: var(--verde); }
    .ms-foto { aspect-ratio: 4 / 3; width: 100%; object-fit: cover; background: #E6E9EC; display: grid; place-content: center; color: #A3ACB6; } .ms-foto svg { width: 30px; height: 30px; }
    .ms-prod > .ms-dato { padding: .6rem .7rem .7rem; display: grid; gap: .2rem; flex: 1; align-content: space-between; }
    .ms-prod b { font-weight: 600; font-size: .95rem; }
    .ms-ver { display: none; }

    /* Extras del plato tocado */
    .ms-elige { position: absolute; inset: 0; z-index: 4; display: grid; place-items: center; padding: 1rem; background: rgba(28, 36, 48, .45); }
    .ms-hoja { width: min(560px, 100%); max-height: 100%; display: flex; flex-direction: column; background: #fff; border-radius: 10px; overflow: hidden; }
    .ms-grupos { flex: 1; min-height: 0; overflow-y: auto; padding: .4rem 1.1rem 1rem; }
    .ms-ops { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: .5rem; margin-top: .5rem; }
    .ms-op { display: flex; justify-content: space-between; align-items: center; gap: .6rem; min-height: 48px; padding: .4rem .8rem; border: 1px solid #C6CCD3; border-radius: 6px; text-align: left; }
    .ms-op[aria-checked="true"] { border-color: var(--verde); box-shadow: inset 0 0 0 1px var(--verde); background: #EFF6F3; font-weight: 600; }

    /* Cobro */
    .ms-cobro { width: min(880px, 100%); display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.05fr); max-height: 100%; background: #fff; border-radius: 10px; overflow: hidden; }
    .ms-cobro { grid-template-rows: minmax(0, 1fr); } .ms-cobro > div { display: flex; flex-direction: column; gap: .7rem; padding: 1rem 1.1rem; min-height: 0; overflow-y: auto; }
    .ms-cobro > div + div { background: #F4F6F7; border-left: 1px solid var(--linea); }
    .ms-cobro label { display: grid; gap: .25rem; font-size: .84rem; color: var(--gris); } .ms-cobro .ms-campo, .ms-cobro .ms-btn { min-height: 44px; }
    .ms-monto { display: flex; justify-content: space-between; align-items: center; gap: .6rem; padding: .35rem .9rem; min-height: 52px; border: 1px solid #C6CCD3; border-radius: 6px; background: #fff; text-align: left; }
    .ms-monto b { font-family: Manrope, Inter, sans-serif; font-size: 1.45rem; } .ms-monto[aria-pressed="true"] { border-color: var(--verde); box-shadow: inset 0 0 0 1px var(--verde); }
    .ms-teclas { flex: 1; display: grid; grid-template-columns: repeat(4, 1fr); grid-auto-rows: minmax(44px, 1fr); gap: .4rem; }
    .ms-teclas button { background: #fff; border: 1px solid #D3D8DD; border-radius: 6px; font-size: 1.3rem; font-weight: 600; font-variant-numeric: tabular-nums; } .ms-teclas button:active { background: #E3E8EA; }
    .ms-teclas button:disabled { opacity: .35; }
    .ms-teclas .ms-bill { font-size: .95rem; color: var(--verde); }
    .ms-billetes { display: grid; grid-template-columns: 1fr 1fr; gap: .4rem; } .ms-billetes .ms-op { min-height: 42px; }
    .ms-teclas.ms-tres { grid-template-columns: repeat(3, 1fr); }
    .ms-formas { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; } .ms-formas .ms-op { justify-content: center; }
    @media (max-height: 560px) { .ms-elige:has(.ms-cobro) { padding: .4rem; } .ms-cobro > div { gap: .45rem; padding: .7rem .9rem; } .ms-teclas { grid-auto-rows: minmax(38px, 1fr); } .ms-monto { min-height: 44px; } }

    /* Cuenta dividida */
    .ms-parte { color: var(--verde); font-size: .8rem; font-weight: 600; }
    .ms-pila { display: grid; gap: .45rem; }
    .ms-partes { display: grid; gap: .4rem; max-height: min(190px, 24vh); overflow-y: auto; } .ms-partes .ms-btn { width: auto; min-height: 40px; padding: 0 .7rem; }
    .ms-fichas { display: flex; gap: .4rem; overflow-x: auto; padding-bottom: 2px; } .ms-fichas .ms-btn { min-height: 42px; flex-shrink: 0; }
    .ms-fichas [aria-selected="true"] { background: var(--verde); border-color: var(--verde); color: #fff; font-weight: 600; }
    .ms-tres-f { display: grid; grid-template-columns: repeat(3, 1fr); gap: .4rem; } .ms-tres-f .ms-op { justify-content: center; min-height: 42px; padding: .2rem .4rem; }

    /* Para llevar y delivery */
    .ms-lista { flex: 1; overflow: auto; padding: 1rem; } .ms-lista table { width: 100%; max-width: 1000px; margin: 0 auto; background: #fff; border: 1px solid var(--linea); border-collapse: collapse; }
    .ms-lista th { text-align: left; font-size: .8rem; font-weight: 600; color: var(--gris); } .ms-lista :is(th, td) { padding: .75rem .9rem; border-bottom: 1px solid #EEF0F2; }
    .ms-lista tbody tr { cursor: pointer; } .ms-lista tbody tr:hover { background: #F6F7F8; } .ms-lista .d { text-align: right; }
    .ms-vacio { text-align: center; padding: 3rem 1rem; color: var(--gris); display: grid; gap: 1rem; justify-items: center; }

    /* Editor */
    .ms-edit .ms-plano { background-image: radial-gradient(#C9CFD5 1px, transparent 1px); background-size: calc(100% / 60) calc(100% / 35); }
    .ms-edit .ms-pieza { cursor: grab; touch-action: none; user-select: none; } .ms-edit .ms-elem { overflow: visible; }
    .ms-edit .ms-activa { outline: 2px solid #1D6FD1; outline-offset: 4px; z-index: 1; cursor: grabbing; }
    .ms-asa { position: absolute; right: -13px; bottom: -13px; width: 20px; height: 20px; background: #fff; border: 2px solid #1D6FD1; border-radius: 3px; cursor: nwse-resize; touch-action: none; z-index: 2; }
    .ms-lado { width: 250px; flex-shrink: 0; background: #fff; border-left: 1px solid var(--linea); padding: 1rem; overflow-y: auto; display: flex; flex-direction: column; gap: 1.2rem; }
    .ms-lado h3 { font-weight: 600; margin-bottom: .5rem; } .ms-lado label { display: grid; gap: .25rem; font-size: .84rem; color: var(--gris); }
    .ms-piezas { display: grid; grid-template-columns: 1fr 1fr; gap: .4rem; } .ms-piezas .ms-btn { padding: 0 .4rem; }

    /* En el celular el plano se desliza; en tablet cabe entero, acostada o parada. */
    @media (max-width: 699px) { .ms-plano { min-width: 860px; } }
    @media (max-width: 900px) {
      .ms-barra { gap: .9rem; padding: 0 .75rem; } .ms-conteo, .ms-marca { display: none; }
      .ms-lienzo { place-items: center start; }
      .ms-menu { border: 0; } .ms-prods { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); padding: .75rem; gap: .6rem; }
      .ms-cuerpo.ms-con-menu { flex-direction: column; }
      .ms-con-menu .ms-panel { width: 100%; } .ms-con-menu:not(.ms-viendo) .ms-panel { display: none; } .ms-con-menu.ms-viendo .ms-menu { display: none; } .ms-con-menu.ms-viendo .ms-panel { flex: 1; }
      .ms-cobro { overflow-y: auto; } @media (max-width: 640px) { .ms-cobro { grid-template-columns: 1fr; grid-template-rows: none; } .ms-cobro > div { overflow: visible; } .ms-cobro > div + div { border-left: 0; } }
      .ms-ver { display: block; margin: .6rem .75rem; min-height: 48px; }
      .ms-edit .ms-cuerpo { flex-direction: column; } .ms-lado { width: 100%; max-height: 42dvh; border-left: 0; border-top: 1px solid var(--linea); }
    }
  </style>

  <script>
    // Tablet: al salir el teclado, la página se achica en vez de quedar tapada (Chrome en Android).
    document.querySelector('meta[name="viewport"]')?.setAttribute('content', 'width=device-width, initial-scale=1, interactive-widget=resizes-content');

    // Cobro: el monto se teclea en pantalla (o con un teclado físico). El servidor vuelve a calcular todo.
    window.cobroMesa ??= (d) => ({
      total: d.total, forma: d.personas ? 'varios' : 'efectivo', personas: d.personas || 2, pagos: [], con: 'efectivo', cuota: '', campo: 'efectivo', efectivo: '', tarjeta: '', aprobacion: '', comprobante: d.comprobante,
      cliente: null, buscando: false, texto: '', clientes: [], turno: '', cobraMotorista: true, enviando: false, puesto: false,
      n(v) { return Math.round((parseFloat(v) || 0) * 100) / 100; },
      dinero(v) { return 'RD$ ' + v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
      get conMonto() { return ['efectivo', 'mixto'].includes(this.forma) || (this.forma === 'varios' && this.falta > 0); },
      get pideAprobacion() { return ['tarjeta', 'mixto'].includes(this.forma) || (this.forma === 'varios' && this.falta > 0 && this.con === 'tarjeta'); },
      // Entre varios: lo que le toca al que sigue es lo que falta entre los que faltan; se puede cambiar.
      get falta() { return this.n(this.total - this.pagos.reduce((s, p) => s + p.monto, 0)); },
      get toca() { return this.cuota === '' ? this.n(this.falta / Math.max(1, this.personas - this.pagos.length)) : this.n(this.cuota); },
      get cambio() { return this.con === 'efectivo' && this.efectivo !== '' ? this.n(this.n(this.efectivo) - this.toca) : 0; },
      get pagoListo() { return this.toca > 0 && this.toca <= this.falta && this.cambio >= 0; },
      conForma(f) { this.con = f; this.efectivo = this.aprobacion = ''; this.campo = f === 'efectivo' ? 'efectivo' : 'cuota'; },
      agregarPago() {
        if (! this.pagoListo) return;
        this.pagos.push({ forma: this.con, monto: this.toca, recibido: this.con === 'efectivo' && this.efectivo !== '' ? this.n(this.efectivo) : null, aprobacion: this.con === 'tarjeta' ? this.aprobacion : '' });
        this.cuota = ''; this.puesto = false; this.conForma('efectivo');
      },
      seguir() { return this.forma === 'varios' && this.falta > 0 ? this.agregarPago() : this.cobrar(); },
      get dif() { return this.n(this.n(this.efectivo) + (this.forma === 'mixto' ? this.n(this.tarjeta) : 0) - this.total); },
      get listo() { if (this.forma === 'varios') return this.falta === 0 && this.pagos.length > 0; return ! this.conMonto || (this.dif >= 0 && (this.forma !== 'mixto' || (this.n(this.tarjeta) > 0 && this.n(this.tarjeta) <= this.total))); },
      elegir(f) { this.forma = f; this.campo = f === 'mixto' ? 'tarjeta' : (f === 'tarjeta' ? 'aprobacion' : 'efectivo'); this.efectivo = this.tarjeta = this.aprobacion = this.cuota = ''; this.pagos = []; this.con = 'efectivo'; this.puesto = false; },
      tecla(t) {
        if (this.campo === 'aprobacion') { this.aprobacion = t === 'borrar' ? this.aprobacion.slice(0, -1) : (t !== '.' && this.aprobacion.length < 12 ? this.aprobacion + t : this.aprobacion); return; }
        // Después de un billete o de Exacto, un número empieza de nuevo.
        let v = this.puesto ? '' : this[this.campo];
        this.puesto = false;
        if (t === 'borrar') v = v.slice(0, -1);
        else if (t === '.') v = v.includes('.') ? v : (v || '0') + '.';
        else if (/^\d+$/.test(t) && ! /\.\d\d$/.test(v) && v.length < 9) v = v === '0' ? t : v + t;
        this[this.campo] = v;
      },
      poner(v) { this[this.campo] = String(v); this.puesto = true; },
      exacto() { if (this.forma === 'varios') return this.poner(this.campo === 'cuota' ? this.falta : this.toca); const otro = this.forma === 'mixto' ? this.n(this[this.campo === 'efectivo' ? 'tarjeta' : 'efectivo']) : 0; this.poner(Math.max(0, this.n(this.total - otro))); },
      teclado(e) {
        if (this.buscando || ['INPUT', 'SELECT', 'TEXTAREA'].includes(e.target.tagName)) return;
        if (e.key === 'Enter') { e.preventDefault(); this.seguir(); }
        else if (! this.conMonto && ! this.pideAprobacion) return;
        else if (this.campo === 'aprobacion' && /^[a-z]$/i.test(e.key) && ! e.ctrlKey && ! e.metaKey) this.tecla(e.key.toUpperCase());
        else if (/^[0-9.]$/.test(e.key)) this.tecla(e.key);
        else if (e.key === 'Backspace') this.tecla('borrar');
      },
      async buscar() { this.clientes = await this.$wire.buscarClientes(this.texto); },
      async cobrar() {
        if (! this.listo || this.enviando) return;
        this.enviando = true;
        try {
          await this.$wire.cobrar({ forma_pago: this.forma, pagos: this.forma === 'varios' ? this.pagos : [], efectivo: this.efectivo, tarjeta: this.tarjeta, aprobacion: this.aprobacion, comprobante: this.comprobante,
            cliente_id: this.cliente?.id ?? null, turno_id: this.turno, cobra_motorista: this.turno !== '' && this.cobraMotorista });
        } finally { this.enviando = false; }
      },
    });

    // Dividir: cada unidad guarda qué cuentas la pagan. El servidor valida y reparte.
    window.dividirCuenta ??= (d) => ({
      modo: 'suyo', cuentas: Math.min(d.personas, 10), activa: 1, personas: d.personas, enviando: false,
      unidades: d.unidades.map((u) => ({ ...u, cuentas: [] })),
      get faltan() { return this.unidades.filter((u) => ! u.cuentas.length).length; },
      get listo() { return this.faltan === 0 && new Set(this.unidades.flatMap((u) => u.cuentas)).size > 1; },
      get cadaUna() { return 'RD$ ' + (Math.round(d.total / this.personas * 100) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
      tocar(u) { u.cuentas = u.cuentas.includes(this.activa) ? u.cuentas.filter((c) => c !== this.activa) : [...u.cuentas, this.activa].sort((a, b) => a - b); },
      quien(u) { return u.cuentas.length === 0 ? 'Sin asignar' : (u.cuentas.length === 1 ? 'Cuenta ' + u.cuentas[0] : 'Compartido entre las cuentas ' + u.cuentas.slice(0, -1).join(', ') + ' y ' + u.cuentas.at(-1)); },
      compartirResto() { const todas = Array.from({ length: this.cuentas }, (_, i) => i + 1); this.unidades.filter((u) => ! u.cuentas.length).forEach((u) => { u.cuentas = todas; }); },
      async guardar() {
        if (! this.listo || this.enviando) return;
        this.enviando = true;
        try { await this.$wire.dividir(this.unidades.map((u) => ({ linea: u.linea, cuentas: u.cuentas }))); } finally { this.enviando = false; }
      },
    });

    // Caja del turno: fondo al abrir, conteo de billetes (o solo el total) al cerrar.
    window.cajaMesa ??= (d) => ({
      vista: d.abierta ? 'menu' : 'abrir', fondo: '', porBillete: true, billete: d.billetes[0], cuenta: {}, total: '', enviando: false, registradora: d.registradora ?? null,
      dinero(v) { return 'RD$ ' + (parseFloat(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
      get contado() { return this.porBillete ? d.billetes.reduce((s, b) => s + b * (parseInt(this.cuenta[b]) || 0), 0) : (parseFloat(this.total) || 0); },
      get listo() { return this.vista === 'abrir' ? ! (d.elegir && ! this.registradora) : (this.porBillete ? Object.values(this.cuenta).some((v) => v !== '') : this.total !== ''); },
      siguiente() { this.billete = d.billetes[(d.billetes.indexOf(this.billete) + 1) % d.billetes.length]; },
      tecla(t) {
        const entero = this.vista === 'cerrar' && this.porBillete;
        let v = this.vista === 'abrir' ? this.fondo : (entero ? (this.cuenta[this.billete] ?? '') : this.total);
        if (t === 'borrar') v = v.slice(0, -1);
        else if (t === '.') { if (! entero && ! v.includes('.')) v = (v || '0') + '.'; }
        else if (! /\.\d\d$/.test(v) && v.length < (entero ? 5 : 9)) v = v === '0' ? t : v + t;
        if (this.vista === 'abrir') this.fondo = v; else if (entero) this.cuenta = { ...this.cuenta, [this.billete]: v }; else this.total = v;
      },
      teclado(e) {
        if (['menu', 'revisar'].includes(this.vista) || document.querySelector('.fi-modal-open') || ['INPUT', 'SELECT', 'TEXTAREA'].includes(e.target.tagName)) return;
        if (/^[0-9.]$/.test(e.key)) this.tecla(e.key);
        else if (e.key === 'Backspace') this.tecla('borrar');
      },
      async guardar() {
        if (! this.listo || this.enviando) return;
        this.enviando = true;
        const contado = [this.porBillete ? this.cuenta : {}, this.porBillete ? null : this.total];
        try {
          if (this.vista === 'abrir') await this.$wire.abrirCaja(this.fondo || '0', this.registradora);
          else if (this.vista === 'cerrar') { if (await this.$wire.revisarCierre(...contado)) this.vista = 'revisar'; }
          else await this.$wire.cerrarCaja(...contado);
        }
        finally { this.enviando = false; }
      },
    });

    // Editor del plano. Se define aquí (carga inicial de la página) porque Livewire no ejecuta scripts insertados después.
    window.planoEditor ??= (datos) => ({
      W: {{ \App\Models\Mesa::PLANO_ANCHO }}, H: {{ \App\Models\Mesa::PLANO_ALTO }},
      piezas: [], sel: null, cambio: false, guardando: false, sig: 1,
      init() {
        datos.mesas.forEach((m) => this.piezas.push({ ...m, clase: 'mesa', k: this.sig++ }));
        datos.elementos.forEach((e) => this.piezas.push({ ...e, clase: 'elem', k: this.sig++ }));
      },
      get activa() { return this.piezas.find((p) => p.k === this.sel) ?? null; },
      estilo(p) { return `--x:${p.x};--y:${p.y};--w:${p.ancho};--h:${p.alto};--r:${p.giro}deg`; },
      clases(p) { return (p.clase === 'mesa' ? 'ms-mesa ms-libre' + (p.forma === 'redonda' ? ' ms-redonda' : '') : 'ms-elem ms-' + (p.tipo === 'barra' ? 'barra-e' : p.tipo)) + (p.k === this.sel ? ' ms-activa' : ''); },
      // Mismo reparto que Mesa::sillas().
      sillas(p) {
        const n = Math.min(12, Math.max(1, parseInt(p.capacidad) || 1));
        if (p.forma === 'redonda') return Array.from({ length: n }, (_, i) => ({ c: 'ms-giro', s: `--p:${360 / n * i}deg` }));
        const r = p.ancho / p.alto, v = r <= 1 / 1.3;
        const lados = v ? ['izq', 'der-s'] : (n <= 2 || r >= 1.3 ? ['arriba', 'abajo'] : ['arriba', 'abajo', 'izq', 'der-s']);
        return lados.flatMap((l, i) => { const k = Math.floor(n / lados.length) + (i < n % lados.length ? 1 : 0); return Array.from({ length: k }, (_, j) => ({ c: 'ms-' + l, s: `--p:${(j + .5) * 100 / k}%` })); });
      },
      ajustar(p) {
        const min = p.clase === 'mesa' ? 60 : 10;
        p.ancho = Math.max(min, Math.min(this.W, p.ancho)); p.alto = Math.max(min, Math.min(this.H, p.alto));
        p.x = Math.max(0, Math.min(this.W - p.ancho, p.x)); p.y = Math.max(0, Math.min(this.H - p.alto, p.y)); this.cambio = true;
      },
      arrastrar(e, p, medir) {
        this.sel = p.k;
        const u = this.$refs.plano.getBoundingClientRect().width / this.W, a = { ...p, px: e.clientX, py: e.clientY }, g = p.giro * Math.PI / 180, r10 = (n) => Math.round(n / 10) * 10;
        const mover = (ev) => {
          const dx = (ev.clientX - a.px) / u, dy = (ev.clientY - a.py) / u;
          if (medir) { p.ancho = r10(a.ancho + dx * Math.cos(g) + dy * Math.sin(g)); p.alto = r10(a.alto - dx * Math.sin(g) + dy * Math.cos(g)); }
          else { p.x = r10(a.x + dx); p.y = r10(a.y + dy); }
          this.ajustar(p);
        };
        const fin = () => { window.removeEventListener('pointermove', mover); window.removeEventListener('pointerup', fin); window.removeEventListener('pointercancel', fin); };
        window.addEventListener('pointermove', mover); window.addEventListener('pointerup', fin); window.addEventListener('pointercancel', fin);
      },
      poner(p) {
        // Primer hueco libre, para que no caiga encima de otra pieza.
        const choca = (x, y) => this.piezas.some((o) => x < o.x + o.ancho + 40 && x + p.ancho + 40 > o.x && y < o.y + o.alto + 40 && y + p.alto + 40 > o.y);
        let sitio = [40, 40];
        buscar: for (let y = 40; y <= this.H - p.alto - 20; y += 20) for (let x = 40; x <= this.W - p.ancho - 20; x += 20) if (! choca(x, y)) { sitio = [x, y]; break buscar; }
        const nueva = { ...p, x: sitio[0], y: sitio[1], k: this.sig++ };
        this.piezas.push(nueva); this.sel = nueva.k; this.cambio = true;
      },
      siguiente() { let n = 1; const usados = this.piezas.filter((p) => p.clase === 'mesa').map((p) => String(p.nombre)); while (usados.includes(String(n))) n++; return String(n); },
      mesa(forma, ancho, alto, capacidad) { this.poner({ clase: 'mesa', id: null, nombre: this.siguiente(), capacidad, forma, ancho, alto, giro: 0 }); },
      elemento(tipo, texto, ancho, alto) { this.poner({ clase: 'elem', tipo, texto, ancho, alto, giro: 0 }); },
      duplicar() { const { k, x, y, ...c } = this.activa; if (c.clase === 'mesa') { c.id = null; c.nombre = this.siguiente(); } this.poner(c); },
      girar() { this.activa.giro = (this.activa.giro + 45) % 360; this.cambio = true; },
      quitar() { this.piezas = this.piezas.filter((p) => p.k !== this.sel); this.sel = null; this.cambio = true; },
      tecla(e) {
        if (! this.activa || ['INPUT', 'SELECT'].includes(e.target.tagName)) return;
        const d = { ArrowLeft: [-10, 0], ArrowRight: [10, 0], ArrowUp: [0, -10], ArrowDown: [0, 10] }[e.key];
        if (d) { e.preventDefault(); this.activa.x += d[0]; this.activa.y += d[1]; this.ajustar(this.activa); }
        else if (e.key === 'Delete') this.quitar();
      },
      salir() { if (! this.cambio || confirm('Hay cambios sin guardar. ¿Salir sin guardarlos?')) this.$wire.cerrarCuenta(); },
      async guardar() {
        this.guardando = true;
        const limpia = ({ k, clase, ...r }) => r;
        await this.$wire.guardarPlano(this.piezas.filter((p) => p.clase === 'mesa').map(limpia), this.piezas.filter((p) => p.clase === 'elem').map(limpia));
        this.guardando = false;
      },
    });
  </script>

  @if ($editando && $area)
    <div class="ms-edit" style="display:contents" wire:ignore wire:key="editor-{{ $area->id }}" x-data="planoEditor(@js($this->datosPlano()))" x-on:keydown.window="tecla($event)">
      <header class="ms-barra">
        <span class="ms-salir">Plano de {{ $area->nombre }}</span>
        <div class="ms-der">
          <button type="button" class="ms-btn" x-on:click="salir()">Cancelar</button>
          <button type="button" class="ms-btn ms-btn-p" x-on:click="guardar()" x-bind:disabled="guardando">Guardar plano</button>
        </div>
      </header>
      <div class="ms-cuerpo">
        <div class="ms-lienzo" x-on:pointerdown.self="sel = null">
          <div class="ms-plano" x-ref="plano" x-on:pointerdown.self="sel = null">
            <template x-for="p in piezas" x-bind:key="p.k">
              <div class="ms-pieza" x-bind:class="clases(p)" x-bind:style="estilo(p)" x-on:pointerdown.prevent="arrastrar($event, p, false)">
                <template x-if="p.clase === 'mesa'">
                  <div style="display:contents">
                    <template x-for="(s, i) in sillas(p)" x-bind:key="i"><i class="ms-silla" x-bind:class="s.c" x-bind:style="s.s"></i></template>
                    <span class="ms-tapa"><span><b x-text="p.nombre"></b></span></span>
                  </div>
                </template>
                <template x-if="p.clase === 'elem'"><span x-text="p.texto"></span></template>
                <template x-if="p.k === sel"><i class="ms-asa" x-on:pointerdown.stop.prevent="arrastrar($event, p, true)"></i></template>
              </div>
            </template>
          </div>
        </div>
        <aside class="ms-lado">
          <template x-if="activa">
            <div style="display:grid;gap:.7rem">
              <h3 style="margin:0" x-text="activa.clase === 'mesa' ? 'Mesa ' + activa.nombre : (activa.texto || 'Pieza')"></h3>
              <template x-if="activa.clase === 'mesa'">
                <div style="display:grid;gap:.7rem">
                  <label>Nombre o número<input type="text" class="ms-campo" maxlength="15" x-model="activa.nombre" x-on:input="cambio = true"></label>
                  <label>Personas<input type="number" class="ms-campo" min="1" max="99" x-model.number="activa.capacidad" x-on:input="cambio = true"></label>
                  <label>Forma<select class="ms-campo" x-model="activa.forma" x-on:change="cambio = true"><option value="cuadrada">Cuadrada o larga</option><option value="redonda">Redonda</option></select></label>
                </div>
              </template>
              <template x-if="activa.clase === 'elem' && ! ['pared', 'planta'].includes(activa.tipo)">
                <label>Texto<input type="text" class="ms-campo" maxlength="30" x-model="activa.texto" x-on:input="cambio = true"></label>
              </template>
              <div class="ms-piezas">
                <button type="button" class="ms-btn" x-on:click="girar()">Girar</button>
                <button type="button" class="ms-btn" x-on:click="duplicar()">Duplicar</button>
                <button type="button" class="ms-btn" style="grid-column:1/-1;color:#B42318" x-on:click="quitar()">Quitar del plano</button>
              </div>
            </div>
          </template>
          <div>
            <h3>Agregar mesa</h3>
            <div class="ms-piezas">
              <button type="button" class="ms-btn" x-on:click="mesa('cuadrada', 100, 100, 4)">Cuadrada</button>
              <button type="button" class="ms-btn" x-on:click="mesa('redonda', 110, 110, 4)">Redonda</button>
              <button type="button" class="ms-btn" x-on:click="mesa('cuadrada', 190, 90, 6)">Larga</button>
              <button type="button" class="ms-btn" x-on:click="mesa('redonda', 80, 80, 2)">Pequeña</button>
            </div>
          </div>
          <div>
            <h3>Agregar al local</h3>
            <div class="ms-piezas">
              <button type="button" class="ms-btn" x-on:click="elemento('pared', '', 240, 16)">Pared</button>
              <button type="button" class="ms-btn" x-on:click="elemento('entrada', 'Entrada', 140, 24)">Entrada</button>
              <button type="button" class="ms-btn" x-on:click="elemento('barra', 'Barra', 260, 60)">Barra</button>
              <button type="button" class="ms-btn" x-on:click="elemento('caja', 'Caja', 120, 70)">Caja</button>
              <button type="button" class="ms-btn" x-on:click="elemento('cocina', 'Cocina', 260, 160)">Cocina</button>
              <button type="button" class="ms-btn" x-on:click="elemento('bano', 'Baños', 160, 130)">Baño</button>
              <button type="button" class="ms-btn" x-on:click="elemento('planta', '', 60, 60)">Planta</button>
            </div>
          </div>
          <p class="ms-gris" style="font-size:.82rem">Arrastra cada pieza a su sitio. La esquina azul cambia el tamaño.</p>
        </aside>
      </div>
    </div>
  @elseif ($enMenu)
    <header class="ms-barra">
      <button type="button" class="ms-salir" wire:click="verMenu(false)"><x-filament::icon icon="heroicon-o-arrow-left" />{{ $comanda->titulo() }}</button>
      <input type="search" class="ms-campo" style="flex:1;min-width:180px;max-width:420px;align-self:center" wire:model.live.debounce.300ms="busqueda" placeholder="Buscar en el menú" aria-label="Buscar en el menú">
    </header>
    <div class="ms-cuerpo ms-con-menu" x-data="{ viendo: false }" x-bind:class="viendo && 'ms-viendo'" wire:key="menu">
      <section class="ms-menu">
        <div class="ms-cats" role="tablist" aria-label="Categorías">
          <button type="button" role="tab" class="ms-tab" aria-selected="{{ $categoriaId === null ? 'true' : 'false' }}" wire:click="$set('categoriaId', null)">Todo</button>
          @foreach ($this->categorias() as $cat)
            <button type="button" role="tab" class="ms-tab" wire:key="cat-{{ $cat->id }}" aria-selected="{{ $categoriaId === $cat->id ? 'true' : 'false' }}" wire:click="$set('categoriaId', {{ $cat->id }})">{{ $cat->nombre }}</button>
          @endforeach
        </div>
        @php $menu = $this->menu(); $ofertas = $this->ofertasDeHoy(); $conFotos = $menu->contains(fn ($p) => $p['imagen'] !== null); @endphp
        <div class="ms-prods">
          @forelse ($menu as $p)
            <button type="button" class="ms-prod" wire:key="p-{{ $p['producto_id'] }}-{{ $p['presentacion_id'] }}" wire:click="tocarPlato({{ $p['producto_id'] }}, {{ $p['presentacion_id'] ?? 'null' }})">
              @if ($p['imagen'])
                <img class="ms-foto" src="{{ $p['imagen'] }}" alt="" loading="lazy">
              @elseif ($conFotos)
                <span class="ms-foto"><x-filament::icon icon="heroicon-o-photo" /></span>
              @endif
              <span class="ms-dato"><span>{{ $p['nombre'] }}@if ($p['detalle']) <span class="ms-gris">{{ $p['detalle'] }}</span>@endif @isset($ofertas[$p['producto_id']])<small style="display:block;color:var(--verde);font-weight:600">{{ $ofertas[$p['producto_id']] }}</small>@endisset</span><b class="ms-num">{{ $dinero($p['precio']) }}</b></span>
            </button>
          @empty
            <p class="ms-vacio" style="grid-column:1/-1">No hay productos que mostrar.</p>
          @endforelse
        </div>
        <button type="button" class="ms-btn ms-btn-p ms-ver" x-on:click="viendo = true">Ver la cuenta, {{ $dinero($comanda->total) }}</button>
      </section>
      @include('filament.pages.partials.mesas-cuenta', ['cajon' => false])
      @if ($plato = $this->plato())@include('filament.pages.partials.mesas-extras')@endif
    </div>
  @else
    <header class="ms-barra">
      @if ($salida = \App\Support\PantallaInicial::alSalirDeMesas())
        <a href="{{ $salida }}" class="ms-salir" title="Salir al panel"><x-filament::icon icon="heroicon-o-arrow-left" /><span class="ms-marca">{{ $marca }}</span></a>
      @else
        <span class="ms-salir" style="cursor:default"><span class="ms-marca">{{ $marca }}</span></span>
      @endif
      <nav class="ms-tabs" role="tablist" aria-label="Áreas">
        @foreach ($areas as $a)
          <button type="button" role="tab" class="ms-tab" wire:key="area-{{ $a->id }}" aria-selected="{{ $zona === (string) $a->id ? 'true' : 'false' }}" wire:click="verZona('{{ $a->id }}')">{{ $a->nombre }}</button>
        @endforeach
        <button type="button" role="tab" class="ms-tab" aria-selected="{{ $enOrdenes ? 'true' : 'false' }}" wire:click="verZona('ordenes')">Para llevar y delivery{{ $ordenes->isNotEmpty() ? ' ('.$ordenes->count().')' : '' }}</button>
      </nav>
      <div class="ms-der">
        @if ($enOrdenes)
          @if ($toma){{ $this->nuevaOrdenAction }}@endif
        @else
          @php $porEstado = $mesas->countBy(fn ($m) => $clase($m->cuenta())); @endphp
          <div class="ms-conteo">
            <span><i></i>Libres <b>{{ $porEstado['libre'] ?? 0 }}</b></span><span><i class="o"></i>Ocupadas <b>{{ $porEstado['ocupada'] ?? 0 }}</b></span><span><i class="c"></i>Por cobrar <b>{{ $porEstado['cobrar'] ?? 0 }}</b></span>
          </div>
          @if ($administra)
            @if ($area)<button type="button" class="ms-btn" wire:click="editarPlano">Editar plano</button>@endif
            {{ $this->nuevaAreaAction }}
          @endif
        @endif
        @if ($this->puede('comandas.cobrar'))<button type="button" class="ms-btn" wire:click="verCaja">{{ $this->arqueoAbierto() ? 'Caja' : 'Abrir caja' }}</button>@endif
        @if (! $salida)
          <form method="post" action="{{ \Filament\Facades\Filament::getLogoutUrl() }}">@csrf<button type="submit" class="ms-btn">Cerrar sesión</button></form>
        @endif
        <button type="button" class="ms-btn ms-ico" x-on:click="completa()" title="Pantalla completa" aria-label="Pantalla completa"><x-filament::icon icon="heroicon-o-arrows-pointing-out" /></button>
      </div>
    </header>
    <div class="ms-cuerpo" wire:key="plano">
      @if ($enOrdenes)
        <div class="ms-lista">
          @if ($ordenes->isEmpty())
            <p class="ms-vacio">No hay órdenes pendientes.</p>
          @else
            <table>
              <thead><tr><th>Orden</th><th>Cliente</th><th>Tipo</th><th>Hace</th><th>Estado</th><th class="d">Total</th></tr></thead>
              <tbody>
                @foreach ($ordenes as $o)
                  <tr wire:key="o-{{ $o->id }}" wire:click="verOrden({{ $o->id }})" tabindex="0" wire:keydown.enter="verOrden({{ $o->id }})">
                    <td class="ms-num">{{ $o->etiquetaNumero() }}</td><td><strong>{{ $o->cliente_nombre }}</strong>@if ($o->direccion)<br><span class="ms-gris">{{ $o->direccion }}</span>@endif</td>
                    <td>{{ $o->tipo->etiqueta() }}</td><td class="ms-num">{{ $tiempo($o) }}</td><td>{{ $o->estado === EstadoComanda::POR_COBRAR ? 'Por cobrar' : 'Abierta' }}</td><td class="d ms-num">{{ $dinero($o->total) }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          @endif
        </div>
      @elseif ($mesas->isEmpty() && blank($area?->elementos))
        <div class="ms-lienzo"><div class="ms-vacio">
          <p>Esta área todavía no tiene mesas.</p>
          @if ($administra)<button type="button" class="ms-btn ms-btn-p" wire:click="editarPlano">Dibujar el plano</button>@endif
        </div></div>
      @else
        <div class="ms-lienzo">
          <div class="ms-plano">
            @foreach ($area->elementos ?? [] as $i => $e)
              <div class="ms-pieza ms-elem ms-{{ $e['tipo'] === 'barra' ? 'barra-e' : $e['tipo'] }}" wire:key="e-{{ $area->id }}-{{ $i }}" style="{{ $caja($e) }}">{{ $e['texto'] }}</div>
            @endforeach
            @foreach ($mesas as $m)
              @php $c = $m->cuenta(); $unidaA = $c && $c->mesa_id !== $m->id ? $c->mesa?->nombre : null; $nombreEstado = $c === null ? 'libre' : ($unidaA ? "unida a la mesa {$unidaA}, " : '').mb_strtolower($c->estado->etiqueta()).', '.$dinero($c->total); @endphp
              <button type="button" wire:key="m-{{ $m->id }}" wire:click="tocarMesa({{ $m->id }})" aria-label="Mesa {{ $m->nombre }}, {{ $nombreEstado }}" style="{{ $caja($m) }}"
                class="ms-pieza ms-mesa ms-{{ $clase($c) }} {{ $m->forma === 'redonda' ? 'ms-redonda' : '' }} {{ ($c && $comandaId === $c->id) || $mesaId === $m->id ? 'ms-sel' : '' }}">
                @foreach ($m->sillas() as $s)<i class="ms-silla ms-{{ $s['lado'] === 'der' ? 'der-s' : $s['lado'] }}" style="--p:{{ round($s['pos'], 2) }}{{ $s['lado'] === 'giro' ? 'deg' : '%' }}"></i>@endforeach
                <span class="ms-tapa"><span><b>{{ $m->nombre }}</b>@if ($unidaA)<small>con la {{ $unidaA }}</small>@elseif ($c)<small>{{ number_format((float) $c->total, 0) }}</small><small>{{ $c->estado === EstadoComanda::POR_COBRAR ? 'Cuenta' : $tiempo($c) }}</small>@endif</span></span>
              </button>
            @endforeach
          </div>
        </div>
      @endif
      @if ($comanda || $libre)
        <div class="ms-velo" wire:click="cerrarCuenta" x-on:keydown.escape.window="if (! $wire.cobrando && ! $wire.dividiendo && ! $wire.viendoCaja && ! document.querySelector('.fi-modal-open')) $wire.cerrarCuenta()"></div>
        @include('filament.pages.partials.mesas-cuenta', ['cajon' => true])
        @if ($cobrando && $comanda)@include('filament.pages.partials.mesas-cobro')@endif
        @if ($dividiendo && $comanda)@include('filament.pages.partials.mesas-dividir')@endif
      @endif
      @if ($viendoCaja)@include('filament.pages.partials.mesas-caja')@endif
    </div>
  @endif

  <x-filament-actions::modals />
</div>
