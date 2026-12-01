<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión entrega-real-compromisos (1/12/2026): «aceptado por la API» no es «entregado».
 *
 * Suma a `lead_compromisos` lo que hace falta para seguir la entrega real del mensaje que dejó el compromiso:
 *  - `entrega`: la escala pendiente < enviado < entregado < leido, o `fallido` (null = el compromiso no dejó mensaje).
 *  - `esperando_desde`: desde cuándo se espera la confirmación de Meta (el plazo de 4 h corre desde acá).
 *  - `entrega_at`: cuándo cambió por última vez la entrega.
 *  - `entrega_error` / `entrega_codigo` / `entrega_reintentable`: el motivo de Meta del fallo, su código y si es un
 *    problema de sistema (se puede reintentar con OK humano).
 *  - `escribe_lucas`: el compromiso es de los que escribe Lucas por su WhatsApp personal: el motor no manda nada.
 *  - `intentos_de_envio`: cuántos mensajes se dejaron para este compromiso (tope de un solo reintento).
 *
 * 🔴 Reglas de migraciones de admin-api: sin claves foráneas, con defaults o nullable, strings acotados, índices con
 * nombre corto (`lcomp_msg_idx`: del mensaje al compromiso, que es lo que mira el webhook; `lcomp_esp_idx`: los
 * `esperando` vencidos que barre el comando).
 */
class AddEntregaToLeadCompromisosTable extends Migration
{
    /**
     * Agrega las columnas y los dos índices.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('lead_compromisos', function (Blueprint $table) {
            // pendiente | enviado | entregado | leido | fallido, o nulo si no dejó ningún mensaje.
            $table->string('entrega', 12)->nullable();

            // Desde cuándo se espera la confirmación de entrega.
            $table->dateTime('esperando_desde')->nullable();

            // Último cambio de la entrega.
            $table->dateTime('entrega_at')->nullable();

            // Motivo de Meta del fallo (sin href ni datos personales) y su código numérico.
            $table->string('entrega_error', 500)->nullable();
            $table->unsignedInteger('entrega_codigo')->nullable();

            // 1 = el fallo es de sistema (cuenta, plantilla, red): se puede reintentar con OK humano.
            $table->boolean('entrega_reintentable')->default(false);

            // 1 = escribe Lucas por su WhatsApp personal: nunca sale mensaje ni plantilla del motor.
            $table->boolean('escribe_lucas')->default(false);

            // Mensajes dejados para este compromiso (1 = el original, 2 = ya se reintentó una vez).
            $table->unsignedTinyInteger('intentos_de_envio')->default(0);

            $table->index('lead_message_id', 'lcomp_msg_idx');
            $table->index(['status', 'esperando_desde'], 'lcomp_esp_idx');
        });
    }

    /**
     * Quita índices y columnas.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('lead_compromisos', function (Blueprint $table) {
            $table->dropIndex('lcomp_msg_idx');
            $table->dropIndex('lcomp_esp_idx');
            $table->dropColumn(['entrega', 'esperando_desde', 'entrega_at', 'entrega_error', 'entrega_codigo', 'entrega_reintentable', 'escribe_lucas', 'intentos_de_envio']);
        });
    }
}
