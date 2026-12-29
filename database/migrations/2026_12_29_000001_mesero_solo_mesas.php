<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/** El rol Mesero nacía con «Ver productos», que le abría el menú lateral; solo necesita Mesas. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('role_has_permissions')
            ->whereIn('role_id', DB::table('roles')->where('name', 'Mesero')->select('id'))
            ->whereIn('permission_id', DB::table('permissions')->where('name', 'productos.ver')->select('id'))
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void {}
};
