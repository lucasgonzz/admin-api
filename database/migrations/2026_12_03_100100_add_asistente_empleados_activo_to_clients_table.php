<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La casilla por negocio «Sus empleados también hablan con el asistente» (misión asistente-empleados,
 * 3/12/2026).
 *
 * 🔴 Nace ENCENDIDA (`default 1`), a diferencia de `asistente_whatsapp_activo` que nace apagada: acá la
 * casilla sirve para APAGAR la funcionalidad en un negocio puntual, no para activarla. `ADD COLUMN ...
 * DEFAULT 1` deja también a las filas que ya existían en 1, así que todos los clientes con el asistente
 * prendido atienden a sus empleados apenas se despliega.
 *
 * Sin FK y sin índice: sólo se lee junto con el cliente ya resuelto.
 */
class AddAsistenteEmpleadosActivoToClientsTable extends Migration
{
    /**
     * Agrega la columna de la casilla.
     *
     * El guard de `hasColumn` la vuelve idempotente: se puede correr sobre una base que ya la tiene.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('clients', 'asistente_empleados_activo')) {
            return;
        }

        Schema::table('clients', function (Blueprint $table) {
            // Los empleados del negocio hablan con el asistente por WhatsApp (encendida por defecto).
            $table->boolean('asistente_empleados_activo')->default(true);
        });
    }

    /**
     * Saca la columna de la casilla.
     *
     * @return void
     */
    public function down()
    {
        if (! Schema::hasColumn('clients', 'asistente_empleados_activo')) {
            return;
        }

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('asistente_empleados_activo');
        });
    }
}
