<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles (U8b): cuándo una prueba gastó su Excel de artículos gratis.
 *
 * Martín promete «te importamos gratis un Excel y 30 imágenes» a toda prueba, también sin implementación contratada. Soporte deja
 * pasar el PRIMER Excel de artículos (lo importa Lucas por tarea) y fija acá la fecha: con ella puesta, el segundo Excel vuelve a
 * ser `sin_implementacion`. Nulo = el Excel gratis sigue disponible.
 */
class AddPruebaExcelGratisAtToClientsTable extends Migration
{
    /**
     * Agrega la columna nullable (sin índice, sin FK).
     *
     * @return void
     */
    public function up()
    {
        Schema::table('clients', function (Blueprint $table) {
            // Cuándo Soporte recibió el Excel de artículos gratis de la prueba (nulo = todavía no).
            $table->dateTime('prueba_excel_gratis_at')->nullable();
        });
    }

    /**
     * Quita la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('prueba_excel_gratis_at');
        });
    }
}
