<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega a los mensajes del número personal quién los mandó desde el panel (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Aditiva y nullable: los envíos de los agentes y los ecos de la app quedan en null, como hasta hoy. Sin índice ni clave foránea.
 */
class AddEnviadoPorAdminIdToWhatsappPersonalMessages extends Migration
{
    /**
     * Agrega la columna.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('whatsapp_personal_messages', 'enviado_por_admin_id')) {
            Schema::table('whatsapp_personal_messages', function (Blueprint $table) {
                /* Admin humano que lo mandó desde la conversación del diagnóstico (null: agente, eco de la app o entrante). */
                $table->unsignedBigInteger('enviado_por_admin_id')->nullable();
            });
        }
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('whatsapp_personal_messages', 'enviado_por_admin_id')) {
            Schema::table('whatsapp_personal_messages', function (Blueprint $table) {
                $table->dropColumn('enviado_por_admin_id');
            });
        }
    }
}
