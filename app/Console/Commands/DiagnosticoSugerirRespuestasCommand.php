<?php

namespace App\Console\Commands;

use App\Services\Diagnostico\DiagnosticoSugerenciaService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Sugerencias de respuesta para los leads del diagnóstico web que le contestaron a Lucas (misión diagnostico-whatsapp-auto, 13/12/2026).
 *
 * Cada minuto busca los chats del número personal cuyo último mensaje es un entrante de un lead con diagnóstico (no ensayo, de los últimos 30 días) y, si
 * todavía no hay sugerencia para ese mensaje, le pide una a la IA, la deja `lista` y avisa por push a Lucas (hasta 3 por corrida). NUNCA manda nada:
 * Lucas la lee, la edita y la aprueba desde la conversación del diagnóstico. Lo agenda `App\Console\Kernel`. El webhook del número personal NO dispara
 * esto a propósito: su contrato prohíbe que un entrante genere otra cosa que su guardado.
 */
class DiagnosticoSugerirRespuestasCommand extends Command
{
    /**
     * Nombre del comando.
     *
     * @var string
     */
    protected $signature = 'diagnostico:sugerir-respuestas';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Arma con IA la respuesta sugerida a los leads del diagnóstico que le contestaron a Lucas y le avisa por push (no envía nada)';

    /**
     * Ejecuta una corrida.
     *
     * @param DiagnosticoSugerenciaService $servicio Servicio de las sugerencias.
     *
     * @return int Siempre 0: un fallo de la IA queda en la sugerencia, no corta el comando.
     */
    public function handle(DiagnosticoSugerenciaService $servicio): int
    {
        $generadas = $servicio->procesar_pendientes(Carbon::now());

        $this->line('Sugerencias generadas: ' . $generadas . '.');

        return 0;
    }
}
