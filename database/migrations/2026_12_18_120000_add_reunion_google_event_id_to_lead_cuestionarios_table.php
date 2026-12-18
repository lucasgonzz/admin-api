<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Evento de Google Calendar de la reunión de un diagnóstico (misión diagnostico-embudo-propio, unidad U3, Lucas 18/12/2026).
 *
 * Agrega a `lead_cuestionarios` el id del evento que se creó al reservar la videollamada, para poder moverlo o borrarlo cuando Lucas edita la fecha
 * de la reunión. Las reservas anteriores no lo tienen (quedan en nulo: al editarlas se avisa que hay que mover el evento a mano).
 *
 * Sin foreign keys y columna nueva nula (compatible hacia atrás: el código viejo no la mira).
 */
class AddReunionGoogleEventIdToLeadCuestionariosTable extends Migration
{
    /**
     * Agrega la columna.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lead_cuestionarios', function (Blueprint $table) {
            // Id del evento de Google Calendar de la reunión (nulo = no hay evento vinculado).
            $table->string('reunion_google_event_id', 255)->nullable();
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('lead_cuestionarios', function (Blueprint $table) {
            $table->dropColumn('reunion_google_event_id');
        });
    }
}
