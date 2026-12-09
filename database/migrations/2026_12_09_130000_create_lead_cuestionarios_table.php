<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las respuestas del cuestionario de comerciocity.com/diagnostico (misión formulario-calificacion-leads, 9/12/2026).
 *
 * Una fila por cada vez que alguien completa el formulario, tenga o no lead: un descalificado NO crea lead (queda sólo esta fila, para
 * medir) y un lead puede contestar más de una vez. Por eso no son columnas de `leads`.
 *
 * Sin foreign keys (`lead_id` es un número suelto), índices de nombre corto y strings indexados con largo acotado.
 */
class CreateLeadCuestionariosTable extends Migration
{
    /**
     * Crea la tabla.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('lead_cuestionarios', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* Identificador público (uuid v4) que viaja a la landing para pedir turnos y reservar. */
            $table->string('uuid', 36)->index('lcu_uuid_idx');
            /* Lead al que quedó vinculado: nulo en un descalificado sin lead previo. */
            $table->unsignedBigInteger('lead_id')->nullable()->index('lcu_lead_idx');
            /* Versión del cuestionario (para cuando cambien las preguntas). */
            $table->string('version', 10)->default('v1');
            /* Las seis respuestas, con los slugs del contrato con la landing. */
            $table->json('respuestas');
            /* Lo que calculó el servidor: calificado, tibio o descalificado, y por qué (presupuesto, solo_yo, plazo). */
            $table->string('resultado', 20)->index('lcu_resultado_idx');
            $table->string('motivo', 40)->nullable();

            /* Contacto tal como lo escribió la persona (el teléfono ya normalizado). */
            $table->string('nombre', 80);
            $table->string('negocio', 120);
            $table->string('telefono', 30)->index('lcu_tel_idx');
            $table->string('email', 120)->nullable();

            /* UTM e ids de Meta de la URL del anuncio. */
            $table->json('atribucion')->nullable();
            /* true si el correo estaba en la lista de ensayos: no ensucia las métricas ni la campaña. */
            $table->boolean('ensayo')->default(false);

            /* La videollamada con Lucas, si el calificado reservó. */
            $table->string('reunion_estado', 20)->nullable();
            $table->dateTime('reunion_inicio')->nullable();
            $table->string('reunion_texto', 80)->nullable();
            $table->string('reunion_meet_url', 255)->nullable();
            $table->timestamp('reunion_reservada_at')->nullable();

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
        Schema::dropIfExists('lead_cuestionarios');
    }
}
