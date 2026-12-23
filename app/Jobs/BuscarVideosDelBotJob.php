<?php

namespace App\Jobs;

use App\Models\LeadVideollamadaVideo;
use App\Services\VideoDeVideollamadaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Pregunta a Recall por los videos de un bot que terminó (misión videollamada-grabar-video). Idempotente; si falla, el conciliador lo vuelve a encolar.
 */
class BuscarVideosDelBotJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Un solo intento (el conciliador cubre el resto). */
    public $tries = 1;

    /** Segundos máximos: la consulta del bot y la transcripción. */
    public $timeout = 120;

    /** @var string Id del bot de Recall. */
    public $bot_id;

    /**
     * Va siempre por `database` y su cola: con la conexión por defecto (`sync`) correría dentro del webhook.
     *
     * @param string $bot_id Id del bot.
     */
    public function __construct(string $bot_id)
    {
        $this->bot_id = $bot_id;
        $this->onConnection('database');
        $this->onQueue(LeadVideollamadaVideo::COLA);
    }

    /**
     * @param VideoDeVideollamadaService $videos
     *
     * @return void
     */
    public function handle(VideoDeVideollamadaService $videos): void
    {
        try {
            $videos->buscar($this->bot_id);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('[VIDEOLLAMADA] Falló la búsqueda de videos.', ['bot_id' => $this->bot_id, 'error' => get_class($e)]);
        }
    }
}
