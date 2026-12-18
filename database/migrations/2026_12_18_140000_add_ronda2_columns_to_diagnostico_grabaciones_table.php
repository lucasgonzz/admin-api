<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ronda 2 de la unidad U4 de la misión diagnostico-embudo-propio: lo que necesita la grabación de la videollamada para reintentar sin perderse y para no
 * procesarse dos veces (Lucas, 18/12/2026).
 *
 *  - `intentos`: cuántas veces el job intentó bajar la transcripción y Recall falló de forma momentánea (5xx, red, descarga); a los 6 pasa a `error`.
 *  - `encolado_at`: cuándo se encoló el procesado; el webhook lo encola una sola vez y el conciliador sólo lo vuelve a encolar pasados 10 minutos.
 *  - `tomada_at`: cuándo un job tomó la grabación para procesarla; otro job que llegue mientras tanto sale sin hacer nada.
 *  - `sub_code`: el motivo que dio Recall al terminar la llamada (`call_ended`), para decir por qué no hay transcripción.
 *
 * Sin foreign keys y todo con default o nulo.
 */
class AddRonda2ColumnsToDiagnosticoGrabacionesTable extends Migration
{
    /**
     * Suma las columnas.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('diagnostico_grabaciones', function (Blueprint $table) {
            // Intentos de procesado que fallaron por una falla momentánea de Recall.
            $table->unsignedSmallInteger('intentos')->default(0)->after('terminada_at');
            // Cuándo se encoló el procesado por última vez.
            $table->dateTime('encolado_at')->nullable()->after('intentos');
            // Cuándo un job tomó la grabación para procesarla.
            $table->dateTime('tomada_at')->nullable()->after('encolado_at');
            // Motivo que dio Recall al terminar la llamada o caer el bot.
            $table->string('sub_code', 80)->nullable()->after('tomada_at');
        });
    }

    /**
     * Saca las columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('diagnostico_grabaciones', function (Blueprint $table) {
            $table->dropColumn(['intentos', 'encolado_at', 'tomada_at', 'sub_code']);
        });
    }
}
