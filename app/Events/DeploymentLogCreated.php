<?php

namespace App\Events;

use App\Models\DeploymentLog;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Se dispara cuando se escribe una nueva línea de log de deployment. Hoy NO se difunde en vivo.
 *
 * No implementa ShouldBroadcast a propósito: con esa interfaz cada línea de log encolaba un job de
 * difusión, Pusher rechaza los mensajes de más de 10 KB y esos jobs se acumulaban en failed_jobs.
 * Además nadie escucha el canal: el panel (admin-spa) consulta los logs por polling.
 * Antes de volver a difundirlo hay que acotar el payload de broadcastWith() por debajo de ese tope.
 */
class DeploymentLogCreated
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Línea de log creada.
     *
     * @var DeploymentLog
     */
    public $log;

    /**
     * @param  DeploymentLog  $log
     */
    public function __construct(DeploymentLog $log)
    {
        $this->log = $log;
    }

    /**
     * Canal privado por ID de upgrade.
     *
     * @return PrivateChannel
     */
    public function broadcastOn()
    {
        return new PrivateChannel('deployment.' . $this->log->client_version_upgrade_id);
    }

    /**
     * Nombre del evento para Echo.
     *
     * @return string
     */
    public function broadcastAs()
    {
        return 'log.created';
    }

    /**
     * Payload enviado al frontend.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith()
    {
        return [
            'log' => $this->log,
        ];
    }
}
