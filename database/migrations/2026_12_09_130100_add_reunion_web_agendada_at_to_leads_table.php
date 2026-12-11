<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca de que el lead reservó la videollamada con Lucas desde el resultado del diagnóstico web (misión formulario-calificacion-leads).
 *
 * Es lo que hace alcanzar el evento `Schedule` de Meta en el canal web: un lead calificado por el diagnóstico no pasa por «demo agendada»,
 * así que el estado solo no lo dice. Nullable y sin default: los leads existentes no cambian.
 */
class AddReunionWebAgendadaAtToLeadsTable extends Migration
{
    /**
     * Agrega la columna.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('reunion_web_agendada_at')->nullable();
        });
    }

    /**
     * Saca la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('reunion_web_agendada_at');
        });
    }
}
