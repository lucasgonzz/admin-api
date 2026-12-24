<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La orden de Lucas de mandar a mano un envío que no salió (misión diagnostico-boton-reenviar, «Enviar estos mensajes»).
 *
 * `forzado_at` no nulo = «Lucas ordenó mandarlo»: el worker lo recibe aunque el interruptor del primer contacto esté apagado o ya haya una
 * charla con el lead, y el reintento por `fallo` conserva la orden. `forzado_por_admin_id` es el rastro de quién la dio. Las dos son nulas en todos
 * los envíos anteriores y en los que salen por las reglas automáticas. Sin FK ni índice.
 */
class AddForzadoToWhatsappWebEnviosTable extends Migration
{
    /**
     * Agrega las dos columnas (si faltan).
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('whatsapp_web_envios', 'forzado_at')) {
            Schema::table('whatsapp_web_envios', function (Blueprint $table) {
                // Cuándo ordenó Lucas mandarlo a mano; null = sale sólo por las reglas automáticas.
                $table->dateTime('forzado_at')->nullable();
            });
        }

        if (! Schema::hasColumn('whatsapp_web_envios', 'forzado_por_admin_id')) {
            Schema::table('whatsapp_web_envios', function (Blueprint $table) {
                // Admin humano que dio la orden.
                $table->unsignedBigInteger('forzado_por_admin_id')->nullable();
            });
        }
    }

    /**
     * Quita las dos columnas.
     *
     * @return void
     */
    public function down()
    {
        foreach (['forzado_at', 'forzado_por_admin_id'] as $columna) {
            if (Schema::hasColumn('whatsapp_web_envios', $columna)) {
                Schema::table('whatsapp_web_envios', function (Blueprint $table) use ($columna) {
                    $table->dropColumn($columna);
                });
            }
        }
    }
}
