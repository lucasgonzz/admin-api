<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conexiones de Facebook e Instagram de los clientes (misión meta-conexion-clientes, 10/12/2026).
 *
 * El admin canjea el `code` de Meta (el app secret vive sólo acá) y guarda el token CIFRADO en
 * `access_token_temporal` hasta que el ERP del cliente lo retira con un ticket de un solo uso
 * (se guarda sólo su sha256). Al canjear, la columna del token se vacía.
 *
 * Sin foreign keys ni uniques compuestos: `client_id` y `client_api_id` son índices simples.
 */
class CreateMetaConexionesTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::create('meta_conexiones', function (Blueprint $table) {
            $table->id();
            // Cliente dueño de la conexión (sin foreign key).
            $table->unsignedBigInteger('client_id')->index();
            // Frente (ClientApi) por el que se inició la conexión.
            $table->unsignedBigInteger('client_api_id')->nullable();
            // Host de la API del ERP que inició el flujo.
            $table->string('host', 253);
            // Usuario de Meta (o usuario del sistema) y el id alterno de la persona que autorizó.
            $table->string('meta_user_id', 60)->nullable()->index('mcx_meta_user_idx');
            $table->string('meta_user_id_alterno', 60)->nullable();
            $table->string('meta_user_name', 120)->nullable();
            // SYSTEM_USER | USER, según debug_token.
            $table->string('tipo_token', 20)->nullable();
            $table->timestamp('token_expira_at')->nullable();
            // JSON con los permisos concedidos.
            $table->text('scopes')->nullable();
            // Token cifrado (cast encrypted); se vacía al canjear el ticket.
            $table->text('access_token_temporal')->nullable();
            // sha256 del ticket de un solo uso.
            $table->string('ticket_hash', 64)->nullable()->index('mcx_ticket_idx');
            $table->timestamp('ticket_expira_at')->nullable();
            $table->timestamp('canjeada_at')->nullable();
            // pendiente_canje | activa | reemplazada | desautorizada | borrada
            $table->string('estado', 30)->default('pendiente_canje');
            $table->timestamps();
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('meta_conexiones');
    }
}
