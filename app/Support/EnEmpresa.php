<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Empresa;
use Closure;
use Filament\Facades\Filament;

/**
 * Ejecuta algo EN NOMBRE de una empresa distinta a la que el súper administrador tiene abierta.
 *
 * Hace falta porque, dentro del panel, Filament mete a la fuerza la empresa abierta: filtra por ella las
 * consultas y se la pone a todo registro nuevo, aunque se le pase otro `empresa_id`. Sin esto, el usuario
 * o los roles de un cliente terminan guardados en la empresa equivocada.
 */
class EnEmpresa
{
    /**
     * @template T
     *
     * @param  Closure(): T  $hacer
     * @return T
     */
    public static function hacer(Empresa $empresa, Closure $hacer): mixed
    {
        $abierta = Filament::getTenant();
        $equipo = getPermissionsTeamId();
        Filament::setTenant($empresa, isQuiet: true);
        setPermissionsTeamId($empresa->id);

        try {
            return $hacer();
        } finally {
            Filament::setTenant($abierta, isQuiet: true);
            setPermissionsTeamId($equipo);
        }
    }
}
