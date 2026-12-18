<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índice de `leads.fuera_del_embudo_motivo` (misión diagnostico-embudo-propio, unidad U2, Lucas 18/12/2026).
 *
 * El módulo Leads ahora excluye a los leads del embudo propio del diagnóstico (`fuera_del_embudo_motivo = diagnostico_web`) en la bandeja, las tarjetas
 * y los contadores: esa condición corre en cada consulta, así que la columna necesita su índice. Sin foreign keys y de nombre corto.
 */
class AddFueraDelEmbudoIndexToLeadsTable extends Migration
{
    /**
     * Agrega el índice.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->index('fuera_del_embudo_motivo', 'lea_fuera_embudo_idx');
        });
    }

    /**
     * Quita el índice.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex('lea_fuera_embudo_idx');
        });
    }
}
