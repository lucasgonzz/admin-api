<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Borrado lógico de los diagnósticos web (misión diagnosticos-conversacion-sugerencia, Lucas 17/12/2026).
 *
 * Agrega a `lead_cuestionarios` cuándo se eliminó (`eliminado_at`, nulo = vigente) y qué admin lo eliminó (`eliminado_por_admin_id`). La fila se conserva
 * para poder restaurarla y para no perder la medición de la campaña; el modelo `LeadCuestionario` la oculta con SoftDeletes.
 *
 * Sin foreign keys, índice de nombre corto y columnas nuevas nulas (compatible hacia atrás: el código viejo no las mira).
 */
class AddEliminadoToLeadCuestionariosTable extends Migration
{
    /**
     * Agrega las dos columnas y el índice de `eliminado_at`.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lead_cuestionarios', function (Blueprint $table) {
            // Cuándo se eliminó el diagnóstico (nulo = sigue vigente).
            $table->dateTime('eliminado_at')->nullable();
            // Admin que lo eliminó (sin foreign key, como el resto de las tablas nuevas).
            $table->unsignedBigInteger('eliminado_por_admin_id')->nullable();

            $table->index('eliminado_at', 'lcu_eliminado_idx');
        });
    }

    /**
     * Quita el índice y las dos columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('lead_cuestionarios', function (Blueprint $table) {
            $table->dropIndex('lcu_eliminado_idx');
            $table->dropColumn(['eliminado_at', 'eliminado_por_admin_id']);
        });
    }
}
