<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles (U6): la franja horaria que pidió el lead para el contacto.
 *
 * «Llamame el viernes después de las 16» guarda `hora_desde = 16:00`; «llamame hoy hasta la 1» guarda `hora_hasta = 13:00`.
 * Formato HH:MM. Nulo = el lead no pidió esa punta de la franja.
 */
class AddFranjaToLeadCompromisosTable extends Migration
{
    /**
     * Agrega las dos columnas nullable (sin índice, sin FK).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lead_compromisos', function (Blueprint $table) {
            // Hora «desde» que pidió el lead (HH:MM), o nulo.
            $table->string('hora_desde', 5)->nullable();

            // Hora «hasta» (tope) que pidió el lead (HH:MM), o nulo.
            $table->string('hora_hasta', 5)->nullable();
        });
    }

    /**
     * Quita las columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('lead_compromisos', function (Blueprint $table) {
            $table->dropColumn(['hora_desde', 'hora_hasta']);
        });
    }
}
