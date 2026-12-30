{{-- Puente navegador → agente de impresión local (agente-impresion/, corre en la PC de la caja).
     Livewire despacha "imprimir-agente" con los bytes ESC/POS en base64; aquí se mandan a
     http://127.0.0.1:17777. Si el agente no está o falla, se abre el ticket en pantalla (url)
     para no perder la impresión, y se avisa. --}}
<script>
  (() => {
    const AGENTE = 'http://127.0.0.1:17777';
    const aviso = (titulo, cuerpo, tipo) => {
      try {
        new FilamentNotification().title(titulo).body(cuerpo || '')[tipo]().send();
      } catch (e) { console.warn(titulo, cuerpo); }
    };
    window.addEventListener('imprimir-agente', async (e) => {
      const d = e.detail || {};
      const ctrl = new AbortController();
      const reloj = setTimeout(() => ctrl.abort(), 5000);
      try {
        const r = await fetch(AGENTE + '/imprimir', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ impresora: d.impresora || '', datos: d.datos, titulo: d.titulo || 'Vendix' }),
          signal: ctrl.signal,
        });
        const res = await r.json().catch(() => ({}));
        if (!r.ok || !res.ok) throw new Error(res.error || ('HTTP ' + r.status));
        if (d.avisarExito) aviso('Enviado a la impresora', res.impresora || '', 'success');
      } catch (err) {
        if (d.silencioso) return;
        const sinAgente = err.name === 'AbortError' || err instanceof TypeError;
        aviso(
          sinAgente ? 'El agente de impresión no responde' : 'No se pudo imprimir',
          sinAgente
            ? 'Revisa que "Vendix Impresora" esté instalado y abierto en esta PC. Abrimos el ticket para imprimirlo a mano. (Detalle: ' + (err.name === 'AbortError' ? 'no contestó en 5 s' : String(err.message || err)) + ')'
            : String(err.message || err),
          'danger',
        );
        if (d.url) window.open(d.url, '_blank');
      } finally {
        clearTimeout(reloj);
      }
    });
  })();
</script>
