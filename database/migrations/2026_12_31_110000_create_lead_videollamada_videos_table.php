<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Videos de las videollamadas que graba el bot de Recall (misión videollamada-grabar-video): una fila por grabación de cada bot. Sin claves foráneas
 * (el borrado junto con el lead lo hace {@see \App\Services\VideoDeVideollamadaService::borrar_del_lead()}) y sin columnas text/json.
 */
class CreateLeadVideollamadaVideosTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::create('lead_videollamada_videos', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('lead_id')->nullable()->index('lvv_lead_idx');
            $table->unsignedBigInteger('lead_call_id')->nullable()->index('lvv_call_idx');
            $table->unsignedBigInteger('diagnostico_grabacion_id')->nullable()->index('lvv_grabacion_idx');
            /* `llamada` (del closer) o `diagnostico` (videollamada del diagnóstico web). */
            $table->string('origen', 20);
            $table->string('recall_bot_id', 80)->index('lvv_bot_idx');
            $table->string('recall_recording_id', 80)->nullable()->unique('lvv_recording_unique');
            $table->string('estado', 20)->default('esperando')->index('lvv_estado_idx');
            /* `pendiente` / `guardada` / `sin_texto` / `no_aplica` (el diagnóstico guarda su transcripción por su propio circuito). */
            $table->string('transcripcion_estado', 20)->default('pendiente');
            $table->string('error', 255)->nullable();
            /* Cada fila recuerda en qué disco quedó su archivo: cambiar la configuración no rompe los videos viejos. */
            $table->string('disco', 30)->nullable();
            $table->string('ruta', 255)->nullable();
            $table->unsignedBigInteger('bytes')->nullable();
            $table->unsignedInteger('duracion_segundos')->nullable();
            $table->dateTime('esperar_desde')->nullable();
            $table->dateTime('grabado_at')->nullable();
            $table->dateTime('vence_at')->nullable();
            $table->dateTime('proximo_intento_at')->nullable();
            $table->dateTime('encolado_at')->nullable();
            $table->dateTime('tomada_at')->nullable();
            $table->dateTime('listo_at')->nullable();
            /* `intentos` = descargas que fallaron; `intento` = ficha del job de descarga vigente. */
            $table->unsignedInteger('intentos')->default(0);
            $table->unsignedInteger('intento')->default(0);
            $table->timestamps();
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('lead_videollamada_videos');
    }
}
