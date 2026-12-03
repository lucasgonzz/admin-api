<?php

namespace App\Console\Commands;

use App\Services\Pipelines\ColumnasDeCalificadosService;
use Illuminate\Console\Command;

/**
 * Deja las columnas del pipeline de leads para el embudo de calificados (misión embudo-prueba-y-reunion-lucas, ronda 2; PLAN §2.3).
 *
 * Calificados → Demo → En prueba → Videollamada → En seguimiento → … → Cliente → No avanza. No borra ninguna etapa ni mueve ninguna tarjeta; no
 * pisa un nombre que alguien puso a mano. Sin `--aplicar` es un ENSAYO: imprime lo que haría y no escribe nada. Es idempotente: una segunda
 * corrida dice «sin cambios».
 *
 * Va a producción por `pendientes.json` del deploy de admin (comando `embudo:columnas-calificados --aplicar`).
 */
class EmbudoColumnasCalificadosCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'embudo:columnas-calificados
        {--aplicar : Escribe los cambios (sin esta opción sólo muestra qué haría)}';

    /**
     * @var string
     */
    protected $description = 'Deja las columnas del pipeline de leads para el embudo de calificados (Calificados, Demo, En prueba, Videollamada…). Sin --aplicar es un ensayo; idempotente.';

    /**
     * @param ColumnasDeCalificadosService $columnas
     *
     * @return int Siempre 0 (un pipeline ausente no es un error: no hay nada que hacer).
     */
    public function handle(ColumnasDeCalificadosService $columnas): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $informe = $aplicar ? $columnas->aplicar() : $columnas->plan();

        if (! $informe['pipeline']) {
            $this->info('No hay pipeline de leads: nada que hacer.');

            return 0;
        }

        foreach ($informe['avisos'] as $aviso) {
            $this->warn($aviso);
        }

        if ($informe['cambios'] === []) {
            $this->info('Columnas de calificados: sin cambios.');

            return 0;
        }

        $this->line($aplicar ? 'Se aplicaron estos cambios:' : 'Ensayo (no se escribe nada); con --aplicar se haría esto:');
        foreach ($informe['cambios'] as $cambio) {
            $this->line(' - ' . $cambio);
        }

        return 0;
    }
}
