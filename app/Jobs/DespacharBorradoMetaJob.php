<?php

namespace App\Jobs;

use App\Models\MetaBorrado;
use App\Services\MetaBorradoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Manda al ERP del cliente la orden de borrar su conexión de Meta (misión meta-conexion-clientes, 10/12/2026).
 *
 * Se despacha con `dispatchAfterResponse()`: Meta recibe su código de confirmación sin esperar al ERP.
 */
class DespacharBorradoMetaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Id del pedido (`meta_borrados.id`).
     *
     * @var int
     */
    protected $borrado_id;

    /**
     * @param  int  $borrado_id
     */
    public function __construct(int $borrado_id)
    {
        $this->borrado_id = $borrado_id;
    }

    /**
     * Ejecuta la orden. Un pedido que ya no existe o ya quedó hecho no se repite.
     *
     * @param  MetaBorradoService  $servicio
     * @return void
     */
    public function handle(MetaBorradoService $servicio): void
    {
        $borrado = MetaBorrado::find($this->borrado_id);
        if (! $borrado || $borrado->estado === 'hecho') {
            return;
        }

        $servicio->ejecutar($borrado);
    }
}
