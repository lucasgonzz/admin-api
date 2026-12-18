<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión admin-mision-hecha-ticket: la misión de soporte guarda cuándo se mergeó su código y qué commits entraron.
 *
 * Sin claves foráneas ni índices; las dos columnas son opcionales (null = todavía no se mergeó).
 */
class AddMergedToSupportCodexMissions extends Migration
{
    /**
     * Agrega `merged_at` y `merged_commits` a `support_codex_missions`.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('support_codex_missions', function (Blueprint $table) {
            // Momento en que se registró el merge de la misión (null = sin merge registrado).
            $table->timestamp('merged_at')->nullable();
            // Commits mergeados por repositorio, p. ej. {"empresa-api": "<sha40>"}.
            $table->json('merged_commits')->nullable();
        });
    }

    /**
     * Quita las dos columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('support_codex_missions', function (Blueprint $table) {
            $table->dropColumn(['merged_at', 'merged_commits']);
        });
    }
}
