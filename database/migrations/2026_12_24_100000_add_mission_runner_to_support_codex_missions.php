<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión soporte-modal-misiones: guarda quién desarrolla cada misión de soporte (Claude Code o Codex).
 *
 * Sin claves foráneas ni índices; la columna es opcional (null = no se informó: el panel lo infiere del
 * seguimiento o del hilo, pero el admin no inventa un corredor en la base).
 */
class AddMissionRunnerToSupportCodexMissions extends Migration
{
    /**
     * Agrega `mission_runner` a `support_codex_missions`.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('support_codex_missions', function (Blueprint $table) {
            // Quién la desarrolla: claude_code | codex (null = no informado).
            $table->string('mission_runner', 20)->nullable();
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('support_codex_missions', function (Blueprint $table) {
            $table->dropColumn('mission_runner');
        });
    }
}
