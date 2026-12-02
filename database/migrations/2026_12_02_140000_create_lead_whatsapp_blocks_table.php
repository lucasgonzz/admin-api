<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión `bloquear-numero-lead` (2/12/2026): números de WhatsApp que Lucas bloqueó desde la ficha de un lead para
 * no recibir más mensajes de esa persona en el número institucional.
 *
 * 🔴 La clave primaria es el teléfono CANÓNICO completo (E.164 con `+`), no el id del lead: el bloqueo es del
 * número y sobrevive a que la ficha se borre, se duplique o cambie de teléfono. Sin claves foráneas. La clave
 * primaria hace imposible duplicar la fila y permite `insertOrIgnore` idempotente.
 */
class CreateLeadWhatsappBlocksTable extends Migration
{
    /**
     * Crea la tabla `lead_whatsapp_blocks`.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('lead_whatsapp_blocks')) {
            return;
        }

        Schema::create('lead_whatsapp_blocks', function (Blueprint $table) {
            // Teléfono canónico bloqueado (`+` y hasta 15 dígitos de E.164).
            $table->string('phone', 20)->primary();

            // Cuándo se bloqueó.
            $table->timestamp('created_at')->nullable();
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('lead_whatsapp_blocks');
    }
}
