<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hilo propio de cada empleado en el asistente por WhatsApp (misión asistente-empleados, 3/12/2026).
 *
 * `client_assistant_messages` era el hilo entre el DUEÑO de un cliente y el asistente de su sistema.
 * Ahora los empleados también le escriben al número del asistente, y su hilo no se puede mezclar con el
 * del dueño: ni por la cita (citar la respuesta de otro no te lleva a su conversación), ni por los
 * avisos que salen sin conversación, ni por las reacciones.
 *
 * `client_employee_id` es el empleado (`client_employees.id`) que escribió o que recibe la respuesta:
 * nullable y sin default, así que toda fila anterior (la del dueño) queda en null y recorre el camino
 * de siempre. Sin FK, con índice de nombre corto, y con guardas de `hasColumn` para poder correrla sobre
 * una base que ya la tiene.
 */
class AddClientEmployeeIdToClientAssistantMessagesTable extends Migration
{
    /**
     * Agrega la columna del empleado.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasTable('client_assistant_messages')) {
            return;
        }

        if (Schema::hasColumn('client_assistant_messages', 'client_employee_id')) {
            return;
        }

        Schema::table('client_assistant_messages', function (Blueprint $table) {
            // Empleado dueño de la fila; null = hilo del dueño del cliente (o de una demo).
            $table->unsignedBigInteger('client_employee_id')->nullable()->index('cli_asist_msg_empl_idx')->after('client_id');
        });
    }

    /**
     * Saca la columna del empleado, con su índice primero.
     *
     * @return void
     */
    public function down()
    {
        if (! Schema::hasTable('client_assistant_messages')) {
            return;
        }

        if (! Schema::hasColumn('client_assistant_messages', 'client_employee_id')) {
            return;
        }

        /* El índice se saca primero y con su propio try: si la columna existía pero el índice no (una
         * corrida a medias), el `down()` igual tiene que poder sacar la columna. */
        try {
            Schema::table('client_assistant_messages', function (Blueprint $table) {
                $table->dropIndex('cli_asist_msg_empl_idx');
            });
        } catch (\Throwable $e) {
            // Sin índice que sacar: sigue con la columna.
        }

        Schema::table('client_assistant_messages', function (Blueprint $table) {
            $table->dropColumn('client_employee_id');
        });
    }
}
