<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Support\DocumentoImprimible;
use Database\Seeders\FerreteriaDemoSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Cada tipo de documento imprimible se arma y su vista PDF se dibuja con datos reales (demo). */
class DocumentoImprimibleTest extends TestCase
{
    use RefreshDatabase;

    public function test_cada_tipo_con_datos_de_la_demo_se_dibuja(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FerreteriaDemoSeeder::class);
        $empresa = Empresa::where('slug', 'demo-ferreteria')->firstOrFail();
        $probados = [];

        foreach (DocumentoImprimible::TIPOS as $tipo => [$clase]) {
            $registro = $clase::withoutGlobalScopes()->where('empresa_id', $empresa->id)
                ->when($tipo === 'merma', fn ($q) => $q->where('origen', 'merma'))
                ->first();
            if ($registro === null) {
                continue;
            }
            $doc = DocumentoImprimible::armar($tipo, $registro);
            $this->assertNotEmpty($doc['titulo']);
            $html = view('documentos.generico', ['empresa' => $empresa, 'doc' => $doc])->render();
            $this->assertStringContainsString(e($doc['numero']), $html);
            $probados[] = $tipo;
        }

        $this->assertNotEmpty($probados, 'La demo debería tener al menos un documento imprimible.');

        // Los tipos que la demo no trae: un registro vacío no debe romper la vista.
        foreach (array_diff(array_keys(DocumentoImprimible::TIPOS), $probados) as $tipo) {
            $clase = DocumentoImprimible::TIPOS[$tipo][0];
            $vacio = (new $clase)->forceFill(['empresa_id' => $empresa->id, 'fondo' => 0]);
            $doc = DocumentoImprimible::armar($tipo, $vacio);
            view('documentos.generico', ['empresa' => $empresa, 'doc' => $doc])->render();
            $probados[] = $tipo.'(vacío)';
        }
        fwrite(STDERR, "\n  tipos probados: ".implode(', ', $probados)."\n");
    }
}
