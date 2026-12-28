<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AnchoPapel;
use App\Models\Comanda;
use App\Support\DocumentoComanda;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/** Comanda, anulación o cuenta en el navegador (sin impresora configurada, o si la otra falla). */
class ComandaTicketController extends Controller
{
    public function __invoke(Request $request, Comanda $comanda, string $tipo): View
    {
        // Fuera del panel no corre el scoping por empresa: se verifica a mano.
        abort_unless($request->user()->perteneceAEmpresa($comanda->empresa_id), 403);

        $documento = match ($tipo) {
            DocumentoComanda::COCINA => DocumentoComanda::cocina($comanda, $request->integer('envio'), $request->boolean('copia')),
            DocumentoComanda::ANULACION => DocumentoComanda::anulacion($comanda, $comanda->detalles()->whereNotNull('anulado_en')->findOrFail($request->integer('linea'))),
            DocumentoComanda::CUENTA => DocumentoComanda::cuenta($comanda),
        };

        abort_if($documento->lineas === [], 404);

        return view('comandas.ticket', [
            'documento' => $documento,
            'anchoPapel' => AnchoPapel::tryFrom((string) $request->query('ancho')) ?? AnchoPapel::MM80,
        ]);
    }
}
