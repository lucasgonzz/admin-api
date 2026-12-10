<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El aviso al dueño también sirve para las actualizaciones de TIENDA (misión aviso-actualizacion-tienda,
 * 10/12/2026): una fila nace de una actualización de sistema (`client_version_upgrade_id`) O de una corrida de
 * tienda (`client_ecommerce_installation_id`), nunca de las dos.
 *
 * El `MODIFY` va en SQL y no con `->change()` (que exige doctrine/dbal). La clave foránea que ya existía sobre
 * `client_version_upgrade_id` admite null sin tocarla. El unique de la corrida deduplica el aviso de tienda.
 */
class AddStoreRunToClientUpgradeNoticesTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        DB::statement('ALTER TABLE client_upgrade_notices MODIFY client_version_upgrade_id BIGINT UNSIGNED NULL');

        Schema::table('client_upgrade_notices', function (Blueprint $table) {
            $table->unsignedBigInteger('client_ecommerce_installation_id')->nullable()->after('client_version_upgrade_id');
            $table->unique('client_ecommerce_installation_id', 'cun_installation_unq');
        });
    }

    /**
     * Las filas de tienda se borran antes de volver a NOT NULL: no tienen actualización de sistema.
     *
     * @return void
     */
    public function down()
    {
        DB::table('client_upgrade_notices')->whereNull('client_version_upgrade_id')->delete();

        Schema::table('client_upgrade_notices', function (Blueprint $table) {
            $table->dropUnique('cun_installation_unq');
            $table->dropColumn('client_ecommerce_installation_id');
        });

        DB::statement('ALTER TABLE client_upgrade_notices MODIFY client_version_upgrade_id BIGINT UNSIGNED NOT NULL');
    }
}
