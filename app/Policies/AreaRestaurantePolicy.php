<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AreaRestaurante;
use App\Models\User;

class AreaRestaurantePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('mesas.administrar');
    }

    public function view(User $user, AreaRestaurante $area): bool
    {
        return $user->can('mesas.administrar');
    }

    public function create(User $user): bool
    {
        return $user->can('mesas.administrar');
    }

    public function update(User $user, AreaRestaurante $area): bool
    {
        return $user->can('mesas.administrar');
    }

    // Con comandas en su historial no se borra: se desactiva.
    public function delete(User $user, AreaRestaurante $area): bool
    {
        return false;
    }
}
