<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los recaps anuales publicados por link (misión cruzada recap-anual-link).
 *
 * Una fila por cliente y año; nunca se borra (la baja deja `token` en null y conserva las vistas). El archivo HTML vive en
 * `storage/app/recaps/` y acá sólo se guarda su ruta. Sin foreign keys. El índice único de `(client_id, year)` son dos
 * enteros, no un compuesto de strings. `token` es único: MySQL permite varios NULL (los dados de baja).
 */
class CreateClientRecapsTable extends Migration
{
    /**
     * Crea la tabla (idempotente: si ya existe, no hace nada).
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('client_recaps')) {
            return;
        }

        Schema::create('client_recaps', function (Blueprint $table) {
            $table->id();
            // Cliente del admin al que pertenece (sin FK).
            $table->unsignedBigInteger('client_id');
            // Año del recap.
            $table->unsignedSmallInteger('year');
            // Nombre del negocio tal como se ve en la vista previa del link.
            $table->string('display_name', 120);
            // Código del link (24 caracteres). Null = dado de baja.
            $table->string('token', 64)->nullable()->unique('crec_token_uq');
            // Ruta del HTML dentro del disco local privado (nunca lleva el código). Null = dado de baja.
            $table->string('file_path', 160)->nullable();
            $table->unsignedInteger('file_bytes')->default(0);
            // Cuándo se publicó (o se reemplazó) por última vez.
            $table->dateTime('published_at')->nullable();
            // Primera y última vez que alguien empezó el recap, y cuántas veces.
            $table->dateTime('first_viewed_at')->nullable();
            $table->dateTime('last_viewed_at')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            // Versión del estado que ve el sistema del cliente (sube con cada cambio que le importa) y la última que se le confirmó.
            $table->unsignedInteger('state_version')->default(0);
            $table->unsignedInteger('synced_version')->default(0);
            // Resultado del último push al sistema del cliente.
            $table->string('sync_status', 30)->nullable();
            $table->string('sync_message', 255)->nullable();
            $table->dateTime('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['client_id', 'year'], 'crec_client_year_uq');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('client_recaps');
    }
}
