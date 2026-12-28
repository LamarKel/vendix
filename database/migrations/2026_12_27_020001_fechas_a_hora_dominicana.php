<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La aplicación pasó de UTC a la hora de República Dominicana (config/app.php). Las columnas de fecha
 * y hora no guardan zona: lo ya guardado está en UTC y aquí pasa a hora local (4 horas menos), para que
 * una venta de las 9:00 p. m. diga 9:00 p. m. y quede en su día.
 *
 * Excepciones, porque ya estaban en hora local o porque así se declararon:
 *  - Fecha de compras, pedidos y devoluciones: el usuario pudo escribirla a mano. Solo se convierte la
 *    que quedó con la hora del sistema (pegada a su created_at).
 *  - Fecha de firma del e-CF: según el proveedor llega en UTC o en hora local; se distingue por el envío.
 *  - Un e-CF ya enviado conserva el DÍA que se le declaró a la DGII (FechaEmision).
 *
 * No depende de la configuración cargada (al actualizar puede haber una vieja en caché). Sin vuelta
 * atrás automática: se restaura el respaldo.
 */
return new class extends Migration
{
    private const ZONA = 'America/Santo_Domingo';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $columnas = DB::select(
            "SELECT c.table_name AS tabla, c.column_name AS columna FROM information_schema.columns c
             JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
             WHERE c.table_schema = current_schema() AND c.data_type = 'timestamp without time zone'
             ORDER BY c.table_name, c.ordinal_position"
        );

        // Un solo UPDATE por tabla: las condiciones ven los valores originales de las demás columnas.
        foreach (collect($columnas)->groupBy('tabla') as $tabla => $grupo) {
            $cambios = $grupo->map(fn (object $c) => "\"{$c->columna}\" = ".$this->expresion($tabla, $c->columna))->implode(', ');
            DB::statement("UPDATE \"{$tabla}\" SET {$cambios}");
        }

        // La deuda de una venta nocturna nacía con la fecha del día siguiente.
        DB::statement(
            "UPDATE cuentas_por_cobrar c SET fecha_emision = v.fecha::date FROM ventas v
             WHERE v.id = c.venta_id AND c.fecha_emision = (v.fecha + interval '4 hours')::date AND c.fecha_emision <> v.fecha::date"
        );

        // PC de respaldo: su marca de "hasta aquí copié" está en UTC. Sin ella vuelve a copiar todo.
        DB::table('respaldo_cursores')->delete();
    }

    public function down(): void
    {
        throw new RuntimeException('Esta migración no se revierte: restaura el respaldo de la base de datos.');
    }

    private function expresion(string $tabla, string $columna): string
    {
        $local = $this->local($columna);

        return match ("{$tabla}.{$columna}") {
            'compras.fecha', 'pedidos_compra.fecha', 'devoluciones_compra.fecha' => "CASE WHEN fecha BETWEEN created_at - interval '3 hours' AND created_at + interval '5 minutes' THEN {$local} ELSE fecha END",
            'ventas.ecf_fecha_firma' => "CASE WHEN ecf_fecha_firma > COALESCE(ecf_enviado_en, created_at) - interval '2 hours' THEN {$local} ELSE ecf_fecha_firma END",
            'ventas.fecha' => "CASE WHEN ecf_enviado_en IS NOT NULL THEN GREATEST({$local}, date_trunc('day', fecha)) ELSE {$local} END",
            default => $local,
        };
    }

    private function local(string $columna): string
    {
        return "((\"{$columna}\" AT TIME ZONE 'UTC') AT TIME ZONE '".self::ZONA."')";
    }
};
