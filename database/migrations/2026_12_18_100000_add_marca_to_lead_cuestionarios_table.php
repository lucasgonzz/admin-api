<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marca manual de los diagnósticos web y «tuvo reunión» (misión diagnostico-embudo-propio, unidad U1, Lucas 18/12/2026).
 *
 * Agrega a `lead_cuestionarios`:
 *  - `marca` (`bueno` | `no_sirve` | nulo = «Nuevo»), cuándo se puso (`marca_at`) y qué admin la puso (`marca_por_admin_id`);
 *  - `reunion_realizada_at` (cuándo se dio por realizada la reunión; nulo = no) y qué admin lo marcó.
 *
 * Sin foreign keys, índice de nombre corto y columnas nuevas nulas (compatible hacia atrás: el código viejo no las mira).
 */
class AddMarcaToLeadCuestionariosTable extends Migration
{
    /**
     * Agrega las columnas y el índice de `marca`.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lead_cuestionarios', function (Blueprint $table) {
            // Marca manual de Lucas: `bueno`, `no_sirve` o nulo (el diagnóstico está en «Nuevos»).
            $table->string('marca', 20)->nullable();
            // Cuándo se puso la marca.
            $table->dateTime('marca_at')->nullable();
            // Admin que puso la marca (sin foreign key, como el resto de las tablas nuevas).
            $table->unsignedBigInteger('marca_por_admin_id')->nullable();
            // Cuándo se dio por realizada la reunión con el lead (nulo = no se dio por realizada).
            $table->dateTime('reunion_realizada_at')->nullable();
            // Admin que marcó la reunión como realizada.
            $table->unsignedBigInteger('reunion_realizada_por_admin_id')->nullable();

            $table->index('marca', 'lcu_marca_idx');
        });
    }

    /**
     * Quita el índice y las columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('lead_cuestionarios', function (Blueprint $table) {
            $table->dropIndex('lcu_marca_idx');
            $table->dropColumn(['marca', 'marca_at', 'marca_por_admin_id', 'reunion_realizada_at', 'reunion_realizada_por_admin_id']);
        });
    }
}
