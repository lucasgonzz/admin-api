<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sugerencias de respuesta para quien contestó el primer contacto del diagnóstico web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Cada fila es una propuesta de DeepSeek (1 a 5 burbujas) que Lucas edita, manda o descarta desde la conversación del diagnóstico. Nunca se
 * envía sola. Sin claves foráneas: `lead_cuestionario_id`, `responde_a_mensaje_id` y los ids de admin son enteros sueltos.
 */
class CreateDiagnosticoSugerenciasTable extends Migration
{
    /**
     * Crea la tabla.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('diagnostico_sugerencias', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* Diagnóstico y chat al que pertenece (teléfono normalizado `+549…`). */
            $table->unsignedBigInteger('lead_cuestionario_id')->nullable()->index('dsu_cuest_idx');
            $table->string('chat_telefono', 32)->index('dsu_tel_idx');
            /* Mensaje entrante (`whatsapp_personal_messages.id`) al que responde: evita sugerir dos veces sobre el mismo. */
            $table->unsignedBigInteger('responde_a_mensaje_id')->nullable()->index('dsu_msg_idx');

            /* `automatica` (la generó el comando de cada minuto) o `manual` (Lucas la pidió). */
            $table->string('origen', 20)->default('automatica');
            /* generando, lista, enviada, descartada, reemplazada o fallida. */
            $table->string('estado', 20)->default('lista');

            /* Lo que propone la IA, su razonamiento y los avisos que detectó el servidor (precio fuera de lista, prueba gratuita…). */
            $table->json('burbujas')->nullable();
            $table->text('razonamiento')->nullable();
            $table->json('advertencias')->nullable();
            $table->string('modelo', 60)->nullable();
            $table->string('error', 255)->nullable();

            /* Quién la pidió y quién la resolvió (admins humanos), y lo que finalmente se mandó (ya editado). */
            $table->unsignedBigInteger('pedida_por_admin_id')->nullable();
            $table->unsignedBigInteger('decidida_por_admin_id')->nullable();
            $table->dateTime('decidida_at')->nullable();
            $table->json('burbujas_enviadas')->nullable();

            /* Cuándo se avisó por push: una sola vez por sugerencia. */
            $table->dateTime('push_enviado_at')->nullable();

            $table->timestamps();
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('diagnostico_sugerencias');
    }
}
