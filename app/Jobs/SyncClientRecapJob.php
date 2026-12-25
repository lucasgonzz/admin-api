<?php

namespace App\Jobs;

use App\Models\ClientRecap;
use App\Services\ClientRecapSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Empuja el estado de un recap anual al sistema de su cliente, fuera del request que lo cambió
 * (misión cruzada recap-anual-link, contrato C2).
 *
 * 🔴 Calcado de `SyncClientSessionLockJob`: se despacha SIEMPRE con `->onConnection('database')`. `QUEUE_CONNECTION` vale
 * `sync` en la máquina de Lucas y un `dispatch()` pelado correría esto adentro del request que publicó o que registró la vista
 * (una persona mirando su recap esperando 10 s a un sistema caído). Lo levanta el `queue:work database` del scheduler.
 *
 * Se serializa el ID y no el modelo: entre el despacho y la ejecución el estado puede haber cambiado, y el job siempre lee lo
 * último al correr. No lanza nunca y no reintenta: el reintento es el comando horario `recaps:sincronizar`.
 */
class SyncClientRecapJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Un solo intento de cola: el comando horario vuelve a encolar lo que no quedó al día.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * Id de la fila de `client_recaps`.
     *
     * @var int
     */
    private $recap_id;

    /**
     * @param ClientRecap|int $recap Fila del recap o su id.
     */
    public function __construct($recap)
    {
        if ($recap instanceof ClientRecap) {
            $recap = $recap->id;
        }

        $this->recap_id = (int) $recap;
    }

    /**
     * Lee el recap al momento de correr y empuja su estado.
     *
     * @param ClientRecapSyncService $service Servicio que hace el push.
     *
     * @return void
     */
    public function handle(ClientRecapSyncService $service)
    {
        try {
            $recap = ClientRecap::find($this->recap_id);

            if ($recap === null) {
                Log::warning('SyncClientRecapJob: el recap ya no existe.', ['recap_id' => $this->recap_id]);

                return;
            }

            // El servicio no lanza nunca: todos los desenlaces quedan escritos en la fila.
            $service->sync($recap);
        } catch (\Throwable $error) {
            // Red de seguridad: un job de este tipo no tiene que dejar un fallo en la cola ni tumbar el worker.
            Log::warning('SyncClientRecapJob: error inesperado.', ['recap_id' => $this->recap_id, 'error' => get_class($error)]);
        }
    }
}
