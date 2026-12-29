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

        $documentos = match ($tipo) {
            DocumentoComanda::COCINA => DocumentoComanda::cocinaPorArea($comanda, $request->integer('envio'), $request->boolean('copia')),
            DocumentoComanda::ANULACION => DocumentoComanda::anulacionPorArea($comanda, $comanda->detalles()->whereNotNull('anulado_en')->findOrFail($request->integer('linea'))),
            DocumentoComanda::CUENTA => [DocumentoComanda::cuenta($comanda, $request->integer('cuenta') ?: null)],
        };

        // "0-3": solo lo de esas áreas; sin el dato, todas.
        if ($request->filled('areas')) {
            $documentos = array_intersect_key($documentos, array_flip(explode('-', (string) $request->query('areas'))));
        }

        $documentos = array_filter($documentos, fn (DocumentoComanda $d) => $d->lineas !== []);
        abort_if($documentos === [], 404);

        return view('comandas.ticket', [
            'documentos' => $documentos,
            'anchoPapel' => AnchoPapel::tryFrom((string) $request->query('ancho')) ?? AnchoPapel::MM80,
        ]);
    }
}
