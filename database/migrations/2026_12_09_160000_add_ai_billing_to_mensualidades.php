<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobro del paquete de IA en la mensualidad (misión mensualidad-paquete-ia, 9/12/2026).
 *
 * Tres columnas nullable, sin FKs y sin índices; el código que las usa tolera que todavía no existan
 * (el deploy puede llegar antes que la migración):
 *
 *  - `clients.agentes_ia_confirmada`: última confirmación del sistema del cliente sobre «Agentes de IA»
 *    (true = activa, false = quitada, null = nunca confirmada). Sólo se cobra el paquete con true.
 *  - `mensualidad_periodos.detalle`: desglose congelado del mes cuando se afirmó (paquete de IA incluido).
 *  - `mensualidad_invoices.detalle`: desglose guardado en la Factura C (`paquete_ia`: nombre, precio USD,
 *    cotización e importe en pesos), para que el PDF no dependa del paquete de hoy.
 */
class AddAiBillingToMensualidades extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('clients', 'agentes_ia_confirmada')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->boolean('agentes_ia_confirmada')->nullable();
            });
        }

        if (! Schema::hasColumn('mensualidad_periodos', 'detalle')) {
            Schema::table('mensualidad_periodos', function (Blueprint $table) {
                $table->json('detalle')->nullable();
            });
        }

        if (! Schema::hasColumn('mensualidad_invoices', 'detalle')) {
            Schema::table('mensualidad_invoices', function (Blueprint $table) {
                $table->json('detalle')->nullable();
            });
        }
    }

    /**
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('mensualidad_invoices', 'detalle')) {
            Schema::table('mensualidad_invoices', function (Blueprint $table) {
                $table->dropColumn('detalle');
            });
        }

        if (Schema::hasColumn('mensualidad_periodos', 'detalle')) {
            Schema::table('mensualidad_periodos', function (Blueprint $table) {
                $table->dropColumn('detalle');
            });
        }

        if (Schema::hasColumn('clients', 'agentes_ia_confirmada')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->dropColumn('agentes_ia_confirmada');
            });
        }
    }
}
