<?php

namespace App\Console\Commands;

use App\Services\VideoDeVideollamadaService;
use Illuminate\Console\Command;

/**
 * Cada 5 minutos: cubre lo que el webhook de Recall no avisó y reintenta las descargas de video (misión videollamada-grabar-video).
 */
class VideollamadasConciliarVideosCommand extends Command
{
    /** @var string */
    protected $signature = 'videollamadas:conciliar-videos';

    /** @var string */
    protected $description = 'Concilia con Recall los videos y transcripciones de las videollamadas';

    /**
     * @param VideoDeVideollamadaService $videos
     *
     * @return int
     */
    public function handle(VideoDeVideollamadaService $videos): int
    {
        $cuenta = $videos->conciliar();
        $this->info('Búsquedas: ' . $cuenta['busquedas'] . ' · descargas: ' . $cuenta['descargas'] . ' · temporales borrados: ' . $cuenta['temporales']);

        return 0;
    }
}
