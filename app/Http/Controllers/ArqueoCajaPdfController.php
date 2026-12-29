<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ArqueoCaja;
use App\Services\ArqueoCajaService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ArqueoCajaPdfController extends Controller
{
    /**
     * Genera el PDF del cierre (Z) o del corte parcial (X) del turno.
     *
     * Ruta fuera del panel de Filament: el scoping automático por tenant no aplica aquí (ver
     * BelongsToTenant de Filament), así que la pertenencia a la empresa se verifica a mano.
     */
    public function __invoke(Request $request, ArqueoCaja $arqueoCaja): Response
    {
        abort_unless($request->user()->perteneceAEmpresa($arqueoCaja->empresa_id), 403);

        // Su propio turno lo imprime quien lo hizo (la cajera de un restaurante no ve los arqueos).
        abort_unless($request->user()->can('gestionar_arqueo_caja') || $arqueoCaja->user_id === $request->user()->id, 403);

        $arqueoCaja->load('user', 'caja', 'movimientos.autorizador', 'empresa.configuracion');

        // Cierre (Z) si está cerrado; corte parcial (X) si sigue abierto. Los totales salen del
        // mismo cálculo que usa el cierre (ArqueoCajaService::resumen()).
        $pdf = Pdf::loadView('arqueos-caja.arqueo', [
            'arqueo' => $arqueoCaja,
            'empresa' => $arqueoCaja->empresa,
            'r' => app(ArqueoCajaService::class)->resumen($arqueoCaja),
            'tarjetas' => app(ArqueoCajaService::class)->cobrosConTarjeta($arqueoCaja),
        ]);

        return $pdf->stream("arqueo-caja-{$arqueoCaja->id}.pdf");
    }
}
