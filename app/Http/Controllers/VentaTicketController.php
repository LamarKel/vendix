<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AnchoPapel;
use App\Models\Venta;
use App\Support\EstiloPdf;
use App\Support\RepresentacionImpresa;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Ticket térmico (80mm/58mm) para impresión NAVEGADOR: el navegador decide la impresora física,
 * esta vista solo controla el formato y el contenido, y dispara window.print() al cargar.
 */
class VentaTicketController extends Controller
{
    public function __invoke(Request $request, Venta $venta): View
    {
        // Ruta fuera del panel de Filament: el scoping automático por tenant no aplica aquí (ver
        // BelongsToTenant de Filament), así que la pertenencia a la empresa se verifica a mano.
        abort_unless($request->user()->perteneceAEmpresa($venta->empresa_id), 403);

        RepresentacionImpresa::esperarFirma($venta);
        $venta->load('detalles.producto', 'cliente', 'user');

        return view('ventas.ticket', [
            'venta' => $venta,
            'empresa' => $venta->empresa,
            'logo' => EstiloPdf::para($venta->empresa)['logoPdf'],
            'anchoPapel' => AnchoPapel::tryFrom((string) $request->query('ancho')) ?? AnchoPapel::MM80,
            'qrTimbre' => RepresentacionImpresa::qrSrc($venta),
            'leyendaFiscal' => RepresentacionImpresa::leyenda($venta),
        ]);
    }
}
