<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bloqueo administrativo del sistema del cliente y registro del envío de la mensualidad
 * (misión cobranza-sincronia-y-bloqueo, 30/11/2026).
 *
 * - `bloquear_sistema`: el check de la mensualidad, debajo de «No paga mensualidad». Es la decisión
 *   del admin; recién se aplica en el sistema del cliente cuando se envía con «Enviar al sistema del
 *   cliente». Default false: todos los clientes existentes siguen sin bloqueo.
 * - `cantidad_empleados_traida_at`: cuándo se trajo por última vez la cantidad de empleados del
 *   sistema del cliente (el dato es de sólo lectura en el admin).
 * - `mensualidad_ultimo_envio`: JSON del último intento de envío, aplicado o no (qué pasó y por qué).
 * - `mensualidad_enviado`: JSON del último envío APLICADO; sirve para saber qué cambios guardados
 *   todavía no se enviaron y qué confirmó el cliente (por ejemplo, el bloqueo).
 *
 * Sin foreign keys, con defaults y con `hasColumn` por columna: se puede volver a correr sin romper.
 */
class AddBloqueoYEnvioDeMensualidadToClientsTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::table('clients', function (Blueprint $table) {
            if (! Schema::hasColumn('clients', 'bloquear_sistema')) {
                // true = el admin decidió bloquear el sistema del cliente (se aplica al enviarlo).
                $table->boolean('bloquear_sistema')->default(false);
            }

            if (! Schema::hasColumn('clients', 'cantidad_empleados_traida_at')) {
                $table->timestamp('cantidad_empleados_traida_at')->nullable();
            }

            if (! Schema::hasColumn('clients', 'mensualidad_ultimo_envio')) {
                $table->text('mensualidad_ultimo_envio')->nullable();
            }

            if (! Schema::hasColumn('clients', 'mensualidad_enviado')) {
                $table->text('mensualidad_enviado')->nullable();
            }
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('clients', function (Blueprint $table) {
            foreach (['bloquear_sistema', 'cantidad_empleados_traida_at', 'mensualidad_ultimo_envio', 'mensualidad_enviado'] as $columna) {
                if (Schema::hasColumn('clients', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
}
