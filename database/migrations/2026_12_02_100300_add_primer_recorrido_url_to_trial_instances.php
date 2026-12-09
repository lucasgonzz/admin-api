<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPrimerRecorridoUrlToTrialInstances extends Migration
{
    /** Guarda qué video recibió cada alta de prueba. */
    public function up(): void
    {
        if (! Schema::hasColumn('trial_instances', 'primer_recorrido_url')) {
            Schema::table('trial_instances', function (Blueprint $table) {
                $table->string('primer_recorrido_url', 500)->nullable();
            });
        }
    }

    /** Quita la configuración del recorrido de cada alta. */
    public function down(): void
    {
        if (Schema::hasColumn('trial_instances', 'primer_recorrido_url')) {
            Schema::table('trial_instances', function (Blueprint $table) {
                $table->dropColumn('primer_recorrido_url');
            });
        }
    }
}
