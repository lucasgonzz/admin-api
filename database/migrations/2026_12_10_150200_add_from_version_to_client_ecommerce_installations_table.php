<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desde qué versión de ecommerce partió cada corrida (misión aviso-actualizacion-tienda, 10/12/2026): es lo que
 * permite no avisarle al dueño un arreglo que su tienda ya tenía. Null en las corridas anteriores a esta columna y
 * cuando la tienda no tenía versión registrada.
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
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('client_ecommerce_installations', function (Blueprint $table) {
            $table->dropColumn('from_ecommerce_version_id');
        });
    }
}
