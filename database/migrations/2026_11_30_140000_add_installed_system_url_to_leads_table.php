<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión ficha-lead-prueba: el link del sistema que el lead tiene instalado.
 *
 * Es la dirección web (pantalla del sistema) que alguien carga a mano desde la ficha del lead en el tablero cuando el lead ya está
 * haciendo la prueba. NO es `leads.api_url` (esa es la API de producción que usa la promoción para `admin-sync/user-setup`).
 * Nulo = todavía no se cargó ningún link.
 */
class AddInstalledSystemUrlToLeadsTable extends Migration
{
    /**
     * Agrega la columna nullable (sin índice, sin FK).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('leads', function (Blueprint $table) {
            // Link del sistema del lead (http/https, hasta 255 caracteres); nulo si no hay.
            $table->string('installed_system_url', 255)->nullable()->default(null)->after('api_url');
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
            $table->dropColumn('installed_system_url');
        });
    }
}
