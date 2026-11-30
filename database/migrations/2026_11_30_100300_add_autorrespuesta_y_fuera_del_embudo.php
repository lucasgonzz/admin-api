<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles (U7): dos columnas para sacar el ruido del embudo de ventas.
 *
 *  - `lead_messages.es_autorrespuesta`: el mensaje entrante es la respuesta automática de un comercio (contestador, «gracias por
 *    escribirnos»). No se contesta y no cuenta como que el lead respondió.
 *  - `leads.fuera_del_embudo_motivo`: el lead no es de ventas (hoy, `cliente_soporte`: un cliente con un reclamo de soporte que
 *    escribió al número de ventas). Frena los seguimientos de venta.
 *
 * Las dos con default, sin índices ni FK.
 */
class AddAutorrespuestaYFueraDelEmbudo extends Migration
{
    /**
     * Agrega las columnas.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lead_messages', function (Blueprint $table) {
            // 1 = el entrante es una autorrespuesta automática de un comercio.
            $table->boolean('es_autorrespuesta')->default(false);
        });

        Schema::table('leads', function (Blueprint $table) {
            // Motivo por el que el lead salió del embudo de ventas (nulo = sigue en el embudo).
            $table->string('fuera_del_embudo_motivo', 40)->nullable();
        });
    }

    /**
     * Quita las columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('lead_messages', function (Blueprint $table) {
            $table->dropColumn('es_autorrespuesta');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('fuera_del_embudo_motivo');
        });
    }
}
