{{-- App de Vendix en la tablet (app-tablet/): window.VendixApp solo existe dentro de ella. --}}
<script>
  // Hay un papel en la cola: que la tablet lo busque ya, sin esperar su próxima vuelta.
  window.addEventListener('imprimir-tablet', () => window.VendixApp?.revisar());
  window.addEventListener('vincular-tablet', (e) => window.VendixApp?.vincular(e.detail.token));
</script>
