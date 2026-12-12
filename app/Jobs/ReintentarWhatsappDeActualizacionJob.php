<?php

namespace App\Jobs;

use App\Models\ClientUpgradeNotice;
use App\Services\AvisoDeActualizacionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** Despacha la plantilla cuando Meta rechazó inequívocamente el texto libre por ventana cerrada. */
class ReintentarWhatsappDeActualizacionJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    /** Un nuevo intento incierto se concilia con el proveedor. */
    public $tries = 1;

    /** Identificador del aviso que ya tiene el correo enviado. */
    private $notice_id;

    /** @param int $notice_id Identificador del aviso de actualización. */
    public function __construct(int $notice_id)
    {
        $this->notice_id = $notice_id;
    }

    /** @param AvisoDeActualizacionService $service Servicio que reclama el aviso antes de enviar. */
    public function handle(AvisoDeActualizacionService $service): void
    {
        $notice = ClientUpgradeNotice::find($this->notice_id);
        if ($notice !== null && $notice->mail_enviado_at !== null && $notice->whatsapp_delivery_status === 'ventana_cerrada') {
            $service->reintentar($notice);
        }
    }
}
