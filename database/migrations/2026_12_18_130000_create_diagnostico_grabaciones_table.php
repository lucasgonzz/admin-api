<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Grabaciones de la videollamada de un diagnóstico (misión diagnostico-embudo-propio, unidad U4, Lucas 18/12/2026).
 *
 * Una fila por cada vez que Lucas manda el bot de Recall a la videollamada de un diagnóstico: guarda el bot, el estado (`programado`, `en_la_llamada`,
 * `procesando`, `lista`, `error`), la transcripción formateada y el resumen. NO usa `lead_calls`: una llamada del closer dispara efectos (socios sugeridos,
 * aviso al equipo, estado `closer_activo`, tablero) que el diagnóstico no quiere.
 *
 * Sin foreign keys, índices de nombre corto y todo con default o nulo.
 */
class CreateDiagnosticoGrabacionesTable extends Migration
{
    /**
     * Crea la tabla.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('diagnostico_grabaciones', function (Blueprint $table) {
            $table->bigIncrements('id');
            // Diagnóstico al que pertenece la videollamada (sin foreign key).
            $table->unsignedBigInteger('lead_cuestionario_id');
            // Lead del diagnóstico al momento de mandar el bot (nulo si no tenía).
            $table->unsignedBigInteger('lead_id')->nullable();
            // Link de la videollamada al que se mandó el bot.
            $table->string('meet_url', 255);
            // Id del bot en Recall (nulo mientras no se dio de alta o si el alta falló).
            $table->string('recall_bot_id', 80)->nullable();
            // programado | en_la_llamada | procesando | lista | error.
            $table->string('estado', 20)->default('programado');
            // Motivo si quedó en error.
            $table->string('error', 255)->nullable();
            // Cuándo entra el bot si se lo programó para más adelante (nulo = entra ya).
            $table->dateTime('join_at')->nullable();
            // Transcripción ya formateada («Speaker: texto»).
            $table->longText('transcripcion')->nullable();
            // Resumen estructurado que armó la IA.
            $table->json('resumen')->nullable();
            // Cuándo quedó lista.
            $table->dateTime('terminada_at')->nullable();
            // Admin que mandó el bot.
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->timestamps();

            $table->index('lead_cuestionario_id', 'dgr_cuest_idx');
            $table->index('lead_id', 'dgr_lead_idx');
            $table->index('recall_bot_id', 'dgr_bot_idx');
            $table->index('estado', 'dgr_estado_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('diagnostico_grabaciones');
    }
}
