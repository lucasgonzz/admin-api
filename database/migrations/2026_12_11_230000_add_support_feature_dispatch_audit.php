<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddSupportFeatureDispatchAudit extends Migration
{
    /** Guarda las referencias firmes del pedido y el estado de su aviso interno. */
    public function up(): void
    {
        Schema::table('support_codex_missions', function (Blueprint $table) {
            $table->unsignedBigInteger('origin_message_id')->nullable();
            $table->unsignedBigInteger('escalation_operation_id')->nullable();
        });

        Schema::create('support_feature_dispatch_audits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('support_codex_mission_id')->unique('support_feature_audit_mission_unique');
            $table->unsignedBigInteger('first_message_id');
            $table->unsignedBigInteger('last_message_id');
            $table->string('status', 20)->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });
    }

    /** Retira la tabla y las referencias de auditoría de la misión. */
    public function down(): void
    {
        Schema::dropIfExists('support_feature_dispatch_audits');
        Schema::table('support_codex_missions', function (Blueprint $table) {
            $table->dropColumn(['origin_message_id', 'escalation_operation_id']);
        });
    }
}
