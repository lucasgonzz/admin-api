<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El rol (dueño o empleado) de cada persona en el consumo de tokens de IA (misión asistente-empleados,
 * segunda enmienda, 3/12/2026).
 *
 * `client_ai_token_usage_people` espeja el consumo por persona que informa cada `empresa-api`. Ahora que
 * los empleados también le hablan al asistente, la solapa «Tokens» del cliente tiene que decir si cada
 * renglón es el dueño o un empleado. La columna es opcional: un `empresa-api` viejo no manda el rol y
 * la fila queda en null (lo mismo que los procesos automáticos, que no tienen persona detrás).
 *
 * Sin FK, sin índice y con `hasColumn` para poder correrla sobre una base que ya la tiene.
 */
class AddRolToClientAiTokenUsagePeopleTable extends Migration
{
    /**
     * Agrega la columna del rol.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasTable('client_ai_token_usage_people')) {
            return;
        }

        if (Schema::hasColumn('client_ai_token_usage_people', 'rol')) {
            return;
        }

        Schema::table('client_ai_token_usage_people', function (Blueprint $table) {
            // 'dueno' | 'empleado'; null = empresa viejo que no lo manda, o proceso automático.
            $table->string('rol', 12)->nullable();
        });
    }

    /**
     * Saca la columna del rol.
     *
     * @return void
     */
    public function down()
    {
        if (! Schema::hasTable('client_ai_token_usage_people')) {
            return;
        }

        if (! Schema::hasColumn('client_ai_token_usage_people', 'rol')) {
            return;
        }

        Schema::table('client_ai_token_usage_people', function (Blueprint $table) {
            $table->dropColumn('rol');
        });
    }
}
