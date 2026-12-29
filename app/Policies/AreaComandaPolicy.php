<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AreaComanda;
use App\Models\User;

class AreaComandaPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function view(User $user, AreaComanda $area): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function create(User $user): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function update(User $user, AreaComanda $area): bool
    {
        return $user->can('impresoras.administrar');
    }

    // Se desactiva.
    public function delete(User $user, AreaComanda $area): bool
    {
        return false;
    }
}
