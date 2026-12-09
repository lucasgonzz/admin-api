<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Silencio de Martín sobre un motivo que no es un entrante (misión martin-vacios-verificacion, ticket 165).
 *
 * Cuando Martín revisa una verificación de entrega o un aviso de avance y no tiene nada para hacer, el ticket
 * queda quieto hasta que haya algo nuevo o pasen unas horas:
 * - `quiet_reason`: el motivo que se calló (p. ej. `mission_delivery_verification`).
 * - `quiet_note`: lo que Martín dejó dicho (hasta 300 caracteres).
 * - `quiet_key`: huella (sha256) del estado al callar; si cambia, el silencio se levanta.
 * - `quiet_until`: tope del silencio.
 * Todas nullable y sin índice ni FK: los casos existentes no cambian.
 */
class AddQuietToSupportCodexCasesTable extends Migration
{
    /**
     * Agrega las cuatro columnas.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('support_codex_cases', function (Blueprint $table) {
            $table->string('quiet_reason', 40)->nullable();
            $table->string('quiet_note', 300)->nullable();
            $table->string('quiet_key', 64)->nullable();
            $table->timestamp('quiet_until')->nullable();
        });
    }

    /**
     * Saca las columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('support_codex_cases', function (Blueprint $table) {
            $table->dropColumn(['quiet_reason', 'quiet_note', 'quiet_key', 'quiet_until']);
        });
    }
}
