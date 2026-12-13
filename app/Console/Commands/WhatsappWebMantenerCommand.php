<?php

namespace App\Console\Commands;

use App\Services\WhatsappWeb\WhatsappWebColaService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Mantenimiento de la cola de WhatsApp Web (misión diagnostico-whatsapp-auto, 13/12/2026): cada minuto pasa a `vencido` lo que nadie tomó a
 * tiempo y a `incierto` lo que el worker reclamó y nunca reportó (lease vencido). Se agenda en `App\Console\Kernel`.
 */
class WhatsappWebMantenerCommand extends Command
{
    /**
     * Nombre del comando.
     *
     * @var string
     */
    protected $signature = 'whatsapp-web:mantener';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Vence los envíos de WhatsApp Web que nadie tomó y deja inciertos los que el worker no reportó';

    /**
     * Ejecuta el mantenimiento.
     *
     * @param WhatsappWebColaService $cola Servicio de la cola.
     *
     * @return int Siempre 0.
     */
    public function handle(WhatsappWebColaService $cola): int
    {
        $resultado = $cola->mantener(Carbon::now());

        $this->line('Vencidos: ' . $resultado['vencidos'] . ' · inciertos por lease vencido: ' . $resultado['inciertos'] . '.');

        return 0;
    }
}
