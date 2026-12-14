<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega a `leads` la respuesta «¿vendés en dólares?» del alta del sistema (misión `alta-cliente-sin-prueba`,
 * 14/12/2026). Las otras seis respuestas del alta ya tienen columna (`iva_included`, `omitir_cuentas_corrientes`,
 * `use_deposits`, `produccion`, `ventas_con_fecha_de_entrega`, `redondear_centenas_en_vender`) y
 * `costos_en_dolares` también.
 *
 * Sin foreign keys ni índices (ninguna búsqueda usa la columna) y con default `false`: un lead que no contesta
 * queda como hoy, y las filas existentes se completan solas con ese valor.
 */
return new class extends Migration
{
    /**
     * Agrega la columna `ventas_en_dolares` después de `omitir_cuentas_corrientes`.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('leads', function (Blueprint $table) {
            // El negocio vende en dólares: empresa prende la extensión `ventas_en_dolares`.
            $table->boolean('ventas_en_dolares')->default(false)->after('omitir_cuentas_corrientes');
        });
    }

    /**
     * Saca la columna.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('ventas_en_dolares');
        });
    }
};
