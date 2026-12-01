<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión entrega-real-compromisos, etapa B (1/12/2026): el carril de soporte también guarda el motivo del fallo de Meta.
 *
 * Hasta hoy el webhook de soporte sólo registraba en el log que un mensaje había fallado: en la base no quedaba ni el código
 * (131042, problema de pago de la cuenta) ni el título. `whatsapp_send_error` es el mismo campo que ya tiene `lead_messages`.
 * Es texto del estilo «Código 131042 — Business eligibility payment issue»: nunca el href de Meta ni teléfonos.
 *
 * 🔴 Reglas de migraciones de admin-api: sin claves foráneas, nullable (no se vuelve obligatoria de golpe).
 */
class AddWhatsappSendErrorToSupportMessagesTable extends Migration
{
    /**
     * Agrega la columna del motivo del fallo de entrega.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasColumn('support_messages', 'whatsapp_send_error')) {
            return;
        }

        Schema::table('support_messages', function (Blueprint $table) {
            // Motivo de Meta del fallo de entrega (código + título), sin href ni datos personales.
            $table->text('whatsapp_send_error')->nullable();
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        if (! Schema::hasColumn('support_messages', 'whatsapp_send_error')) {
            return;
        }

        Schema::table('support_messages', function (Blueprint $table) {
            $table->dropColumn('whatsapp_send_error');
        });
    }
}
