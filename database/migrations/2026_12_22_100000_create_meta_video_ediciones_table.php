<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crea `meta_video_ediciones`: la cola del video crudo que el dueño de un comercio sube desde su ERP y que Lucas
 * edita (misión `meta-campanas-agente`, etapa E4, circuito del video crudo).
 *
 * Ciclo: `subiendo` (el ERP manda partes de 5 MB) -> `en_cola` (crudo unido) -> `editando` (lease de Lucas) ->
 * `editado` | `rechazado` (o `abandonado`: una subida que quedó
 * colgada más de 7 días). El admin le avisa al ERP el desenlace (V6, `AvisarEstadoDeVideoAlErpJob`).
 *
 * Sin foreign keys, índices con nombre corto (`mve_*`) y todas las columnas nuevas con default o nulas.
 * `lease_hash` es el sha256 del token de reserva (el token en claro sólo lo tiene el worker).
 */
class CreateMetaVideoEdicionesTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::create('meta_video_ediciones', function (Blueprint $table) {
            $table->id();
            // Cliente dueño del video (se resuelve por la clave del ERP, nunca por el body).
            $table->unsignedBigInteger('client_id')->default(0);
            // El uuid que genera el ERP: clave de idempotencia de la subida.
            $table->string('uuid', 36)->default('');
            $table->string('nombre_archivo', 200)->default('');
            $table->string('mime', 40)->default('video/mp4');
            $table->unsignedBigInteger('bytes')->default(0);

            // Subida del crudo por partes: tamaño, cantidad y mapa indice => sha256 de lo recibido (json).
            $table->unsignedInteger('parte_bytes')->default(5242880);
            $table->unsignedInteger('partes_totales')->default(0);
            $table->text('partes_recibidas')->nullable();
            $table->string('sha256', 64)->nullable();

            $table->string('estado', 20)->default('subiendo');
            $table->string('etapa', 20)->nullable();
            $table->text('guion')->nullable();
            $table->text('notas')->nullable();

            // Archivos en el disco privado `local` (storage/app, nunca public).
            $table->string('crudo_path', 255)->nullable();
            $table->string('editado_path', 255)->nullable();
            $table->unsignedBigInteger('editado_bytes')->nullable();
            $table->unsignedInteger('editado_duracion_segundos')->nullable();
            $table->string('editado_sha256', 64)->nullable();
            // Tipo de video del editado (puede ser distinto al del crudo; null = el del crudo).
            $table->string('editado_mime', 40)->nullable();
            // Subida del editado por partes (mismo esquema que el crudo).
            $table->unsignedInteger('editado_partes_totales')->default(0);
            $table->text('editado_partes_recibidas')->nullable();

            // La reserva de Lucas (molde ia_imagen_pedidos).
            $table->string('worker_id', 60)->nullable();
            $table->string('lease_hash', 64)->nullable();
            $table->dateTime('lease_expires_at')->nullable();

            // Desenlace: nota (motivo del rechazo), momento en que quedó editado/rechazado y aviso al ERP.
            $table->text('nota')->nullable();
            $table->dateTime('resuelto_at')->nullable();
            $table->unsignedInteger('aviso_intentos')->default(0);
            $table->dateTime('aviso_proximo_at')->nullable();
            $table->dateTime('avisado_at')->nullable();
            $table->dateTime('crudo_borrado_at')->nullable();

            $table->timestamps();

            $table->index('client_id', 'mve_client_idx');
            $table->index('uuid', 'mve_uuid_idx');
            $table->index('estado', 'mve_estado_idx');
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('meta_video_ediciones');
    }
}
