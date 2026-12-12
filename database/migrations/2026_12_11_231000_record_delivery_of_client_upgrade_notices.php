<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class RecordDeliveryOfClientUpgradeNotices extends Migration
{
    /** Guarda por separado el intento y los recibos reales del WhatsApp. */
    public function up(): void
    {
        Schema::table('client_upgrade_notices', function (Blueprint $table) {
            $table->string('whatsapp_delivery_status', 24)->nullable();
            $table->string('whatsapp_attempt_channel', 12)->nullable();
            $table->index('whatsapp_message_id', 'cun_whatsapp_message_idx');
        });
    }

    /** Revierte los campos del seguimiento de entrega. */
    public function down(): void
    {
        Schema::table('client_upgrade_notices', function (Blueprint $table) {
            $table->dropIndex('cun_whatsapp_message_idx');
            $table->dropColumn(['whatsapp_delivery_status', 'whatsapp_attempt_channel']);
        });
    }
}
