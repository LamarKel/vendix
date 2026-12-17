<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\NodoRespaldo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** API del respaldo: solo una PC de respaldo registrada y activa, con su token. */
class AutenticarNodoRespaldo
{
    public function handle(Request $request, Closure $next): Response
    {
        $nodo = NodoRespaldo::porToken($request->bearerToken());

        if ($nodo === null || ! $nodo->empresa?->activa || $nodo->empresa->suscripcion_suspendida_en !== null) {
            return response()->json(['error' => 'Nodo de respaldo no autorizado.'], 401);
        }

        $nodo->forceFill(['ultimo_contacto_en' => now(), 'ultima_ip' => $request->ip()])->save();
        $request->attributes->set('nodo_respaldo', $nodo);

        return $next($request);
    }
}
