{{-- Empresa suspendida por el super-admin (VerificarLicencia). HTML estático, sin assets. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Servicio suspendido</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f3f4f6; color: #1f2937;
               min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; }
        .card { background: #fff; border-radius: 12px; box-shadow: 0 4px 24px rgba(0,0,0,.08); padding: 48px 40px; max-width: 460px; text-align: center; }
        .icon { width: 64px; height: 64px; margin: 0 auto 20px; background: #fef3c7; color: #b45309; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
        h1 { font-size: 22px; font-weight: 600; margin-bottom: 8px; }
        p { color: #4b5563; font-size: 15px; line-height: 1.5; margin-bottom: 20px; }
        .acciones { display: flex; gap: 12px; justify-content: center; flex-wrap: wrap; }
        a, button { display: inline-block; text-decoration: none; padding: 12px 24px; border-radius: 8px; font-size: 15px; font-weight: 500; cursor: pointer; font-family: inherit; }
        a { background: #0C8A63; color: #fff; border: 0; }
        button { background: #fff; color: #1f2937; border: 1px solid #9ca3af; }
    </style>
</head>
<body>
    <main class="card">
        <div class="icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></div>
        <h1>Servicio suspendido</h1>
        <p>El acceso de {{ $empresa->nombre_comercial ?: $empresa->razon_social }} a Vendix está suspendido{{ $empresa->suscripcion_motivo ? ': '.mb_strtolower($empresa->suscripcion_motivo) : '' }}.
           Sus datos están guardados y no se pierde nada. En cuanto se regularice, el sistema vuelve a funcionar igual que antes.</p>
        <div class="acciones">
            @if ($contacto)
                <a href="{{ $contacto }}" target="_blank" rel="noopener">Escribir a {{ config('suscripciones.contacto_nombre') }}</a>
            @endif
            <form method="post" action="{{ filament()->getLogoutUrl() }}">
                @csrf
                <button type="submit">Salir</button>
            </form>
        </div>
    </main>
</body>
</html>
