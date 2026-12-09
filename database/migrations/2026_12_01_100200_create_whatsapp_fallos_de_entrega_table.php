<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión entrega-real-compromisos (1/12/2026): registro de los fallos de entrega que Meta informa por webhook, uno por
 * mensaje (canal + id), de leads y de soporte juntos. Sirve para detectar «varios fallos seguidos con el mismo código»
 * (una cuenta caída) y avisar UNA vez, no una por mensaje.
 *
 * 🔴 Sin claves foráneas, strings acotados, índices de nombre corto.
 */
class CreateWhatsappFallosDeEntregaTable extends Migration
{
    /**
     * Crea la tabla `whatsapp_fallos_de_entrega`.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('whatsapp_fallos_de_entrega')) {
            return;
        }

        Schema::create('whatsapp_fallos_de_entrega', function (Blueprint $table) {
            $table->bigIncrements('id');

            // lead | soporte, y el id del mensaje en su tabla.
            $table->string('canal', 10);
            $table->unsignedBigInteger('mensaje_id');

            // Código de Meta (null si no se pudo extraer) y el motivo legible, sin href ni datos personales.
            $table->unsignedInteger('codigo')->nullable();
            $table->string('motivo', 500)->nullable();

            // Cuándo se registró el fallo.
            $table->dateTime('ocurrido_at');
            $table->timestamps();

            $table->index(['canal', 'mensaje_id'], 'wfe_msg_idx');
            $table->index(['codigo', 'ocurrido_at'], 'wfe_cod_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('whatsapp_fallos_de_entrega');
    }
}
