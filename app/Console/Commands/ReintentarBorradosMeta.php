<?php

namespace App\Console\Commands;

use App\Models\MetaBorrado;
use App\Services\MetaBorradoService;
use Illuminate\Console\Command;

/**
 * Reintenta las órdenes de borrado de Meta que el ERP del cliente no pudo atender (misión meta-conexion-clientes).
 *
 * Sólo las `fallido` creadas dentro de `services.meta_clientes.borrado_reintento_dias` (7 por defecto).
 */
class ReintentarBorradosMeta extends Command
{
    /** @var string */
    protected $signature = 'meta:reintentar-borrados';

    /** @var string */
    protected $description = 'Reintenta las órdenes de borrado de datos de Meta que el ERP del cliente no atendió';

    /**
     * @param  MetaBorradoService  $servicio
     * @return int
     */
    public function handle(MetaBorradoService $servicio): int
    {
        // Primero la purga: un token sin canjear no se guarda más allá de su ticket.
        $purgadas = $servicio->purgar_tokens_vencidos();

        $dias = (int) config('services.meta_clientes.borrado_reintento_dias', 7);
        $dias = $dias > 0 ? $dias : 7;

        $pendientes = MetaBorrado::query()
            ->where('estado', 'fallido')
            ->where('created_at', '>=', now()->subDays($dias))
            ->orderBy('id')
            ->get();

        foreach ($pendientes as $borrado) {
            $servicio->ejecutar($borrado);
        }

        $this->info('Borrados de Meta reintentados: ' . $pendientes->count() . '; tokens vencidos purgados: ' . $purgadas);

        return 0;
    }
}
