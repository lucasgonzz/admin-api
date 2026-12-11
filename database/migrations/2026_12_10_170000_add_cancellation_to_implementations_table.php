<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelación auditable de una implementación de sistema (misión `cancelar-implementacion-auditable`).
 *
 * Suma el estado `cancelled` al ENUM de `implementations.status` y cinco columnas de auditoría, todas nullable y
 * `varchar` (nada de `text`/`json`: el test de SQL de sólo lectura exige decidir cada columna de texto libre).
 * Es aditiva: ninguna fila existente cambia.
 */
class AddCancellationToImplementationsTable extends Migration
{
    /**
     * Amplía el ENUM de estados y agrega las columnas de la cancelación.
     *
     * @return void
     */
    public function up()
    {
        // El estado nuevo `cancelled` (en inglés, como el resto de los estados de esta tabla).
        DB::statement("ALTER TABLE implementations MODIFY status ENUM('pending','in_progress','completed','paused','cancelled') NOT NULL DEFAULT 'pending'");

        Schema::table('implementations', function (Blueprint $table) {
            // Cuándo se canceló (null = no está cancelada).
            $table->timestamp('cancelled_at')->nullable();
            // Quién la canceló (nombre libre, tope 120).
            $table->string('cancelled_by', 120)->nullable();
            // Desde dónde: claude | lucas | martin | panel.
            $table->string('cancel_origin', 20)->nullable();
            // El motivo de la cancelación (obligatorio al cancelar, tope 500).
            $table->string('cancel_reason', 500)->nullable();
            // El estado que tenía antes de cancelarla: a ése vuelve al reabrirla.
            $table->string('status_before_cancel', 20)->nullable();
        });
    }

    /**
     * Revierte: las canceladas vuelven a su estado previo (o a `paused`) antes de achicar el ENUM, y se quitan las columnas.
     *
     * @return void
     */
    public function down()
    {
        // Sin esto, el ALTER del ENUM fallaría (o truncaría) con filas `cancelled`.
        DB::statement("UPDATE implementations SET status = COALESCE(status_before_cancel, 'paused') WHERE status = 'cancelled'");
        DB::statement("ALTER TABLE implementations MODIFY status ENUM('pending','in_progress','completed','paused') NOT NULL DEFAULT 'pending'");

        Schema::table('implementations', function (Blueprint $table) {
            $table->dropColumn(['cancelled_at', 'cancelled_by', 'cancel_origin', 'cancel_reason', 'status_before_cancel']);
        });
    }
}
