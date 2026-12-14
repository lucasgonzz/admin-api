<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega a `ia_imagen_pedidos` el origen del costo cobrado y los tokens reales de un pedido de imagen de OpenAI
 * (misión saldo-mensual-agentes, 14/12/2026): `costo_origen` = 'uso' (calculado con el `usage` de la respuesta y la
 * tarifa de `config/ia_precios_imagenes.php`) o 'estimado' (no vino `usage`: se cobró la reserva de siempre), más los
 * tokens de entrada y salida informados.
 *
 * Todo nullable y sin default, sin foreign keys ni índices nuevos (el de `client_id, periodo_consumo` ya cubre el
 * reporte). Idempotente con `hasColumn`.
 */
class AddCostoRealToIaImagenPedidos extends Migration
{
    /**
     * Agrega las tres columnas.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('ia_imagen_pedidos', function (Blueprint $table) {
            if (! Schema::hasColumn('ia_imagen_pedidos', 'costo_origen')) {
                // 'uso' | 'estimado'; null mientras el pedido no se cobró.
                $table->string('costo_origen', 8)->nullable();
            }

            if (! Schema::hasColumn('ia_imagen_pedidos', 'tokens_entrada')) {
                $table->unsignedInteger('tokens_entrada')->nullable();
            }

            if (! Schema::hasColumn('ia_imagen_pedidos', 'tokens_salida')) {
                $table->unsignedInteger('tokens_salida')->nullable();
            }
        });
    }

    /**
     * Saca las columnas que existan.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('ia_imagen_pedidos', function (Blueprint $table) {
            foreach (['costo_origen', 'tokens_entrada', 'tokens_salida'] as $columna) {
                if (Schema::hasColumn('ia_imagen_pedidos', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
}
