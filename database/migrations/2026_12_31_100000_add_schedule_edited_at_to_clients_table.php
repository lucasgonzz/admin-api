<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fecha de la última edición humana del horario comercial de cada cliente (misión
 * agente-empleados-horario-laboral).
 *
 * El negocio ahora también puede cargar su horario desde su propio sistema, así que las dos puntas
 * necesitan saber cuál edición es la más nueva: gana la última. No sirve `schedule_synced_at`, que
 * es la fecha del envío y no la de la edición.
 *
 * Los clientes que ya tienen horarios arrancan con la fecha más nueva de sus días; los que no tienen
 * ninguno quedan en null, que significa "nunca se editó" y hace que valga lo que mande empresa.
 */
class AddScheduleEditedAtToClientsTable extends Migration
{
    /**
     * Agrega la columna (si falta) y completa las fechas que estén vacías.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('clients', 'schedule_edited_at')) {
            Schema::table('clients', function (Blueprint $table) {
                // Última edición humana del horario, en la zona de la app. Null = nunca.
                $table->dateTime('schedule_edited_at')->nullable()->after('schedule_sync_message');
            });
        }

        // Query builder y no modelos: la migración no puede depender del código que venga después.
        $fechas = DB::table('client_schedule_days')
            ->select('client_id', DB::raw('MAX(COALESCE(updated_at, created_at)) as fecha'))
            ->groupBy('client_id')
            ->get();

        foreach ($fechas as $fila) {
            DB::table('clients')
                ->where('id', $fila->client_id)
                ->whereNull('schedule_edited_at')
                ->update(['schedule_edited_at' => $fila->fecha]);
        }
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('clients', 'schedule_edited_at')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->dropColumn('schedule_edited_at');
            });
        }
    }
}
