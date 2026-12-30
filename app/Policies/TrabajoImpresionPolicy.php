<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TrabajoImpresion;
use App\Models\User;

class TrabajoImpresionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function view(User $user, TrabajoImpresion $registro): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, TrabajoImpresion $registro): bool
    {
        return $user->can('impresoras.administrar');
    }

    public function delete(User $user, TrabajoImpresion $registro): bool
    {
        return false;
    }
}
