<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PerfilEmpresa;
use App\Models\Empresa;
use App\Models\Role;
use App\Services\RolesEmpresaService;
use App\Support\Permisos;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Para actualizaciones: crea los permisos nuevos del catálogo y se los da a los roles
 * "Administrador" de cada empresa. A diferencia de RolePermissionSeeder NO toca los demás roles,
 * así que no pisa los permisos que cada cliente ajustó a sus cajeros/vendedores.
 */
class SincronizarPermisosCommand extends Command
{
    protected $signature = 'erp:sincronizar-permisos';

    protected $description = 'Crea los permisos nuevos y los asigna al rol Administrador de cada empresa (sin tocar otros roles)';

    public function handle(): int
    {
        $nuevos = 0;
        foreach (Permisos::todos() as $nombre) {
            $nuevos += Permission::firstOrCreate(['name' => $nombre, 'guard_name' => 'web'])->wasRecentlyCreated ? 1 : 0;
        }

        foreach (Empresa::all() as $empresa) {
            setPermissionsTeamId($empresa->id);
            Role::where('empresa_id', $empresa->id)->where('name', 'Administrador')->first()
                ?->givePermissionTo(Permisos::todos());

            // Rol nuevo: se crea si falta; si ya existe queda como el cliente lo haya ajustado.
            if ($empresa->perfil === PerfilEmpresa::RESTAURANTE && ! Role::where('empresa_id', $empresa->id)->where('name', 'Cajera')->exists()) {
                Role::create(['empresa_id' => $empresa->id, 'name' => 'Cajera', 'guard_name' => 'web'])
                    ->givePermissionTo(RolesEmpresaService::PERMISOS_CAJERA);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->info("Permisos sincronizados ({$nuevos} nuevos).");

        return self::SUCCESS;
    }
}
