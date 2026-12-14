<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddFeatureDispatchKeyToSupportCodexMissions extends Migration
{
    /** Distingue la preparación del encargo de cualquier operación de mensajes. */
    public function up(): void
    {
        Schema::table('support_codex_missions', function (Blueprint $table) {
            $table->string('feature_dispatch_key', 120)->nullable();
            $table->unique(['support_ticket_id', 'feature_dispatch_key'], 'support_feature_dispatch_key_unique');
        });
    }

    /** Retira únicamente los datos de identidad de este carril. */
    public function down(): void
    {
        Schema::table('support_codex_missions', function (Blueprint $table) {
            $table->dropUnique('support_feature_dispatch_key_unique');
            $table->dropColumn('feature_dispatch_key');
        });
    }
}
