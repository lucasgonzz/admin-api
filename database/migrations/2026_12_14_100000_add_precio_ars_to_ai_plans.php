<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega `ai_plans.precio_ars`: la mensualidad FIJA en pesos de un paquete de IA (misión saldo-mensual-agentes,
 * 14/12/2026). Con `precio_ars > 0` el cargo de la mensualidad es ese importe y no se usa ninguna cotización del
 * dólar; con null (o 0) rige el `precio_usd` pesificado como hasta ahora (esquema compatible para otros paquetes).
 *
 * Sin foreign keys ni índices (no se busca por esta columna), nullable y con `hasColumn` para que una re-corrida
 * sobre una base ya migrada no falle.
 */
class AddPrecioArsToAiPlans extends Migration
{
    /**
     * Agrega la columna después de `precio_usd`.
     *
     * @return void
     */
    public function up()
    {
        if (! Schema::hasColumn('ai_plans', 'precio_ars')) {
            Schema::table('ai_plans', function (Blueprint $table) {
                // Mensualidad fija en pesos; null = el paquete se cobra por `precio_usd` pesificado.
                $table->decimal('precio_ars', 12, 2)->nullable()->after('precio_usd');
            });
        }
    }

    /**
     * Saca la columna.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasColumn('ai_plans', 'precio_ars')) {
            Schema::table('ai_plans', function (Blueprint $table) {
                $table->dropColumn('precio_ars');
            });
        }
    }
}
