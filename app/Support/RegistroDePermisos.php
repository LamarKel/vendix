<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\PermissionRegistrar;

/**
 * La caché de permisos es UNA para toda la instalación. Si se arma dentro del panel, el scope de
 * empresa de Filament filtra los roles y la caché queda solo con los de la empresa abierta: los
 * usuarios de las demás entran y no ven ningún módulo. Por eso se lee siempre sin scopes.
 */
class RegistroDePermisos extends PermissionRegistrar
{
    protected function getPermissionsWithRoles(): Collection
    {
        return $this->permissionClass::withoutGlobalScopes()
            ->with(['roles' => fn ($consulta) => $consulta->withoutGlobalScopes()])
            ->get();
    }
}
