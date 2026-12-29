<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** Dividir la cuenta pasa a tener su propio permiso: quien ya podía lo conserva y el administrador decide después. */
return new class extends Migration
{
    public function up(): void
    {
        $roles = DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->whereIn('p.name', ['comandas.tomar', 'comandas.cobrar'])->distinct()->pluck('rp.role_id');

        if ($roles->isEmpty()) {
            return; // Instalación nueva: lo crean los seeders.
        }

        DB::table('permissions')->insertOrIgnore(['name' => 'comandas.dividir', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('permissions')->where('name', 'comandas.dividir')->value('id');
        DB::table('role_has_permissions')->insertOrIgnore($roles->map(fn ($rol) => ['permission_id' => $id, 'role_id' => $rol])->all());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
