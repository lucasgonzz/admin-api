<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedidos de borrado de datos y desautorizaciones que manda Meta (misión meta-conexion-clientes, 10/12/2026).
 *
 * Cada fila es una orden al ERP del cliente (`DELETE admin-sync/meta/conexion`) con su código de
 * confirmación, el estado y los intentos, para reintentarla hasta 7 días si el ERP no responde.
 */
class CreateMetaBorradosTable extends Migration
{
    /**
     * @return void
     */
    public function up()
    {
        Schema::create('meta_borrados', function (Blueprint $table) {
            $table->id();
            // Código de confirmación que se le devuelve a Meta.
            $table->string('codigo', 64)->index('mbo_codigo_idx');
            // borrado_de_datos | desautorizacion
            $table->string('motivo', 30);
            $table->string('meta_user_id', 60);
            $table->unsignedBigInteger('meta_conexion_id')->nullable();
            // recibido | hecho | sin_conexion | fallido
            $table->string('estado', 20)->default('recibido');
            $table->unsignedSmallInteger('intentos')->default(0);
            $table->string('ultimo_error', 255)->nullable();
            $table->timestamps();
        });
    }

    /**
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('meta_borrados');
    }
}
