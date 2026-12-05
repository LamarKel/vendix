<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Respaldo\EstadoVps;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * PC de respaldo (VENDIX_MODO=respaldo): la caja siempre abre la dirección del respaldo.
 *
 * - Con internet, cada request se pasa tal cual al VPS (la fuente principal) y su respuesta vuelve
 *   al navegador: la cajera trabaja en el VPS sin notarlo.
 * - Sin internet (o si el VPS no contesta), el respaldo atiende él mismo con su copia y muestra el
 *   aviso de modo respaldo.
 *
 * Las URLs absolutas del VPS que vienen en la respuesta se cambian por la del respaldo, y las
 * cookies pierden "Secure" si el respaldo va por http, para que el navegador las guarde.
 */
class PuenteAlVps
{
    /** Rutas que siempre atiende el respaldo (su propio estado). */
    private const LOCALES = ['up', 'respaldo-local', 'respaldo-local/*'];

    /** Cabeceras que no se copian (las pone cada lado). */
    private const SIN_COPIAR = ['host', 'content-length', 'connection', 'keep-alive', 'transfer-encoding',
        'content-encoding', 'te', 'trailer', 'upgrade', 'proxy-authorization', 'proxy-connection'];

    /** Sin internet solo se vende: POS, caja, tickets y lo que la página necesita para dibujarse. */
    private const SIN_INTERNET_PERMITIDO = ['admin', 'admin/login', 'admin/logout', 'livewire/*', 'filament/*',
        'css/*', 'js/*', 'fonts/*', 'build/*', 'images/*', 'storage/*', 'favicon.ico', 'up', 'respaldo-local/*',
        'admin/*/pos', 'admin/*/punto-de-venta', 'admin/*/caja', 'ventas/*/ticket', 'ventas/*/pdf', 'display/*'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! EstadoVps::esRespaldo() || $request->is(...self::LOCALES)) {
            return $next($request);
        }

        if (EstadoVps::enLinea()) {
            try {
                return $this->pasarAlVps($request);
            } catch (ConnectionException) {
                // Se fue el internet en medio: desde ya atiende el respaldo.
                EstadoVps::marcarCaido();
            }
        }

        return $this->atenderSinInternet($request, $next);
    }

    private function atenderSinInternet(Request $request, Closure $next): Response
    {
        if ($request->is(...self::SIN_INTERNET_PERMITIDO)) {
            return $next($request);
        }

        // Cualquier otra pantalla (productos, reportes, configuración...) espera al VPS.
        $slug = preg_match('#^admin/([^/]+)/#', $request->path(), $m) ? $m[1] : null;

        return redirect(($slug ? "/admin/{$slug}/punto-de-venta" : '/admin').'?solo_venta=1');
    }

    private function pasarAlVps(Request $request): Response
    {
        $nube = (string) config('respaldo.nube_url');
        $local = rtrim($request->getSchemeAndHttpHost(), '/');

        $cabeceras = [];
        foreach ($request->headers->all() as $nombre => $valores) {
            if (! in_array(strtolower($nombre), self::SIN_COPIAR, true)) {
                $cabeceras[$nombre] = implode(', ', $valores);
            }
        }
        $cabeceras['X-Forwarded-For'] = $request->ip();
        $cabeceras['X-Vendix-Respaldo'] = '1';

        $respuesta = Http::withHeaders($cabeceras)
            ->withOptions(['allow_redirects' => false, 'http_errors' => false, 'decode_content' => true])
            ->timeout((int) config('respaldo.timeout', 15))
            ->connectTimeout(3)
            ->withBody($request->getContent(), (string) $request->header('Content-Type', 'application/octet-stream'))
            ->send($request->method(), $nube.$request->getRequestUri());

        $cuerpo = $respuesta->body();
        $tipo = (string) $respuesta->header('Content-Type');
        if (preg_match('#text/|json|javascript|xml#i', $tipo)) {
            $cuerpo = str_replace([$nube, str_replace('/', '\/', $nube)], [$local, str_replace('/', '\/', $local)], $cuerpo);
        }

        $salida = new Response($cuerpo, $respuesta->status());
        $quitarSecure = ! $request->isSecure();

        foreach ($respuesta->headers() as $nombre => $valores) {
            $bajo = strtolower($nombre);
            if (in_array($bajo, self::SIN_COPIAR, true)) {
                continue;
            }
            foreach ((array) $valores as $valor) {
                if ($bajo === 'location') {
                    $valor = str_replace($nube, $local, $valor);
                }
                if ($bajo === 'set-cookie' && $quitarSecure) {
                    $valor = preg_replace('/;\s*secure/i', '', $valor);
                }
                $salida->headers->set($nombre, $valor, false);
            }
        }

        return $salida;
    }
}
