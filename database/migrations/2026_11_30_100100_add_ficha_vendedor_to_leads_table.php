<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles (U5): la ficha que Martín le deja a Juan.
 *
 * JSON con lo que Juan necesita para llamar sin repreguntar: `dolor`, `horario_pedido`, `cotizado`, `prometido` y `motivo_interes`.
 * Nulo = Martín todavía no dejó nada.
 */
class AddFichaVendedorToLeadsTable extends Migration
{
    /**
     * Agrega la columna nullable (sin índice, sin FK).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->json('ficha_vendedor')->nullable();
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('ficha_vendedor');
        });
    }
}
