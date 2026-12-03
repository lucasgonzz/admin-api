<?php

namespace Database\Seeders;

use App\Services\Pipelines\ColumnasDeCalificadosService;
use Illuminate\Database\Seeder;

/**
 * Deja las columnas del pipeline de leads para el embudo de calificados (misión embudo-prueba-y-reunion-lucas, ronda 2): Calificados, Demo,
 * En prueba, Videollamada, En seguimiento…
 *
 * Seeder standalone e idempotente: toda la lógica está en {@see ColumnasDeCalificadosService} (la misma que usa el comando
 * `embudo:columnas-calificados`, que es lo que corre en producción). Corre DESPUÉS de `PipelineLeadSeeder` y `PipelineLeadTableroJuanSeeder`.
 * Sin el pipeline sembrado no hace nada. No borra etapas ni mueve tarjetas.
 */
class PipelineLeadCalificadosSeeder extends Seeder
{
    /**
     * Corre el seeder.
     *
     * @return void
     */
    public function run()
    {
        app(ColumnasDeCalificadosService::class)->aplicar();
    }
}
