<?php

namespace App\Console\Commands;

use App\Jobs\TranscribePersonalAudioJob;
use App\Services\Diagnostico\DiagnosticoAudiosService;
use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use App\Services\WhatsappOutboundAudioTranscriptionService;
use Illuminate\Console\Command;

/**
 * Transcribe los audios viejos de los diagnósticos (misión diagnostico-embudo-propio, U6, 18/12/2026).
 *
 * Los audios que los leads mandaron antes de U6 quedaron sin texto (el interruptor general de transcripción está apagado). Este comando busca los del número
 * personal con `cuerpo` vacío y adjunto, de teléfonos que tienen un diagnóstico no eliminado, de los últimos N días (el `history_sync` incluido), y con
 * `--aplicar` encola `TranscribePersonalAudioJob` (el job hace el UPDATE condicional y no pisa texto).
 *
 * 🔴 GASTA CRÉDITO DE OPENAI (centavos por audio): por eso simula por defecto, imprime cuántos audios son y de qué diagnósticos, y `--aplicar` se niega sin
 * clave. La base no guarda la duración de los audios, así que los minutos no se pueden estimar: se dice.
 *
 *   php artisan diagnostico:transcribir-audios [--dias=60]             simula: cuenta y no encola nada
 *   php artisan diagnostico:transcribir-audios [--dias=60] --aplicar   encola un job por audio
 */
class DiagnosticoTranscribirAudiosCommand extends Command
{
    /** Segundos entre un job y el siguiente: no se le tira una avalancha de audios a OpenAI de golpe (un fallo del job no reintenta). */
    const SEGUNDOS_ENTRE_JOBS = 3;

    /**
     * Nombre y opciones del comando.
     *
     * @var string
     */
    protected $signature = 'diagnostico:transcribir-audios {--dias=60 : Cuántos días hacia atrás se miran} {--aplicar : Encola la transcripción (sin esto sólo simula)}';

    /**
     * Descripción para `php artisan list`.
     *
     * @var string
     */
    protected $description = 'Transcribe con OpenAI los audios viejos de los diagnósticos que quedaron sin texto; simula por defecto (el backfill gasta crédito)';

    /**
     * Ejecuta el comando.
     *
     * @return int
     */
    public function handle(): int
    {
        $dias     = max(1, min(365, (int) $this->option('dias')));
        $aplicar  = (bool) $this->option('aplicar');
        $audios   = (new DiagnosticoAudiosService())->audios_pendientes($dias);
        $con_clave = (new WhatsappOutboundAudioTranscriptionService())->tiene_clave();

        /* Cuántos audios por diagnóstico. */
        $por_diagnostico = [];
        foreach ($audios as $audio) {
            $id = $audio['diagnostico_id'];
            $por_diagnostico[$id] = isset($por_diagnostico[$id]) ? $por_diagnostico[$id] + 1 : 1;
        }
        krsort($por_diagnostico);

        $this->line('Audios por transcribir: ' . count($audios) . ' (últimos ' . $dias . ' días)');
        foreach ($por_diagnostico as $diagnostico_id => $cantidad) {
            $this->line('  diagnóstico #' . $diagnostico_id . ' · ' . $cantidad . ' ' . ($cantidad === 1 ? 'audio' : 'audios'));
        }
        $this->line('Minutos estimados: sin dato (la duración del audio no se guarda en la base; OpenAI cobra por minuto de audio).');

        if (! $aplicar) {
            if (! $con_clave) {
                $this->warn('Ojo: no hay OPENAI_TRANSCRIPTION_API_KEY cargada; con --aplicar no se podría encolar.');
            }
            $this->info('Simulación: no se escribió ni se encoló nada. Corré con --aplicar para encolar la transcripción (gasta crédito de OpenAI).');

            return 0;
        }

        if (! $con_clave) {
            $this->error('No hay OPENAI_TRANSCRIPTION_API_KEY cargada: no se encoló nada.');

            return 1;
        }
        if (! DiagnosticoWhatsappSettings::transcribir_audios_del_diagnostico()) {
            $this->error('La transcripción de audios de diagnósticos está apagada (config cuestionario.transcribir_audios): no se encoló nada.');

            return 1;
        }

        $orden = 0;
        foreach ($audios as $audio) {
            TranscribePersonalAudioJob::dispatch($audio['mensaje_id'])
                ->onConnection('database')
                ->delay(now()->addSeconds($orden * self::SEGUNDOS_ENTRE_JOBS));
            $orden++;
        }
        $this->info('Encolados: ' . $orden);

        return 0;
    }
}
