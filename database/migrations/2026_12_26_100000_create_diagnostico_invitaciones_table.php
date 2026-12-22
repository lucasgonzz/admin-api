<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invitaciones por mail a la reunión de un diagnóstico (misión invitacion-reunion-diagnostico, 21/12/2026): el historial de lo que Lucas mandó
 * (a qué mail, para cuándo, con qué sala, si salió) y el candado contra el doble clic (`op`). Sin FK, como el resto del admin.
 */
class CreateDiagnosticoInvitacionesTable extends Migration
{
    /**
     * Crea la tabla.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('diagnostico_invitaciones', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('lead_cuestionario_id');
            /* Copia del lead del cuestionario al momento de enviar (puede no haber). */
            $table->unsignedBigInteger('lead_id')->nullable();
            /* Id de la operación que manda la SPA: un doble clic repite la `op` y no manda dos mails. */
            $table->string('op', 80);
            $table->string('estado', 20)->default('enviando');
            $table->string('email', 190);
            $table->string('nombre', 80)->nullable();
            $table->string('negocio', 120)->nullable();
            /* Inicio de la reunión en hora de Argentina. */
            $table->dateTime('reunion_inicio');
            $table->unsignedSmallInteger('duracion_minutos')->default(60);
            $table->string('meet_url', 255)->nullable();
            /* `google` (se creó al enviar), `pegada` (la pegó Lucas) o `existente` (ya estaba guardada). */
            $table->string('sala_origen', 20)->nullable();
            $table->string('google_event_id', 255)->nullable();
            /* Admin dueño del calendario donde está ese evento. */
            $table->unsignedBigInteger('calendar_admin_id')->nullable();
            $table->string('error', 255)->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->dateTime('enviada_at')->nullable();
            $table->timestamps();

            $table->index('lead_cuestionario_id', 'din_cuest_idx');
            $table->unique('op', 'din_op_uq');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('diagnostico_invitaciones');
    }
}
