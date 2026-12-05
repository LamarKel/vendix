{{-- PC de respaldo atendiendo sola: solo se dibuja cuando la página la sirvió el respaldo (sin
     internet). Con internet las páginas vienen del VPS y este aviso no existe. --}}
<div id="vx-modo-respaldo"
  x-data="{ enLinea: false }"
  x-init="setInterval(async () => { try { const r = await fetch('/respaldo-local/estado', { cache: 'no-store' }); enLinea = (await r.json()).en_linea } catch (e) {} }, 15000)"
  style="position:sticky;top:0;z-index:60;display:flex;gap:.75rem;align-items:center;justify-content:center;padding:.4rem 1rem;font-size:.85rem;font-weight:600;color:#fff"
  :style="{ background: enLinea ? '#047857' : '#B45309' }">
  <template x-if="! enLinea">
    <span>Sin internet: trabajando en modo respaldo. Puedes seguir vendiendo; todo se sube solo cuando vuelva la conexión.</span>
  </template>
  <template x-if="enLinea">
    <span style="display:flex;gap:.75rem;align-items:center">Volvió el internet.
      <button type="button" onclick="location.reload()" style="background:#fff;color:#047857;border-radius:6px;padding:.15rem .6rem;font-weight:700">Volver al sistema principal</button>
    </span>
  </template>
</div>
