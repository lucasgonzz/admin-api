<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión entrega-real-compromisos (1/12/2026): el carril AUDITABLE para corregir el estado de un compromiso (o de un hito de
 * la prueba) sin SQL ni tinker. Cada corrección o reintento deja una fila: qué objeto, qué acción, cómo estaba, cómo quedó,
 * por qué, quién lo pidió y una clave de idempotencia (repetir el mismo pedido no deja otra fila).
 *
 * 🔴 Sin claves foráneas (`objeto_id` es un entero suelto), strings acotados, índices de nombre corto.
 */
class CreateCorreccionesAuditadasTable extends Migration
{
    /**
     * Crea la tabla `correcciones_auditadas`.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('correcciones_auditadas')) {
            return;
        }

        Schema::create('correcciones_auditadas', function (Blueprint $table) {
            $table->bigIncrements('id');

            // Qué se corrigió: lead_compromiso | prueba_envio.
            $table->string('objeto', 30);
            $table->unsignedBigInteger('objeto_id');

            // corregir | reintentar.
            $table->string('accion', 20);

            // Estado del objeto antes y después (JSON).
            $table->text('antes')->nullable();
            $table->text('despues')->nullable();

            // Por qué y quién lo pidió (el motivo es obligatorio en el endpoint).
            $table->text('motivo');
            $table->string('solicitante', 60);

            // sha1 de idempotencia: el mismo pedido sobre el mismo estado no deja una segunda fila.
            $table->string('clave', 40);
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            $table->index(['objeto', 'objeto_id'], 'cau_obj_idx');
            $table->index('clave', 'cau_clave_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('correcciones_auditadas');
    }
}
