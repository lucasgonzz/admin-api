<?php

namespace App\Services\Diagnostico;

use App\Services\WhatsappOutboundAudioTranscriptionService;
use Illuminate\Support\Facades\DB;

/**
 * Qué audios del WhatsApp personal se transcriben con OpenAI por ser de un diagnóstico (misión diagnostico-embudo-propio, U6).
 *
 * Los audios de los chats personales de Lucas sólo se transcribían con el interruptor general `WHATSAPP_OUTBOUND_AUDIO_TRANSCRIPTION`, apagado en producción.
 * Los del diagnóstico web son lo que la persona cuenta de su negocio y el agente tiene que poder leerlos, así que se transcriben aunque ese interruptor esté
 * apagado, **sólo** si el teléfono del chat tiene un diagnóstico no eliminado y hay clave de OpenAI. Los demás chats personales siguen sin ir a OpenAI.
 *
 * El teléfono se compara por los últimos 10 dígitos, como el resto del módulo (el chat guarda `+549…` y el diagnóstico puede traer otro formato).
 */
class DiagnosticoAudiosService
{
    /**
     * Si el audio de un chat se transcribe: el interruptor general prendido (con clave) o el teléfono tiene un diagnóstico y la transcripción de diagnósticos
     * está habilitada. Es el gate de los tres caminos (webhook, envío de Lucas y job).
     *
     * @param string|null $chat_telefono Teléfono del chat del número personal.
     *
     * @return bool
     */
    public function debe_transcribir($chat_telefono): bool
    {
        if ((new WhatsappOutboundAudioTranscriptionService())->is_enabled()) {
            return true;
        }

        return DiagnosticoWhatsappSettings::transcribir_audios_del_diagnostico() && $this->tiene_diagnostico((string) $chat_telefono);
    }

    /**
     * Si un teléfono tiene un diagnóstico no eliminado (cualquier resultado, ensayo incluido: el teléfono ya está en la base del diagnóstico).
     *
     * @param string $telefono Teléfono en cualquier formato.
     *
     * @return bool
     */
    public function tiene_diagnostico(string $telefono): bool
    {
        $clave = $this->ultimos_diez_digitos($telefono);
        if (strlen($clave) < 7) {
            return false;
        }

        /* Se filtra en SQL por el final del número y se confirma por los 10 dígitos (un formato con espacios o guiones en el medio no engaña). */
        $candidatos = DB::table('lead_cuestionarios')
            ->whereNull('eliminado_at') // El DB::table no pasa por el SoftDeletes del modelo: se filtra a mano.
            ->where('telefono', 'like', '%' . substr($clave, -4))
            ->pluck('telefono');

        foreach ($candidatos as $candidato) {
            if ($this->ultimos_diez_digitos((string) $candidato) === $clave) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los audios sin transcribir de teléfonos de diagnósticos: de cualquier dirección y origen (el `history_sync` incluido), con `cuerpo` vacío y adjunto,
     * de los últimos `dias` días.
     *
     * @param int $dias Días hacia atrás.
     *
     * @return array<int, array{mensaje_id: int, diagnostico_id: int}> Un elemento por audio, del más viejo al más nuevo; `diagnostico_id` es el diagnóstico más
     *                                                               nuevo de ese teléfono.
     */
    public function audios_pendientes(int $dias): array
    {
        /* Diagnósticos no eliminados por los últimos 10 dígitos del teléfono: el más nuevo gana. */
        $por_telefono = [];
        foreach (DB::table('lead_cuestionarios')->whereNull('eliminado_at')->orderBy('id')->get(['id', 'telefono']) as $fila) {
            $por_telefono[$this->ultimos_diez_digitos((string) $fila->telefono)] = (int) $fila->id;
        }

        $audios = DB::table('whatsapp_personal_messages')
            ->where('tipo', 'audio')
            ->where(function ($consulta) {
                $consulta->whereNull('cuerpo')->orWhere('cuerpo', '');
            })
            ->whereNotNull('media_id')
            ->where('media_id', '!=', '')
            ->where('sent_at', '>=', now()->subDays($dias)->toDateTimeString())
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get(['id', 'chat_telefono']);

        $pendientes = [];
        foreach ($audios as $audio) {
            $clave = $this->ultimos_diez_digitos((string) $audio->chat_telefono);
            if (isset($por_telefono[$clave])) {
                $pendientes[] = ['mensaje_id' => (int) $audio->id, 'diagnostico_id' => $por_telefono[$clave]];
            }
        }

        return $pendientes;
    }

    /**
     * Los últimos 10 dígitos de un teléfono.
     *
     * @param string $telefono Teléfono en cualquier formato.
     *
     * @return string
     */
    private function ultimos_diez_digitos(string $telefono): string
    {
        return substr((string) preg_replace('/\D+/', '', $telefono), -10);
    }
}
