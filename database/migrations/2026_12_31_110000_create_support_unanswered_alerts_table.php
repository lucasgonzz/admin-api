<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de los avisos por mensajes de soporte sin respuesta (misión aviso-soporte-sin-respuesta).
 *
 * Hay una fila por tanda de mensajes sin contestar. El índice único sobre `first_message_id` es lo
 * que garantiza un solo aviso por tanda, aunque dos corridas se pisen. Sin foreign keys.
 */
class CreateSupportUnansweredAlertsTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::create('support_unanswered_alerts', function (Blueprint $table) {
            $table->id();
            // Ticket de la tanda.
            $table->unsignedBigInteger('support_ticket_id')->index('sua_ticket_idx');
            // Primer mensaje sin contestar: identifica la tanda.
            $table->unsignedBigInteger('first_message_id')->unique('sua_first_msg_uq');
            // Comienzo de la espera (created_at de ese mensaje).
            $table->dateTime('waiting_since');
            // Intentos fallidos de WhatsApp y cuándo toca el próximo.
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            // Reserva de la corrida que está mandando, para no sostener un lock durante la red.
            $table->dateTime('processing_until')->nullable();
            // Cierre de la tanda y canal por el que se avisó.
            $table->dateTime('notified_at')->nullable();
            $table->string('channel', 20)->nullable();
            // wamid aceptados por Meta, para reconocer un rechazo posterior en el webhook.
            $table->text('whatsapp_message_ids')->nullable();
            $table->dateTime('whatsapp_failed_at')->nullable();
            $table->dateTime('pushed_at')->nullable();
            $table->dateTime('emailed_at')->nullable();
            $table->string('last_error', 500)->nullable();
            // Última respuesta caída ya cubierta por un aviso: cada una reabre la tanda una sola vez.
            $table->unsignedBigInteger('last_failed_reply_id')->default(0);
            $table->timestamps();
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('support_unanswered_alerts');
    }
}
