<?php

namespace App\Console\Commands;

use App\Services\MetaVideoEdicionService;
use Illuminate\Console\Command;

/**
 * `meta-videos:limpiar`: borra el video crudo de lo que Lucas ya editó o rechazó hace 30 días o más (misión
 * `meta-campanas-agente`, etapa E4). Deja `crudo_borrado_at`; el editado no se toca. Corre una vez por día desde el Kernel.
 */
class LimpiarVideosMeta extends Command
{
    /** @var string */
    protected $signature = 'meta-videos:limpiar';

    /** @var string */
    protected $description = 'Borra el crudo de los videos de Meta editados o rechazados hace 30 días o más y limpia lo abandonado';

    /**
     * @param MetaVideoEdicionService $servicio
     *
     * @return int
     */
    public function handle(MetaVideoEdicionService $servicio)
    {
        $borrados = $servicio->limpiar();

        $this->info('Crudos borrados: ' . $borrados);

        return 0;
    }
}
