<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\DocumentoImprimible;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** PDF genérico de documentos (ver App\Support\DocumentoImprimible). Ruta fuera del panel. */
class DocumentoPdfController extends Controller
{
    public function __invoke(Request $request, string $tipo, int $id): Response
    {
        abort_unless(array_key_exists($tipo, DocumentoImprimible::TIPOS), 404);
        $registro = DocumentoImprimible::cargar($tipo, $id);
        abort_if($registro === null, 404);
        abort_unless($request->user()->perteneceAEmpresa($registro->empresa_id), 403);
        abort_unless(DocumentoImprimible::puedeVer($tipo, $request->user()), 403);

        $empresa = $registro->empresa()->first();
        $doc = DocumentoImprimible::armar($tipo, $registro);

        return Pdf::loadView('documentos.generico', ['empresa' => $empresa, 'doc' => $doc])
            ->stream(\Illuminate\Support\Str::slug($doc['titulo'].' '.$doc['numero']).'.pdf');
    }
}
