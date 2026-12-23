<?php

namespace App\Jobs;

use App\Services\Diagnostico\DiagnosticoGrabacionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Procesa la grabación de la videollamada de un diagnóstico cuando el bot de Recall terminó (misión diagnostico-embudo-propio, U4): baja la transcripción
 * y deja la grabación `lista` (sin resumen, misión videollamada-grabar-video). Lo encola el webhook de Recall (`bot.done`) o el conciliador. Es idempotente: una grabación ya final no se toca.
 *
 * Un solo intento: si Recall no devuelve transcripción la grabación queda `error` con el motivo y el conciliador no la reintenta en loop.
 */
class ProcesarGrabacionDelDiagnosticoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Un solo intento (el estado `error` dice qué pasó). */
    public $tries = 1;

    /** Segundos máximos: la transcripción de Recall. */
    public $timeout = 240;

    /** @var int Id de la grabación (`diagnostico_grabaciones.id`). */
    public $grabacion_id;

    /**
     * @param int $grabacion_id Id de la grabación a procesar.
     */
    public function __construct(int $grabacion_id)
    {
        $this->grabacion_id = $grabacion_id;
    }

    /**
     * Procesa la grabación. No lanza: un fallo queda en el log y la fila conserva su estado.
     *
     * @return void
     */
    public function handle(): void
    {
        try {
            app(DiagnosticoGrabacionService::class)->procesar($this->grabacion_id);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('Diagnóstico: falló el procesado de la grabación.', ['grabacion_id' => $this->grabacion_id, 'error' => $e->getMessage()]);
        }
    }
}
