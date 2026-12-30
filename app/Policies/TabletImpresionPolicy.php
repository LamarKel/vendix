<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TabletImpresion;
use App\Models\User;

class TabletImpresionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function view(User $user, TabletImpresion $registro): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, TabletImpresion $registro): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function delete(User $user, TabletImpresion $registro): bool
    {
        return false;
    }
}
