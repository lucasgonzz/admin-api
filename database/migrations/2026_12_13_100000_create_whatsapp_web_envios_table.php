<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cola de envíos por WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Cada fila es un envío de varias burbujas que el worker de lucas-pc (un Chromium propio vinculado al número personal de Lucas) le pide al admin
 * y escribe como una persona. Hay dos orígenes: `primer_contacto` (el guion automático a quien completa el diagnóstico web) y `admin` (lo que
 * Lucas manda desde el panel con la ventana de 24 h cerrada).
 *
 * Sin claves foráneas (regla del proyecto): `lead_cuestionario_id`, los ids de admin y `diagnostico_sugerencia_id` son enteros sueltos.
 */
class CreateWhatsappWebEnviosTable extends Migration
{
    /**
     * Crea la tabla.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('whatsapp_web_envios', function (Blueprint $table) {
            $table->bigIncrements('id');

            /* Identificador público del envío (uuid v4). */
            $table->string('uuid', 36)->index('wwe_uuid_idx');
            /* De dónde nace: `primer_contacto` (automático) o `admin` (Lucas desde el panel). */
            $table->string('origen', 20);
            /* Diagnóstico web al que pertenece (nulo si no hay). */
            $table->unsignedBigInteger('lead_cuestionario_id')->nullable()->index('wwe_cuest_idx');
            /* Chat del número personal: teléfono normalizado `+549…`. */
            $table->string('chat_telefono', 32)->index('wwe_tel_idx');
            $table->string('contacto_nombre', 80)->nullable();
            /* Las burbujas, en orden (arreglo JSON de textos). */
            $table->json('burbujas');

            /* Ciclo de vida: programado, reclamado, enviado, no_tiene_whatsapp, fallo, incierto, vencido, cancelado, omitido_*. */
            $table->string('estado', 30)->default('programado');
            $table->dateTime('programado_para')->nullable();
            $table->dateTime('vence_at')->nullable();

            /* Reclamo del worker (uno por vez): token del lease, hasta cuándo vale y quién lo tiene. */
            $table->dateTime('reclamado_at')->nullable();
            $table->string('lease_token', 64)->nullable();
            $table->dateTime('lease_vence_at')->nullable();
            $table->string('worker', 60)->nullable();
            $table->unsignedTinyInteger('intentos')->default(0);

            /* Resultado que reportó el worker. */
            $table->unsignedTinyInteger('burbujas_enviadas')->default(0);
            $table->dateTime('enviado_at')->nullable();
            $table->string('resultado_detalle', 500)->nullable();

            /* Quién lo pidió y quién lo canceló (admins humanos), y la sugerencia de la que sale (si salió de una). */
            $table->unsignedBigInteger('creado_por_admin_id')->nullable();
            $table->unsignedBigInteger('cancelado_por_admin_id')->nullable();
            $table->dateTime('cancelado_at')->nullable();
            $table->unsignedBigInteger('diagnostico_sugerencia_id')->nullable();

            /* `op` del pedido de envío manual, para la idempotencia (repetir el pedido con la misma `op` devuelve este mismo envío). Sólo el origen `admin` la trae. */
            $table->string('op', 80)->nullable()->index('wwe_op_idx');

            $table->timestamps();

            /* El reclamo busca «el programado más viejo ya vencido». */
            $table->index(['estado', 'programado_para'], 'wwe_estado_prog_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('whatsapp_web_envios');
    }
}
