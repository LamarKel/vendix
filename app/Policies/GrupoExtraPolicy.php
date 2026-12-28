<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\GrupoExtra;
use App\Models\User;

class GrupoExtraPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('productos.ver');
    }

    public function view(User $user, GrupoExtra $grupo): bool
    {
        return $user->can('productos.ver');
    }

    public function create(User $user): bool
    {
        return $user->can('productos.crear');
    }

    public function update(User $user, GrupoExtra $grupo): bool
    {
        return $user->can('productos.editar');
    }

    // Se desactiva.
    public function delete(User $user, GrupoExtra $grupo): bool
    {
        return false;
    }
}
