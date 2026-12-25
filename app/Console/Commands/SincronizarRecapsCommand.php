<?php

namespace App\Console\Commands;

use App\Jobs\SyncClientRecapJob;
use App\Models\ClientRecap;
use Illuminate\Console\Command;

/**
 * Encola el push de los recaps anuales que todavía no quedaron al día (misión cruzada recap-anual-link).
 *
 * Corre cada hora. Cubre al cliente que se actualiza DESPUÉS de que se publicó su recap (el primer push dio 404 y quedó en
 * `version_vieja`), las caídas del sistema del cliente y las claves que se cargan tarde. Sólo encola: el envío lo hace el
 * worker de la cola `database`, así que este comando termina enseguida aunque haya clientes lentos.
 */
class SincronizarRecapsCommand extends Command
{
    /** @var string */
    protected $signature = 'recaps:sincronizar';

    /** @var string */
    protected $description = 'Encola el push de los recaps anuales cuyo estado no está al día en el sistema del cliente';

    /**
     * Encola un job por cada fila con `synced_version` menor que `state_version`.
     *
     * @return int
     */
    public function handle()
    {
        // Cuántos se encolaron en esta corrida.
        $encolados = 0;

        ClientRecap::query()
            ->whereColumn('synced_version', '<', 'state_version')
            ->chunkById(200, function ($recaps) use (&$encolados) {
                foreach ($recaps as $recap) {
                    SyncClientRecapJob::dispatch($recap->id)->onConnection('database');
                    $encolados++;
                }
            });

        $this->info('Recaps encolados: ' . $encolados);

        return 0;
    }
}
