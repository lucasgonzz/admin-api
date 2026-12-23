<?php

namespace App\Console\Commands;

use App\Services\SupportUnansweredAlertService;
use Illuminate\Console\Command;

/**
 * Avisa por WhatsApp los mensajes de soporte que llevan demasiado sin respuesta.
 *
 * {@see SupportUnansweredAlertService}
 */
class NotifyUnansweredSupport extends Command
{
    /** @var string */
    protected $signature = 'support:notify-unanswered
        {--probar : Manda una plantilla de prueba a los suscritos e imprime si Meta la aceptó}';

    /** @var string */
    protected $description = 'Avisa cuando un mensaje de un usuario o empleado queda sin respuesta en soporte.';

    /**
     * @param SupportUnansweredAlertService $service
     *
     * @return int
     */
    public function handle(SupportUnansweredAlertService $service): int
    {
        if (! $this->option('probar')) {
            $service->run();

            return 0;
        }

        $results = $service->test_channel();
        if (empty($results)) {
            $this->warn('No hay operadores suscritos con teléfono cargado.');
        }
        foreach ($results as $result) {
            $this->line($result['admin'] . ': ' . ($result['accepted'] ? 'aceptado ' : 'rechazado ') . $result['detail']);
        }

        return 0;
    }
}
