<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desde qué versión de ecommerce partió cada corrida (misión aviso-actualizacion-tienda, 10/12/2026): es lo que
 * permite no avisarle al dueño un arreglo que su tienda ya tenía. Null en las corridas anteriores a esta columna y
 * cuando la tienda no tenía versión registrada.
 *
 * `notice_pending_at`: la corrida terminó bien y su aviso al dueño todavía no se terminó de evaluar. Mientras esté
 * cargado, lo que esa corrida instaló NO cuenta como "ya lo tenía" para la siguiente. Null en todo lo anterior.
 */
class AddFromVersionToClientEcommerceInstallationsTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::table('client_ecommerce_installations', function (Blueprint $table) {
            $table->unsignedBigInteger('from_ecommerce_version_id')->nullable();
            $table->timestamp('notice_pending_at')->nullable();
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('client_ecommerce_installations', function (Blueprint $table) {
            $table->dropColumn(['from_ecommerce_version_id', 'notice_pending_at']);
        });
    }
}
