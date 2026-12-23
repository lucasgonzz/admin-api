<?php

namespace App\Jobs;

use App\Models\LeadVideollamadaVideo;
use App\Services\VideoDeVideollamadaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Baja un video de Recall a nuestro disco (misión videollamada-grabar-video).
 */
class DescargarVideoDeVideollamadaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Un solo intento: los reintentos los agenda la fila. */
    public $tries = 1;

    /** Segundos máximos; el worker usa el mismo y los dos quedan debajo del `retry_after` (2400). */
    public $timeout = 1500;

    /** @var int Id de la fila de video. */
    public $video_id;

    /** @var int Ficha del job: si la fila tiene otra, este job no hace nada. */
    public $intento;

    /**
     * @param int $video_id Id de la fila.
     * @param int $intento  Ficha vigente.
     */
    public function __construct(int $video_id, int $intento)
    {
        $this->video_id = $video_id;
        $this->intento  = $intento;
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
        $videos->descargar($this->video_id, $this->intento);
    }

    /**
     * El job murió (timeout o excepción): la fila queda `error` y se reintenta.
     *
     * @param \Throwable $e
     *
     * @return void
     */
    public function failed(\Throwable $e): void
    {
        app(VideoDeVideollamadaService::class)->descarga_muerta($this->video_id, $this->intento);
    }
}
