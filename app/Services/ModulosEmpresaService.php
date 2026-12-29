<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\Modulo;
use App\Enums\PerfilEmpresa;
use App\Exceptions\DependenciaModuloException;
use App\Models\Empresa;
use App\Models\EmpresaModulo;
use Illuminate\Support\Facades\DB;

/** Siembra y actualiza los módulos habilitados de cada empresa, respetando sus dependencias. */
class ModulosEmpresaService
{
    public function sembrarModulos(Empresa $empresa): void
    {
        $perfil = $empresa->perfil ?? PerfilEmpresa::FACTURACION;
        $activos = $perfil->modulosPorDefecto();

        foreach (Modulo::cases() as $modulo) {
            EmpresaModulo::firstOrCreate([
                'empresa_id' => $empresa->id,
                'modulo' => $modulo,
            ], [
                'habilitado' => in_array($modulo, $activos, true),
            ]);
        }
    }

    /**
     * Punto único de escritura de empresa_modulos: valida dependencias SIEMPRE (segunda capa,
     * más allá de lo que ya haya validado la UI) y persiste todo en una transacción.
     *
     * @param  array<string, bool>  $modulos  [Modulo->value => habilitado]
     *
     * @throws DependenciaModuloException
     */
    public function actualizarModulos(Empresa $empresa, array $modulos): void
    {
        $this->validarDependencias($modulos);

        DB::transaction(function () use ($empresa, $modulos) {
            foreach (Modulo::cases() as $modulo) {
                if ($modulo->esBloqueado()) {
                    continue;
                }

                EmpresaModulo::updateOrCreate(
                    ['empresa_id' => $empresa->id, 'modulo' => $modulo],
                    ['habilitado' => $this->valor($modulos, $modulo) && ($modulo->habilitadoSinFila() || isset($modulos[$modulo->value]))],
                );
            }
        });
    }

    /** Lo enviado; si no vino, lo que diga el módulo del que hereda (o encendido). @param array<string, bool> $modulos */
    private function valor(array $modulos, Modulo $modulo): bool
    {
        return (bool) ($modulos[$modulo->value]
            ?? collect($modulo->heredaDe())->every(fn (Modulo $m) => $this->valor($modulos, $m)));
    }

    /**
     * Un módulo activo no puede depender de uno que se está dejando apagado en el mismo envío
     * (los módulos sin entrada explícita en $modulos se asumen habilitados, igual que
     * Empresa::tieneModulo()).
     *
     * @param  array<string, bool>  $modulos
     *
     * @throws DependenciaModuloException
     */
    public function validarDependencias(array $modulos): void
    {
        foreach (Modulo::cases() as $modulo) {
            if (! $this->valor($modulos, $modulo)) {
                continue;
            }

            foreach ($modulo->dependeDe() as $requerido) {
                if (! $this->valor($modulos, $requerido)) {
                    throw new DependenciaModuloException(
                        "No se puede desactivar «{$requerido->etiqueta()}»: «{$modulo->etiqueta()}» lo necesita para funcionar."
                    );
                }
            }
        }
    }
}
