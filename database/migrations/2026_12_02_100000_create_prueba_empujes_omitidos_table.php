<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Misión `seguimiento-implementacion-contextual` (1/12/2026, respuesta 1 de Lucas): el registro de los empujones de la prueba que
 * NO salieron y por qué (acuerdo vigente «Juan llama primero», contacto humano reciente, acompañamiento activo, tope de repetición,
 * hito ya superado…). Una fila por cliente, día y motivo. `prueba:empujar` NO se apaga: esta tabla sólo deja el rastro de cuándo
 * y por qué se calló, y la lee el resumen de la prueba (`omisiones`).
 *
 * 🔴 Tabla aditiva, sin claves foráneas, strings acotados e índice de nombre corto. No toca ninguna fila existente.
 */
class CreatePruebaEmpujesOmitidosTable extends Migration
{
    /**
     * Crea la tabla `prueba_empujes_omitidos`.
     *
     * @return void
     */
    public function up()
    {
        if (Schema::hasTable('prueba_empujes_omitidos')) {
            return;
        }

        Schema::create('prueba_empujes_omitidos', function (Blueprint $table) {
            $table->bigIncrements('id');

            // El negocio en prueba y su lead (puede no tenerlo).
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('lead_id')->nullable();

            // El día de Argentina en que se omitió (junto con el cliente y el motivo, define la fila única).
            $table->date('dia');

            // El paso que se iba a mandar (null en las guardas previas a elegirlo) y su plantilla.
            $table->string('paso', 40)->nullable();
            $table->string('plantilla', 80)->nullable();

            // Por qué no salió: acuerdo_vigente | seguimiento_contextual | contacto_reciente | contacto_humano_reciente |
            // acompanamiento_activo | tope_de_repeticion | hito_superado. Y el detalle fino (juan_llama_primero, escribe_lucas…).
            $table->string('motivo', 40);
            $table->string('submotivo', 40)->nullable();
            $table->text('detalle')->nullable();

            // De dónde sale la decisión: ids del compromiso, de la entrada de la ficha, del mensaje o de los envíos contados.
            $table->json('fuentes')->nullable();

            $table->timestamps();

            $table->index(['client_id', 'dia'], 'peo_cli_dia_idx');
        });
    }

    /**
     * Borra la tabla.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('prueba_empujes_omitidos');
    }
}
