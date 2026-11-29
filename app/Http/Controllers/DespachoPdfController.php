<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Despacho;
use App\Services\DespachoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DespachoPdfController extends Controller
{
    /** Conduce de salida. Ruta fuera del panel: la empresa se verifica a mano. */
    public function __invoke(Request $request, Despacho $despacho): Response
    {
        abort_unless($request->user()->perteneceAEmpresa($despacho->empresa_id), 403);

        $despacho->load('venta.cliente', 'detalles.detalleVenta', 'user', 'empresa.configuracion');

        $pdf = Pdf::loadView('despachos.conduce', [
            'despacho' => $despacho,
            'empresa' => $despacho->empresa,
            'pendientes' => app(DespachoService::class)->lineas($despacho->venta),
        ]);

        return $pdf->stream('conduce-'.$despacho->numero().'.pdf');
    }
}
