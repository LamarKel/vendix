<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Clusters\Reportes;

/** Cada reporte define su permiso en canAccess(); esto añade que la empresa tenga Reportes encendido. */
trait ExigeModuloReportes
{
    public function mountExigeModuloReportes(): void
    {
        abort_unless(Reportes::moduloEncendido(), 403);
    }

    public function hydrateExigeModuloReportes(): void
    {
        abort_unless(Reportes::moduloEncendido(), 403);
    }
}
