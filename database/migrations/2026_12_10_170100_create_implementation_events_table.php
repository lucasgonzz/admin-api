<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora auditable de las implementaciones de sistema (misión `cancelar-implementacion-auditable`): cada
 * cancelación y cada reapertura deja una fila con quién, desde dónde, por qué y de qué estado a cuál.
 * Sólo se agrega: nadie la edita ni la borra.
 */
class CreateImplementationEventsTable extends Migration
{
    /**
     * Crea la tabla implementation_events.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('implementation_events', function (Blueprint $table) {
            // Identificador interno.
            $table->id();
            // Implementación padre (sin FK: regla del repo; índice con nombre corto).
            $table->unsignedBigInteger('implementation_id')->index('impl_events_impl_idx');
            // cancelled | reopened.
            $table->string('kind', 30)->default('cancelled');
            // Estado del que sale y al que llega.
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            // El motivo que dio quien lo hizo (tope 500).
            $table->string('reason', 500)->default('');
            // Quién (nombre libre) y desde dónde (claude | lucas | martin | panel).
            $table->string('author', 120)->default('');
            $table->string('origin', 20)->default('claude');
            $table->timestamps();
        });
    }

    /**
     * Elimina la tabla implementation_events.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('implementation_events');
    }
}
