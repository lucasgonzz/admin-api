<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Texto para el dueño y rastro del aviso de tienda en las marcas «requiere actualización» (misión
 * aviso-actualizacion-tienda, 10/12/2026).
 *
 * - `owner_notice_title` / `owner_notice_body`: qué se le dice al dueño, en su idioma. El `title` de la marca es
 *   interno y no sale nunca; sin estos dos textos la marca se resuelve en silencio.
 * - `owner_notice_id`: la fila de `client_upgrade_notices` que incluyó esta marca. Una marca entra en UN solo aviso.
 * - `resolved_ecommerce_version_id`: la versión de ecommerce con la que se resolvió (`resolved_version_id` apunta a
 *   las versiones de empresa y no sirve para tienda).
 *
 * Sin claves foráneas (regla del repo).
 */
class AddOwnerNoticeToClientUpgradeMarksTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::table('client_upgrade_marks', function (Blueprint $table) {
            $table->string('owner_notice_title', 120)->nullable();
            $table->text('owner_notice_body')->nullable();
            $table->unsignedBigInteger('owner_notice_id')->nullable();
            $table->unsignedBigInteger('resolved_ecommerce_version_id')->nullable();
            $table->index('owner_notice_id', 'cum_owner_notice_idx');
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::table('client_upgrade_marks', function (Blueprint $table) {
            $table->dropIndex('cum_owner_notice_idx');
            $table->dropColumn(['owner_notice_title', 'owner_notice_body', 'owner_notice_id', 'resolved_ecommerce_version_id']);
        });
    }
}
