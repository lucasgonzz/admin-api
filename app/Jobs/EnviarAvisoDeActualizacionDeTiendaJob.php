<?php

namespace App\Jobs;

use App\Models\ClientEcommerceInstallation;
use App\Models\ClientUpgradeNotice;
use App\Services\AvisoDeActualizacionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Saca del pipeline de tienda (y de la verificación de soporte) todo lo que el aviso de tienda consulta y manda
 * para afuera: la tienda, GitHub, el SMTP y Kapso. Mismo molde que `EnviarAvisoDeActualizacionJob`.
 */
class EnviarAvisoDeActualizacionDeTiendaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Conexión explícita: con `QUEUE_CONNECTION=sync` el job correría adentro del deploy.
     */
    const CONEXION_DE_COLA = 'database';

    /**
     * Un solo intento: lo que quede debiendo queda escrito en la fila del aviso.
     *
     * @var int
     */
    public $tries = 1;

    /**
     * Techo del job.
     *
     * @var int
     */
    public $timeout = 120;

    /**
     * Id de la corrida de tienda que terminó bien.
     *
     * @var int
     */
    private $client_ecommerce_installation_id;

    /**
     * @param int $client_ecommerce_installation_id Id de la corrida.
     */
    public function __construct(int $client_ecommerce_installation_id)
    {
        $this->client_ecommerce_installation_id = $client_ecommerce_installation_id;
        $this->connection = self::CONEXION_DE_COLA;
    }

    /**
     * Corrida sobre la que va a avisar.
     *
     * @return int
     */
    public function installation_id(): int
    {
        return $this->client_ecommerce_installation_id;
    }

    /**
     * Evalúa y manda el aviso. No deja escapar nada: el despliegue ya salió bien.
     *
     * @param AvisoDeActualizacionService $service Inyectado por el contenedor.
     *
     * @return void
     */
    public function handle(AvisoDeActualizacionService $service): void
    {
        try {
            $installation = ClientEcommerceInstallation::find($this->client_ecommerce_installation_id);

            if (! $installation instanceof ClientEcommerceInstallation) {
                Log::channel('daily')->warning('EnviarAvisoDeActualizacionDeTiendaJob: la corrida ya no existe.', [
                    'client_ecommerce_installation_id' => $this->client_ecommerce_installation_id,
                ]);

                return;
            }

            $service->avisar_tienda($installation);
        } catch (\Throwable $exception) {
            Log::channel('daily')->error('EnviarAvisoDeActualizacionDeTiendaJob: se cayó el aviso.', [
                'client_ecommerce_installation_id' => $this->client_ecommerce_installation_id,
                'error'                            => $exception->getMessage(),
            ]);

            $this->dejar_el_motivo_escrito($exception->getMessage());
        }
    }

    /**
     * Último recurso si el servicio se cayó antes de escribir el motivo. No pisa una fila ya resuelta.
     *
     * @param string $motivo
     *
     * @return void
     */
    private function dejar_el_motivo_escrito(string $motivo): void
    {
        try {
            ClientUpgradeNotice::where('client_ecommerce_installation_id', $this->client_ecommerce_installation_id)
                ->whereNull('mail_enviado_at')
                ->whereIn('estado', [
                    ClientUpgradeNotice::ESTADO_PENDIENTE,
                    ClientUpgradeNotice::ESTADO_ENVIANDO,
                ])
                ->update([
                    'estado' => ClientUpgradeNotice::ESTADO_ERROR,
                    'error'  => $motivo,
                ]);
        } catch (\Throwable $ignorado) {
            // Si ni siquiera se puede escribir la fila, el log de arriba es todo lo que queda.
        }
    }
}
