<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial mensual del paquete de IA cobrable (misión mensualidad-paquete-ia, 11/12/2026).
 *
 * `clients.ai_paquete_historial` guarda sólo las transiciones, por mes 'YYYY-MM': `{nombre, precio_usd}` si desde
 * ese mes se cobra un paquete, o null si desde ese mes no se cobra. Un mes sin clave hereda la última anterior.
 * Columna nullable, sin FK ni índice; el código tolera que todavía no exista (el deploy puede llegar antes).
 */
class AddAiPaqueteHistorialToClients extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('clients', 'ai_paquete_historial')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->json('ai_paquete_historial')->nullable();
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('clients', 'ai_paquete_historial')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->dropColumn('ai_paquete_historial');
            });
        }
    }
}
