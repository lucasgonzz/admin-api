<?php

namespace App\Console\Commands;

use App\Services\Cuestionario\CuestionarioEmbudoPropioService;
use Illuminate\Console\Command;

/**
 * Separa del módulo Leads a los leads que ya creó el diagnóstico web (misión diagnostico-embudo-propio, U2, 18/12/2026).
 *
 * Candidatos: leads de origen `landing`, sin `ctwa_clid` y sin `fuera_del_embudo_motivo`, con algún diagnóstico no eliminado y creados a ±120 s del
 * diagnóstico más viejo del lead (o sea, los creó el diagnóstico y no una persona que ya estaba). Los marca `diagnostico_web`; no toca tarjetas ni
 * `claude_auto_reply`.
 *
 *   php artisan diagnostico:separar-leads                       simula: imprime los candidatos y no escribe
 *   php artisan diagnostico:separar-leads --aplicar             marca los candidatos
 *   php artisan diagnostico:separar-leads --revertir            simula la vuelta atrás
 *   php artisan diagnostico:separar-leads --revertir --aplicar  limpia sólo `diagnostico_web` (cualquier otro motivo queda)
 */
class DiagnosticoSepararLeadsCommand extends Command
{
    /**
     * Nombre y opciones del comando.
     *
     * @var string
     */
    protected $signature = 'diagnostico:separar-leads {--aplicar : Escribe los cambios (sin esto sólo simula)} {--revertir : Limpia la marca diagnostico_web en vez de ponerla}';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Marca (o revierte) como del embudo propio del diagnóstico a los leads que creó el diagnóstico web; simula por defecto';

    /**
     * Ejecuta el comando.
     *
     * @return int
     */
    public function handle(): int
    {
        $servicio = app(CuestionarioEmbudoPropioService::class);
        $aplicar  = (bool) $this->option('aplicar');

        if ((bool) $this->option('revertir')) {
            return $this->revertir($servicio, $aplicar);
        }

        $candidatos = $servicio->candidatos();
        $this->line('Candidatos: ' . count($candidatos));
        foreach ($candidatos as $candidato) {
            $this->line('  lead #' . $candidato['id'] . ' · creado ' . $candidato['lead_creado'] . ' · primer diagnóstico ' . $candidato['primer_diagnostico']
                . ' (' . $candidato['diferencia_segundos'] . ' s de diferencia)');
        }

        if (! $aplicar) {
            $this->info('Simulación: no se escribió nada. Corré con --aplicar para marcarlos.');

            return 0;
        }

        $ids = [];
        foreach ($candidatos as $candidato) {
            $ids[] = $candidato['id'];
        }
        $this->info('Marcados: ' . $servicio->marcar($ids) . ' de ' . count($ids) . '. Para volver atrás: --revertir --aplicar.');

        return 0;
    }

    /**
     * La vuelta atrás: lista (y con --aplicar limpia) los leads marcados `diagnostico_web`.
     *
     * @param CuestionarioEmbudoPropioService $servicio
     * @param bool                            $aplicar
     *
     * @return int
     */
    private function revertir(CuestionarioEmbudoPropioService $servicio, bool $aplicar): int
    {
        $ids = $servicio->marcados();
        $this->line('Marcados a revertir: ' . count($ids));
        foreach ($ids as $id) {
            $this->line('  lead #' . $id);
        }

        if (! $aplicar) {
            $this->info('Simulación: no se escribió nada. Corré con --aplicar para limpiar la marca.');

            return 0;
        }

        $this->info('Revertidos: ' . $servicio->revertir($ids) . ' de ' . count($ids) . '.');

        return 0;
    }
}
