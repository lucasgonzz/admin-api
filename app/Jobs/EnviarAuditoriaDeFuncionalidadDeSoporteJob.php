<?php

namespace App\Jobs;

use App\Services\AuditoriaDeFuncionalidadDeSoporteService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** El job comparte la base del Admin con la transacción que confirma el inicio. */
class EnviarAuditoriaDeFuncionalidadDeSoporteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 2;
    public $timeout = 60;
    public $audit_id;

    /** Lleva solo la referencia de auditoría, sin copiar la conversación a la cola. */
    public function __construct(int $audit_id)
    {
        $this->audit_id = $audit_id;
        $this->onConnection('database');
    }

    /** Reconcilia el trabajo de correo en el servicio que conoce el estado persistido. */
    public function handle(AuditoriaDeFuncionalidadDeSoporteService $service): void
    {
        $service->enviar($this->audit_id, $this->attempts() > 1);
    }
}
