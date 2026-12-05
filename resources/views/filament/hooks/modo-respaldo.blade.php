{{-- PC de respaldo atendiendo sola: solo se dibuja cuando la página la sirvió el respaldo (sin
     internet). Con internet las páginas vienen del VPS y este aviso no existe. --}}
<div id="vx-modo-respaldo"
  x-data="{ enLinea: false, pendientes: {{ \App\Support\Respaldo\OperacionesRespaldo::pendientes() }} }"
  x-init="setInterval(async () => { try { const r = await fetch('/respaldo-local/estado', { cache: 'no-store' }); const d = await r.json(); enLinea = d.en_linea; pendientes = d.pendientes } catch (e) {} }, 15000)"
  style="position:sticky;top:0;z-index:60;display:flex;gap:.75rem;align-items:center;justify-content:center;padding:.4rem 1rem;font-size:.85rem;font-weight:600;color:#fff"
  :style="{ background: enLinea ? '#047857' : '#B45309' }">
  <template x-if="! enLinea">
    <span>Sin internet: trabajando en modo respaldo. Puedes seguir vendiendo; todo se sube solo cuando vuelva la conexión.
      <span x-show="pendientes > 0" x-text="'(' + pendientes + ' por subir)'"></span>
      @if (request()->boolean('solo_venta')) <strong style="margin-left:.5rem">Sin internet solo se puede vender; esa pantalla vuelve cuando regrese la conexión.</strong> @endif
    </span>
  </template>
  <template x-if="enLinea">
    <span style="display:flex;gap:.75rem;align-items:center">Volvió el internet. <span x-show="pendientes > 0" x-text="'Subiendo ' + pendientes + ' operación(es)…'"></span>
      <button type="button" onclick="location.reload()" style="background:#fff;color:#047857;border-radius:6px;padding:.15rem .6rem;font-weight:700">Volver al sistema principal</button>
    </span>
  </template>
</div>
