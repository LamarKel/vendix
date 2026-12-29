<?php

declare(strict_types=1);

namespace App\Services\Respaldo;

use Illuminate\Database\Query\Builder;

/**
 * Qué se copia del VPS a la PC de respaldo: lo necesario para vender sin internet, de UNA empresa.
 * El orden importa: padres antes que hijos (claves foráneas al insertar en el respaldo).
 *
 * - incremental: se baja solo lo cambiado (updated_at, id) desde el último cursor.
 * - completa: tablas pequeñas sin updated_at; se reemplazan enteras en cada copia.
 * - excluir: columnas que nunca salen del VPS (claves del PAC, certificado, correo).
 */
final class TablasRespaldo
{
    /** @return array<string, array{modo: string, filtro: \Closure(Builder, int): Builder, excluir?: list<string>, clave?: list<string>}> */
    public static function definicion(): array
    {
        $porEmpresa = fn (Builder $q, int $e) => $q->where('empresa_id', $e);

        return [
            'empresas' => ['modo' => 'incremental', 'filtro' => fn (Builder $q, int $e) => $q->where('id', $e)],
            'empresa_configuracion' => ['modo' => 'incremental', 'filtro' => $porEmpresa,
                'excluir' => ['dgii_api_key', 'certificado_path', 'certificado_password', 'correo_clave']],
            'empresa_modulos' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'sucursales' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'localidades' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            // Las áreas de comanda no viajan: el restaurante todavía no trabaja sin internet.
            'categorias' => ['modo' => 'incremental', 'filtro' => $porEmpresa, 'excluir' => ['area_comanda_id']],
            'productos' => ['modo' => 'incremental', 'filtro' => $porEmpresa, 'excluir' => ['area_comanda_id']],
            'producto_presentaciones' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'stock_localidades' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'lista_precios' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'lista_precio_producto' => ['modo' => 'incremental',
                'filtro' => fn (Builder $q, int $e) => $q->whereIn('lista_precio_id', fn ($s) => $s->select('id')->from('lista_precios')->where('empresa_id', $e))],
            'clientes' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'descuentos' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'promociones' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'promocion_producto' => ['modo' => 'incremental',
                'filtro' => fn (Builder $q, int $e) => $q->whereIn('promocion_id', fn ($s) => $s->select('id')->from('promociones')->where('empresa_id', $e))],
            'impresoras' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'cajas' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            'users' => ['modo' => 'incremental', 'filtro' => $porEmpresa, 'excluir' => ['remember_token']],
            'roles' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
            // Cajas abiertas (y las cerradas recientes): si se va el internet, se sigue vendiendo
            // en la misma caja que se abrió en el VPS.
            'arqueos_caja' => ['modo' => 'incremental',
                'filtro' => fn (Builder $q, int $e) => $q->where('empresa_id', $e)
                    ->where(fn ($w) => $w->where('estado', 'abierto')->orWhere('updated_at', '>=', now()->subDays(3)))],
            'permissions' => ['modo' => 'incremental', 'filtro' => fn (Builder $q, int $e) => $q],
            'role_has_permissions' => ['modo' => 'completa', 'clave' => ['permission_id', 'role_id'],
                'filtro' => fn (Builder $q, int $e) => $q->whereIn('role_id', fn ($s) => $s->select('id')->from('roles')->where('empresa_id', $e))],
            'model_has_roles' => ['modo' => 'completa', 'clave' => ['role_id', 'model_type', 'model_id', 'empresa_id'], 'filtro' => $porEmpresa],
            'secuencias_ncf' => ['modo' => 'incremental', 'filtro' => $porEmpresa],
        ];
    }

    /** @return list<string> */
    public static function nombres(): array
    {
        return array_keys(self::definicion());
    }
}
