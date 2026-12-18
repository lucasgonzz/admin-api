<?php

namespace App\Console\Commands;

use App\Services\Diagnostico\DiagnosticoGrabacionService;
use Illuminate\Console\Command;

/**
 * Concilia con Recall las grabaciones de videollamada de los diagnósticos que siguen en curso (misión diagnostico-embudo-propio, U4). Corre cada 5
 * minutos: cubre el webhook que no llegó (bot terminado sin procesar, bot caído) y da por perdido al bot programado que nunca entró.
 *
 *   php artisan diagnostico:grabaciones-conciliar
 */
class DiagnosticoGrabacionesConciliarCommand extends Command
{
    /**
     * Nombre del comando.
     *
     * @var string
     */
    protected $signature = 'diagnostico:grabaciones-conciliar';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Concilia con Recall las grabaciones de videollamada de los diagnósticos que siguen en curso (menos de 24 h)';

    /**
     * Ejecuta el comando.
     *
     * @return int
     */
    public function handle(): int
    {
        $cuenta = app(DiagnosticoGrabacionService::class)->conciliar();

        $this->info('Grabaciones revisadas: ' . $cuenta['revisadas'] . ' · procesadas: ' . $cuenta['procesadas'] . ' · con error: ' . $cuenta['con_error'] . ' · actualizadas: ' . $cuenta['actualizadas']);

        return 0;
    }
}
