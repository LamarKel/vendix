<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\TabletImpresion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** API de impresión: solo una tablet vinculada y activa, con su token. */
class AutenticarTabletImpresion
{
    public function handle(Request $request, Closure $next): Response
    {
        $tablet = TabletImpresion::porToken($request->bearerToken());

        if ($tablet === null || ! $tablet->empresa?->activa || $tablet->empresa->suscripcion_suspendida_en !== null) {
            return response('no autorizada', 401)->header('Content-Type', 'text/plain');
        }

        // Pregunta cada 3 segundos: el contacto se anota solo cada tanto.
        if ($tablet->ultimo_contacto_en === null || $tablet->ultimo_contacto_en->lt(now()->subSeconds(20))) {
            $tablet->forceFill(['ultimo_contacto_en' => now(), 'ultima_ip' => $request->ip(), 'version' => mb_substr((string) $request->header('X-Vendix-App'), 0, 20) ?: null])->save();
        }

        $request->attributes->set('tablet_impresion', $tablet);

        return $next($request);
    }
}
