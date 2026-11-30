<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles (U3): el motivo de la escalada vive en el lead.
 *
 * Hasta hoy el motivo de `requiere_intervencion_humana` sólo estaba en la tarea de alerta. Para que la bandeja de Lucas pinte al
 * lead escalado en rojo, con su motivo, y para que el agente sepa qué tema ya está derivado a una persona, el motivo se guarda en
 * el lead. Nulo = sin escalada (o escalada anterior a esta columna).
 */
class AddIntervencionMotivoToLeadsTable extends Migration
{
    /**
     * Agrega la columna nullable (sin índice, sin FK).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('intervencion_motivo', 255)->nullable();
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('intervencion_motivo');
        });
    }
}
