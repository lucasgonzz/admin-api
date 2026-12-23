<?php

namespace App\Services;

use App\Jobs\BuscarVideosDelBotJob;
use App\Jobs\DescargarVideoDeVideollamadaJob;
use App\Models\Admin;
use App\Models\DiagnosticoGrabacion;
use App\Models\Lead;
use App\Models\LeadCall;
use App\Models\LeadCuestionario;
use App\Models\LeadVideollamadaVideo;
use App\Services\Diagnostico\DiagnosticoWhatsappSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Videos de las videollamadas que graba el bot de Recall (misión videollamada-grabar-video), tanto las del closer como las del diagnóstico web.
 *
 * Ciclo: {@see registrar_bot()} al mandar el bot → {@see buscar()} cuando termina (lo encola el webhook o {@see conciliar()}) → {@see descargar()}
 * a nuestro disco. Nada depende sólo del webhook. La transcripción de una llamada del closer que el webhook no guardó se guarda acá también.
 *
 * Cada bot se registra aparte porque `lead_calls.recall_bot_id` se pisa al mandar otro. Las URL de Recall son firmadas: no se guardan ni se loguean
 * (los errores de Guzzle las traen en el mensaje, así que sólo se anota la clase de la excepción o el estado HTTP).
 */
class VideoDeVideollamadaService
{
    /** Carpeta de los videos dentro del disco. */
    const CARPETA = 'lead_videollamadas';

    /** Minutos entre dos encolados de la misma búsqueda. */
    const MINUTOS_ENTRE_ENCOLADOS = 10;

    /** Minutos tras los cuales una descarga tomada (o encolada) se da por muerta: más que el `$timeout` del job. */
    const MINUTOS_PARA_DAR_POR_MUERTA = 35;

    /** Minutos hasta el próximo intento según la cantidad de fallas; agotada la lista, {@see MINUTOS_DE_REINTENTO_FINAL}. */
    const MINUTOS_DE_REINTENTO = [5, 15, 60, 180];

    /** Cada cuántos minutos se sigue reintentando después. */
    const MINUTOS_DE_REINTENTO_FINAL = 360;

    /** Tamaño que se supone cuando el servidor no lo dice (2 GB). */
    const BYTES_SUPUESTOS = 2147483648;

    /** Texto para un video que Recall ya no tiene. */
    const AVISO_RECALL_LO_BORRO = 'Recall ya borró el video';

    // ------------------------------------------------------------------------------------------
    // Registro de los bots
    // ------------------------------------------------------------------------------------------

    /**
     * Deja la fila `esperando` de un bot recién mandado. Idempotente por bot.
     *
     * @param string   $origen        `llamada` o `diagnostico`.
     * @param string   $bot_id        Id del bot de Recall.
     * @param int|null $lead_id       Lead (null en un diagnóstico sin lead).
     * @param int|null $lead_call_id  Llamada del closer.
     * @param int|null $grabacion_id  Grabación del diagnóstico.
     * @param Carbon   $esperar_desde Desde cuándo tiene sentido consultar (el `join_at` si el bot quedó programado).
     *
     * @return void
     */
    public function registrar_bot(string $origen, string $bot_id, $lead_id, $lead_call_id, $grabacion_id, $esperar_desde): void
    {
        if ($bot_id === '' || LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->exists()) {
            return;
        }

        LeadVideollamadaVideo::create([
            'lead_id'                  => $lead_id !== null ? (int) $lead_id : null,
            'lead_call_id'             => $lead_call_id !== null ? (int) $lead_call_id : null,
            'diagnostico_grabacion_id' => $grabacion_id !== null ? (int) $grabacion_id : null,
            'origen'                   => $origen,
            'recall_bot_id'            => $bot_id,
            'estado'                   => LeadVideollamadaVideo::ESTADO_ESPERANDO,
            'transcripcion_estado'     => $origen === LeadVideollamadaVideo::ORIGEN_DIAGNOSTICO
                ? LeadVideollamadaVideo::TRANSCRIPCION_NO_APLICA
                : LeadVideollamadaVideo::TRANSCRIPCION_PENDIENTE,
            'esperar_desde'            => $esperar_desde,
        ]);
    }

    /**
     * Registra el bot de una llamada del closer, salvo que su lead ya no exista.
     *
     * @param LeadCall $call          Llamada.
     * @param string   $bot_id        Id del bot.
     * @param Carbon   $esperar_desde Desde cuándo consultar.
     *
     * @return void
     */
    public function registrar_de_llamada(LeadCall $call, string $bot_id, $esperar_desde): void
    {
        if (! Lead::query()->whereKey($call->lead_id)->exists()) {
            return;
        }

        $this->registrar_bot(LeadVideollamadaVideo::ORIGEN_LLAMADA, $bot_id, $call->lead_id, $call->id, null, $esperar_desde);
    }

    /**
     * Registra el bot de la grabación de un diagnóstico, salvo que su lead se haya borrado.
     *
     * @param DiagnosticoGrabacion $grabacion     Grabación.
     * @param string               $bot_id        Id del bot.
     * @param Carbon               $esperar_desde Desde cuándo consultar.
     *
     * @return void
     */
    public function registrar_de_grabacion(DiagnosticoGrabacion $grabacion, string $bot_id, $esperar_desde): void
    {
        $lead_id = $grabacion->lead_id !== null
            ? $grabacion->lead_id
            : LeadCuestionario::withTrashed()->whereKey($grabacion->lead_cuestionario_id)->value('lead_id');
        if ($lead_id !== null && ! Lead::query()->whereKey($lead_id)->exists()) {
            return;
        }

        $this->registrar_bot(LeadVideollamadaVideo::ORIGEN_DIAGNOSTICO, $bot_id, $lead_id, null, $grabacion->id, $esperar_desde);
    }

    /**
     * Registra un bot que no tiene fila (mandado antes del deploy) buscándolo en las llamadas y en las grabaciones de diagnóstico.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    private function registrar_desconocido(string $bot_id): void
    {
        $call = LeadCall::query()->where('recall_bot_id', $bot_id)->first();
        if ($call !== null) {
            $this->registrar_de_llamada($call, $bot_id, $call->started_at ?: ($call->updated_at ?: Carbon::now()));

            return;
        }

        $grabacion = DiagnosticoGrabacion::query()->where('recall_bot_id', $bot_id)->orderBy('id', 'desc')->first();
        if ($grabacion !== null) {
            $this->registrar_de_grabacion($grabacion, $bot_id, $grabacion->join_at ?: $grabacion->created_at);
        }
    }

    /**
     * El bot terminó (webhook): sólo encola la búsqueda, sin pedidos a Recall.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    public function al_terminar_el_bot(string $bot_id): void
    {
        if (! LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->exists()) {
            $this->registrar_desconocido($bot_id);
        }
        if (LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->exists()) {
            $this->encolar_busqueda($bot_id);
        }
    }

    /**
     * Anota el encolado y despacha la búsqueda de un bot.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    public function encolar_busqueda(string $bot_id): void
    {
        LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->update(['encolado_at' => Carbon::now()]);
        BuscarVideosDelBotJob::dispatch($bot_id);
    }

    /**
     * La llamada del closer de un bot registrado (sirve aunque otro bot haya pisado `recall_bot_id`).
     *
     * @param string $bot_id Id del bot.
     *
     * @return LeadCall|null
     */
    public function llamada_del_bot(string $bot_id): ?LeadCall
    {
        $call_id = LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->whereNotNull('lead_call_id')->value('lead_call_id');

        return $call_id !== null ? LeadCall::query()->find($call_id) : null;
    }

    /**
     * La transcripción de un bot quedó guardada en su llamada.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    public function transcripcion_guardada(string $bot_id): void
    {
        $this->marcar_transcripcion($bot_id, LeadVideollamadaVideo::TRANSCRIPCION_GUARDADA);
    }

    /**
     * Cambia el estado de la transcripción de las filas de un bot que la esperaban.
     *
     * @param string $bot_id Id del bot.
     * @param string $estado Estado nuevo.
     *
     * @return void
     */
    private function marcar_transcripcion(string $bot_id, string $estado): void
    {
        LeadVideollamadaVideo::query()
            ->where('recall_bot_id', $bot_id)
            ->whereIn('transcripcion_estado', [LeadVideollamadaVideo::TRANSCRIPCION_PENDIENTE, LeadVideollamadaVideo::TRANSCRIPCION_SIN_TEXTO])
            ->update(['transcripcion_estado' => $estado]);
    }

    // ------------------------------------------------------------------------------------------
    // Búsqueda de los videos de un bot
    // ------------------------------------------------------------------------------------------

    /**
     * Consulta a Recall por un bot, completa o crea una fila por grabación, encola las descargas listas y, con el bot terminado, guarda la
     * transcripción pendiente. Repetible sin efectos.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    public function buscar(string $bot_id): void
    {
        $vivas = LeadVideollamadaVideo::query()
            ->where('recall_bot_id', $bot_id)
            ->where('estado', '!=', LeadVideollamadaVideo::ESTADO_CANCELADO)
            ->exists();
        if (! $vivas) {
            return;
        }

        $respuesta = app(RecallService::class)->videos_del_bot($bot_id);
        if ($respuesta['resultado'] === 'falla_momentanea') {
            /* Se reintenta en la próxima vuelta, pero no para siempre. */
            $this->vencer_esperas($bot_id);

            return;
        }
        if ($respuesta['resultado'] === 'no_existe') {
            LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->where('estado', LeadVideollamadaVideo::ESTADO_ESPERANDO)
                ->update(['estado' => LeadVideollamadaVideo::ESTADO_CANCELADO]);
            $this->marcar_transcripcion($bot_id, LeadVideollamadaVideo::TRANSCRIPCION_SIN_TEXTO);

            return;
        }

        $terminado = $this->bot_terminado($bot_id, $respuesta);

        $descargas = DB::transaction(function () use ($bot_id, $respuesta, $terminado) {
            return $this->aplicar_grabaciones($bot_id, $respuesta, $terminado);
        });
        foreach ($descargas as $descarga) {
            DescargarVideoDeVideollamadaJob::dispatch($descarga[0], $descarga[1]);
        }

        if ($terminado) {
            $this->pedir_el_texto_del_diagnostico_cerrado($bot_id);
            $this->guardar_transcripcion($bot_id);
        }
    }

    /**
     * El diagnóstico que terminó `cancelado` (Lucas sacó el bot) o `error` (`fatal` y después `done`) ya no pasa por su circuito, así que su texto
     * se perdería: se marca como pendiente para guardarlo desde acá, con los mismos reintentos que las llamadas.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    private function pedir_el_texto_del_diagnostico_cerrado(string $bot_id): void
    {
        if ($this->grabacion_cerrada_sin_texto($bot_id) === null) {
            return;
        }

        LeadVideollamadaVideo::query()
            ->where('recall_bot_id', $bot_id)
            ->whereIn('transcripcion_estado', [LeadVideollamadaVideo::TRANSCRIPCION_NO_APLICA, LeadVideollamadaVideo::TRANSCRIPCION_SIN_TEXTO])
            ->update(['transcripcion_estado' => LeadVideollamadaVideo::TRANSCRIPCION_PENDIENTE]);
    }

    /**
     * La grabación de diagnóstico de un bot, sólo si está cerrada (`cancelado` o `error`) y todavía no tiene transcripción.
     *
     * @param string $bot_id Id del bot.
     *
     * @return DiagnosticoGrabacion|null
     */
    private function grabacion_cerrada_sin_texto(string $bot_id): ?DiagnosticoGrabacion
    {
        $grabacion_id = LeadVideollamadaVideo::query()
            ->where('recall_bot_id', $bot_id)
            ->where('origen', LeadVideollamadaVideo::ORIGEN_DIAGNOSTICO)
            ->value('diagnostico_grabacion_id');
        $grabacion = $grabacion_id === null ? null : DiagnosticoGrabacion::query()->find($grabacion_id);
        if ($grabacion === null || in_array($grabacion->estado, DiagnosticoGrabacion::ESTADOS_EN_CURSO, true) || $grabacion->estado === DiagnosticoGrabacion::ESTADO_LISTA) {
            return null;
        }

        return trim((string) $grabacion->transcripcion) === '' ? $grabacion : null;
    }

    /**
     * Si el bot ya no va a producir nada más: `done`, o `fatal` de hace más de una hora (después de un `fatal` puede llegar `done`).
     *
     * @param string               $bot_id    Id del bot.
     * @param array<string, mixed> $respuesta Salida de {@see RecallService::videos_del_bot()}.
     *
     * @return bool
     */
    private function bot_terminado(string $bot_id, array $respuesta): bool
    {
        if (in_array($respuesta['codigo'], ['done', 'analysis_done'], true)) {
            return true;
        }
        if ($respuesta['codigo'] !== 'fatal') {
            return false;
        }

        $desde = $this->fecha($respuesta['codigo_at']);
        if ($desde === null) {
            $desde = Carbon::parse(LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->min('esperar_desde') ?: Carbon::now());
        }

        return $desde->lessThanOrEqualTo(Carbon::now()->subHour());
    }

    /**
     * Vuelca las grabaciones de Recall en las filas del bot (bajo candado). La fila que nació con el bot la completa la primera grabación.
     *
     * @param string               $bot_id    Id del bot.
     * @param array<string, mixed> $respuesta Salida de {@see RecallService::videos_del_bot()}.
     * @param bool                 $terminado Si el bot ya terminó.
     *
     * @return array<int, array{0: int, 1: int}> Descargas a encolar: `[id de fila, intento]`.
     */
    private function aplicar_grabaciones(string $bot_id, array $respuesta, bool $terminado): array
    {
        $filas = LeadVideollamadaVideo::query()->where('recall_bot_id', $bot_id)->orderBy('id')->lockForUpdate()->get();
        if ($filas->isEmpty()) {
            return [];
        }

        $abiertos  = [LeadVideollamadaVideo::ESTADO_ESPERANDO, LeadVideollamadaVideo::ESTADO_SIN_VIDEO];
        $descargas = [];
        $base      = $filas->first();

        foreach ($respuesta['videos'] as $video) {
            $fila = $filas->firstWhere('recall_recording_id', $video['recording_id']);
            if ($fila === null) {
                $fila = $filas->first(function ($candidata) use ($abiertos) {
                    return $candidata->recall_recording_id === null && in_array($candidata->estado, $abiertos, true);
                });
            }
            if ($fila === null) {
                $fila = new LeadVideollamadaVideo([
                    'lead_id'                  => $base->lead_id,
                    'lead_call_id'             => $base->lead_call_id,
                    'diagnostico_grabacion_id' => $base->diagnostico_grabacion_id,
                    'origen'                   => $base->origen,
                    'recall_bot_id'            => $bot_id,
                    'estado'                   => LeadVideollamadaVideo::ESTADO_ESPERANDO,
                    'transcripcion_estado'     => $base->transcripcion_estado,
                    'esperar_desde'            => $base->esperar_desde,
                ]);
                $filas->push($fila);
            }
            if (! in_array($fila->estado, $abiertos, true)) {
                continue;
            }

            $grabado    = $this->fecha($video['grabado_at']);
            $completado = $this->fecha($video['completado_at']);

            $fila->recall_recording_id = $video['recording_id'];
            $fila->grabado_at          = $grabado;
            $fila->vence_at            = $this->fecha($video['vence_at']);
            $fila->duracion_segundos   = $grabado !== null && $completado !== null ? max(0, $grabado->diffInSeconds($completado, false)) : null;
            $fila->estado              = LeadVideollamadaVideo::ESTADO_ESPERANDO;
            $fila->error               = null;

            $descargar = false;
            if ($video['url'] !== null && ($video['estado'] === 'done' || $video['estado'] === null)) {
                $fila->estado      = LeadVideollamadaVideo::ESTADO_PENDIENTE;
                $fila->intento     = (int) $fila->intento + 1;
                $fila->encolado_at = Carbon::now();
                $descargar         = true;
            } elseif ($video['estado'] === 'failed') {
                $fila->estado = LeadVideollamadaVideo::ESTADO_SIN_VIDEO;
                $fila->error  = 'Recall no pudo generar el video';
            } elseif ($video['estado'] === 'deleted') {
                $fila->estado   = LeadVideollamadaVideo::ESTADO_ERROR;
                $fila->error    = self::AVISO_RECALL_LO_BORRO;
                $fila->vence_at = Carbon::now();
            } elseif ($video['estado'] === null && $terminado) {
                $fila->estado = LeadVideollamadaVideo::ESTADO_SIN_VIDEO;
                $fila->error  = 'La grabación no tiene video';
            }
            $fila->save();

            if ($descargar) {
                $descargas[] = [(int) $fila->id, (int) $fila->intento];
            }
        }

        foreach ($filas as $fila) {
            if ($fila->estado !== LeadVideollamadaVideo::ESTADO_ESPERANDO) {
                continue;
            }
            if (empty($respuesta['videos']) && $terminado) {
                $motivo      = app(\App\Services\Diagnostico\DiagnosticoGrabacionService::class)->motivo_legible($respuesta['sub_code']);
                $fila->estado = LeadVideollamadaVideo::ESTADO_SIN_VIDEO;
                $fila->error  = mb_substr($motivo !== null ? $motivo : 'Recall no generó ninguna grabación', 0, 255);
                $fila->save();
            }
        }
        $this->vencer_esperas($bot_id);

        return $descargas;
    }

    /**
     * Pasados los días que Recall conserva las grabaciones, una fila que sigue `esperando` queda `error`.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    private function vencer_esperas(string $bot_id): void
    {
        $dias = (int) config('videollamada_videos.dias_en_recall', 7);

        LeadVideollamadaVideo::query()
            ->where('recall_bot_id', $bot_id)
            ->where('estado', LeadVideollamadaVideo::ESTADO_ESPERANDO)
            ->where('esperar_desde', '<', Carbon::now()->subDays($dias))
            ->update(['estado' => LeadVideollamadaVideo::ESTADO_ERROR, 'error' => 'Pasaron ' . $dias . ' días y Recall no entregó el video']);
    }

    /**
     * Guarda la transcripción de la llamada del closer si el webhook no lo hizo. Una falla momentánea la deja `pendiente`. Nunca lanza: no frena
     * al video.
     *
     * @param string $bot_id Id del bot.
     *
     * @return void
     */
    private function guardar_transcripcion(string $bot_id): void
    {
        $pendiente = LeadVideollamadaVideo::query()
            ->where('recall_bot_id', $bot_id)
            ->where('transcripcion_estado', LeadVideollamadaVideo::TRANSCRIPCION_PENDIENTE)
            ->exists();
        if (! $pendiente) {
            return;
        }

        try {
            $call      = $this->llamada_del_bot($bot_id);
            $grabacion = $call === null ? $this->grabacion_cerrada_sin_texto($bot_id) : null;
            if ($call === null && $grabacion === null) {
                $this->marcar_transcripcion($bot_id, LeadVideollamadaVideo::TRANSCRIPCION_SIN_TEXTO);

                return;
            }

            $recall     = app(RecallService::class);
            $utterances = $recall->get_transcript($bot_id);
            $texto      = empty($utterances) ? '' : trim($recall->format_transcript($utterances));
            if ($texto === '') {
                if ($recall->estado_de_la_transcripcion() !== 'falla_momentanea') {
                    $this->marcar_transcripcion($bot_id, LeadVideollamadaVideo::TRANSCRIPCION_SIN_TEXTO);
                }

                return;
            }

            if ($call !== null) {
                app(CallSummaryService::class)->process_transcript_for_call($call, $texto);
            } else {
                /* Sólo el texto: sin reabrir la grabación, sin encolar su procesado y sin dar la reunión por hecha. */
                DiagnosticoGrabacion::query()->whereKey($grabacion->id)->where('estado', $grabacion->estado)->update(['transcripcion' => $texto]);
            }
            $this->transcripcion_guardada($bot_id);
        } catch (\Throwable $e) {
            Log::channel('daily')->error('[VIDEOLLAMADA] No se pudo guardar la transcripción.', ['bot_id' => $bot_id, 'error' => get_class($e)]);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Descarga
    // ------------------------------------------------------------------------------------------

    /**
     * Baja un video a nuestro disco. Sólo lo hace el job cuya ficha (`intento`) es la vigente.
     *
     * @param int $video_id Id de la fila.
     * @param int $intento  Ficha del job.
     *
     * @return void
     */
    public function descargar(int $video_id, int $intento): void
    {
        $video = $this->tomar($video_id, $intento);
        if ($video === null) {
            return;
        }

        $relativa = self::CARPETA . '/tmp/' . $video->id . '-' . $intento . '.part';
        $temporal = Storage::disk('local')->path($relativa);

        try {
            $respuesta = app(RecallService::class)->videos_del_bot((string) $video->recall_bot_id);
            if ($respuesta['resultado'] === 'falla_momentanea') {
                $this->fallar($video, $intento, 'No se pudo hablar con Recall');

                return;
            }

            $grabacion = null;
            foreach ($respuesta['videos'] as $candidata) {
                if ($candidata['recording_id'] === $video->recall_recording_id) {
                    $grabacion = $candidata;
                }
            }
            if ($grabacion === null || $grabacion['estado'] === 'deleted') {
                $this->fallar($video, $intento, self::AVISO_RECALL_LO_BORRO, false);

                return;
            }
            $url = (string) $grabacion['url'];
            if ($url === '') {
                $this->fallar($video, $intento, 'Recall todavía no tiene el video listo');

                return;
            }
            if (strpos($url, 'https://') !== 0) {
                $this->fallar($video, $intento, 'Recall dio un enlace que no es seguro');

                return;
            }

            /* Cuánto pesa: se pide un solo byte y se lee el total. */
            $medida = Http::withHeaders(['Range' => 'bytes=0-0'])->withOptions(['stream' => true, 'connect_timeout' => 20])->timeout(60)->get($url);
            if ($medida->failed()) {
                $this->fallar($video, $intento, 'La descarga falló (HTTP ' . $medida->status() . ')');

                return;
            }
            $anunciado = null;
            if (preg_match('#/(\d+)\s*$#', (string) $medida->header('Content-Range'), $partes) === 1) {
                $anunciado = (int) $partes[1];
            } elseif ($medida->status() === 200 && (int) $medida->header('Content-Length') > 0) {
                $anunciado = (int) $medida->header('Content-Length');
            }

            Storage::disk('local')->makeDirectory(self::CARPETA . '/tmp');
            $necesario = ($anunciado !== null ? $anunciado : self::BYTES_SUPUESTOS) + (int) config('videollamada_videos.reserva_bytes');
            $libre     = app(EspacioEnDisco::class)->libre(dirname($temporal));
            if ($libre < $necesario) {
                $this->fallar($video, $intento, 'No hay lugar en el servidor: hacen falta ' . $this->en_gb($necesario) . ' GB y hay ' . $this->en_gb($libre) . ' GB libres');

                return;
            }

            /* Va directo a disco: nunca se carga el video en memoria. */
            $descarga = Http::withOptions(['connect_timeout' => 20])->timeout(1400)->sink($temporal)->get($url);
            clearstatcache(true, $temporal);
            if ($descarga->status() !== 200 || ! is_file($temporal)) {
                $this->fallar($video, $intento, 'La descarga falló (HTTP ' . $descarga->status() . ')');

                return;
            }
            $bytes = (int) filesize($temporal);
            if ($anunciado !== null && $bytes !== $anunciado) {
                $this->fallar($video, $intento, 'El archivo llegó incompleto');

                return;
            }
            if ((string) file_get_contents($temporal, false, null, 4, 4) !== 'ftyp') {
                $this->fallar($video, $intento, 'Lo que se bajó no es un video mp4');

                return;
            }

            $this->guardar($video, $intento, $temporal, $bytes);
        } catch (\Throwable $e) {
            /* Sólo la clase: el mensaje de Guzzle trae la URL firmada. */
            Log::channel('daily')->warning('[VIDEOLLAMADA] Falló la descarga.', ['video_id' => $video_id, 'error' => get_class($e)]);
            $this->fallar($video, $intento, 'La descarga falló (' . class_basename($e) . ')');
        } finally {
            if (is_file($temporal)) {
                @unlink($temporal);
            }
        }
    }

    /**
     * Toma la fila bajo candado y la deja `descargando`.
     *
     * @param int $video_id Id de la fila.
     * @param int $intento  Ficha del job.
     *
     * @return LeadVideollamadaVideo|null Null si no le toca a este job.
     */
    private function tomar(int $video_id, int $intento): ?LeadVideollamadaVideo
    {
        return DB::transaction(function () use ($video_id, $intento) {
            $video = LeadVideollamadaVideo::query()->lockForUpdate()->find($video_id);
            if ($video === null || (int) $video->intento !== $intento || ! in_array($video->estado, [
                LeadVideollamadaVideo::ESTADO_PENDIENTE, LeadVideollamadaVideo::ESTADO_ERROR, LeadVideollamadaVideo::ESTADO_DESCARGANDO,
            ], true)) {
                return null;
            }
            if ($video->estado === LeadVideollamadaVideo::ESTADO_DESCARGANDO && $video->tomada_at !== null
                && $video->tomada_at->greaterThan(Carbon::now()->subMinutes(self::MINUTOS_PARA_DAR_POR_MUERTA))) {
                return null;
            }
            $video->update(['estado' => LeadVideollamadaVideo::ESTADO_DESCARGANDO, 'tomada_at' => Carbon::now(), 'proximo_intento_at' => null]);

            return $video;
        });
    }

    /**
     * Deja el archivo en su lugar y la fila `listo`. Si la fila ya no está (se borró el lead mientras bajaba), borra el archivo.
     *
     * @param LeadVideollamadaVideo $video    Fila tomada.
     * @param int                   $intento  Ficha del job.
     * @param string                $temporal Ruta absoluta del `.part` validado.
     * @param int                   $bytes    Tamaño.
     *
     * @return void
     */
    private function guardar(LeadVideollamadaVideo $video, int $intento, string $temporal, int $bytes): void
    {
        $disco   = (string) config('videollamada_videos.disco', 'local');
        $carpeta = self::CARPETA . '/' . ($video->lead_id !== null ? $video->lead_id : 'sin-lead') . '/' . $video->id;
        $local   = $this->es_local($disco);
        /* Fuera del disco local se sube sin candado: cada ficha escribe su propio objeto para no pisar el de otra. */
        $ruta = $carpeta . ($local ? '/video.mp4' : '/video-' . $intento . '.mp4');

        if (! $local) {
            $archivo  = fopen($temporal, 'rb');
            $escribio = Storage::disk($disco)->writeStream($ruta, $archivo);
            if (is_resource($archivo)) {
                fclose($archivo);
            }
            if (! $escribio) {
                $this->fallar($video, $intento, 'No se pudo copiar el video al almacenamiento');

                return;
            }
        }

        /* Primero la ficha, con la fila bloqueada, y recién entonces se toca el archivo final. */
        $resultado = DB::transaction(function () use ($video, $intento, $temporal, $bytes, $disco, $local, $carpeta, $ruta) {
            $fila = LeadVideollamadaVideo::query()->lockForUpdate()->find($video->id);
            if ($fila === null || (int) $fila->intento !== $intento || $fila->estado !== LeadVideollamadaVideo::ESTADO_DESCARGANDO) {
                return 'vencida';
            }
            if ($local) {
                Storage::disk($disco)->makeDirectory($carpeta);
                if (! rename($temporal, Storage::disk($disco)->path($ruta))) {
                    return 'sin_mover';
                }
            }
            $fila->update([
                'estado'             => LeadVideollamadaVideo::ESTADO_LISTO,
                'error'              => null,
                'disco'              => $disco,
                'ruta'               => $ruta,
                'bytes'              => $bytes,
                'listo_at'           => Carbon::now(),
                'proximo_intento_at' => null,
                'tomada_at'          => null,
            ]);

            return 'listo';
        });

        if ($resultado === 'sin_mover') {
            $this->fallar($video, $intento, 'No se pudo mover el video a su carpeta');
        } elseif ($resultado === 'vencida' && ! $local) {
            Storage::disk($disco)->delete($ruta);
        }
    }

    /**
     * Anota una descarga fallida y cuándo se reintenta (mientras Recall todavía tenga el video).
     *
     * @param LeadVideollamadaVideo $video        Fila.
     * @param int                   $intento      Ficha del job.
     * @param string                $motivo       Texto para quien mira la ficha.
     * @param bool                  $reintentable false si Recall ya no lo tiene.
     *
     * @return void
     */
    private function fallar(LeadVideollamadaVideo $video, int $intento, string $motivo, bool $reintentable = true): void
    {
        $intentos = (int) $video->intentos + 1;
        $vence    = $this->vencimiento($video);
        $minutos  = isset(self::MINUTOS_DE_REINTENTO[$intentos - 1]) ? self::MINUTOS_DE_REINTENTO[$intentos - 1] : self::MINUTOS_DE_REINTENTO_FINAL;
        $sigue    = $reintentable && $vence !== null && $vence->greaterThan(Carbon::now());

        $cambios = [
            'estado'             => LeadVideollamadaVideo::ESTADO_ERROR,
            'error'              => mb_substr($motivo, 0, 255),
            'intentos'           => $intentos,
            'proximo_intento_at' => $sigue ? Carbon::now()->addMinutes($minutos) : null,
            'tomada_at'          => null,
            'updated_at'         => Carbon::now(),
        ];
        if (! $reintentable) {
            $cambios['vence_at'] = Carbon::now();
        }

        LeadVideollamadaVideo::query()
            ->whereKey($video->id)
            ->where('intento', $intento)
            ->whereIn('estado', [LeadVideollamadaVideo::ESTADO_PENDIENTE, LeadVideollamadaVideo::ESTADO_DESCARGANDO])
            ->update($cambios);
    }

    /**
     * El job de descarga murió (timeout o excepción no atrapada): la fila queda `error` y se reintenta.
     *
     * @param int $video_id Id de la fila.
     * @param int $intento  Ficha del job.
     *
     * @return void
     */
    public function descarga_muerta(int $video_id, int $intento): void
    {
        $video = LeadVideollamadaVideo::query()->find($video_id);
        if ($video !== null) {
            $this->fallar($video, $intento, 'La descarga se cortó antes de terminar');
        }
    }

    // ------------------------------------------------------------------------------------------
    // Conciliador y borrado
    // ------------------------------------------------------------------------------------------

    /**
     * Cubre lo que el webhook no avisó: búsquedas pendientes, transcripciones pendientes, descargas fallidas o colgadas y temporales viejos. Un
     * video `listo` no se toca nunca y no se borra ningún video por antigüedad.
     *
     * @return array{busquedas: int, descargas: int, temporales: int}
     */
    public function conciliar(): array
    {
        $ahora          = Carbon::now();
        $limite_encolado = $ahora->copy()->subMinutes(self::MINUTOS_ENTRE_ENCOLADOS);
        $limite_muerta  = $ahora->copy()->subMinutes(self::MINUTOS_PARA_DAR_POR_MUERTA);

        /* (a) Bots que todavía no dieron su video y cuya hora de entrada ya pasó. */
        $bots = LeadVideollamadaVideo::query()
            ->where('estado', LeadVideollamadaVideo::ESTADO_ESPERANDO)
            ->where('esperar_desde', '<=', $ahora)
            ->where(function ($donde) use ($limite_encolado) {
                $donde->whereNull('encolado_at')->orWhere('encolado_at', '<', $limite_encolado);
            })
            ->pluck('recall_bot_id')->all();

        /* (b) Bots terminados (ya no `esperando`) a los que les falta la transcripción; a las 24 horas se deja de pedir. */
        $sin_texto = LeadVideollamadaVideo::query()
            ->where('transcripcion_estado', LeadVideollamadaVideo::TRANSCRIPCION_PENDIENTE)
            ->whereNotIn('estado', [LeadVideollamadaVideo::ESTADO_ESPERANDO, LeadVideollamadaVideo::ESTADO_CANCELADO])
            ->get();
        foreach ($sin_texto as $video) {
            $referencia = $video->esperar_desde !== null && $video->esperar_desde->greaterThan($video->created_at) ? $video->esperar_desde : $video->created_at;
            if ($referencia->lessThan($ahora->copy()->subDay())) {
                $this->marcar_transcripcion((string) $video->recall_bot_id, LeadVideollamadaVideo::TRANSCRIPCION_SIN_TEXTO);
            } elseif ($video->encolado_at === null || $video->encolado_at->lessThan($limite_encolado)) {
                $bots[] = $video->recall_bot_id;
            }
        }

        $bots = array_values(array_unique($bots));
        foreach ($bots as $bot_id) {
            $this->encolar_busqueda((string) $bot_id);
        }

        /* (c) Descargas huérfanas, fallidas con reintento vencido o colgadas. */
        $videos = LeadVideollamadaVideo::query()
            ->where(function ($donde) use ($ahora, $limite_muerta) {
                $donde->where(function ($pendiente) use ($limite_muerta) {
                    $pendiente->where('estado', LeadVideollamadaVideo::ESTADO_PENDIENTE)->where(function ($cuando) use ($limite_muerta) {
                        $cuando->whereNull('encolado_at')->orWhere('encolado_at', '<', $limite_muerta);
                    });
                })->orWhere(function ($fallida) use ($ahora) {
                    $fallida->where('estado', LeadVideollamadaVideo::ESTADO_ERROR)->where('proximo_intento_at', '<=', $ahora);
                })->orWhere(function ($colgada) use ($limite_muerta) {
                    $colgada->where('estado', LeadVideollamadaVideo::ESTADO_DESCARGANDO)->where(function ($cuando) use ($limite_muerta) {
                        $cuando->whereNull('tomada_at')->orWhere('tomada_at', '<', $limite_muerta);
                    });
                });
            })
            ->orderBy('id')
            ->get();

        $descargas = 0;
        foreach ($videos as $video) {
            if ($this->volver_a_encolar($video)) {
                $descargas++;
            }
        }

        /* (d) Temporales abandonados. */
        $temporales = 0;
        $disco      = Storage::disk('local');
        foreach ($disco->files(self::CARPETA . '/tmp') as $archivo) {
            $ruta = $disco->path($archivo);
            clearstatcache(true, $ruta);
            if (substr($archivo, -5) === '.part' && filemtime($ruta) < $ahora->copy()->subDay()->getTimestamp()) {
                $disco->delete($archivo);
                $temporales++;
            }
        }

        return ['busquedas' => count($bots), 'descargas' => $descargas, 'temporales' => $temporales];
    }

    /**
     * Pone la fila `pendiente` con una ficha nueva y despacha su descarga.
     *
     * @param LeadVideollamadaVideo $video Fila.
     *
     * @return bool false si otro proceso la movió antes.
     */
    private function volver_a_encolar(LeadVideollamadaVideo $video): bool
    {
        $intento   = (int) $video->intento + 1;
        $cambiadas = LeadVideollamadaVideo::query()
            ->whereKey($video->id)
            ->where('intento', (int) $video->intento)
            ->where('estado', $video->estado)
            ->update([
                'estado'             => LeadVideollamadaVideo::ESTADO_PENDIENTE,
                'intento'            => $intento,
                'encolado_at'        => Carbon::now(),
                'tomada_at'          => null,
                'proximo_intento_at' => null,
                'updated_at'         => Carbon::now(),
            ]);
        if ($cambiadas === 0) {
            return false;
        }

        DescargarVideoDeVideollamadaJob::dispatch((int) $video->id, $intento);

        return true;
    }

    /**
     * Borra los archivos y las filas de video de un lead, incluidas las de sus diagnósticos aunque no tengan `lead_id`. Tiene que correr antes de
     * borrar sus llamadas.
     *
     * @param int $lead_id Id del lead.
     *
     * @return void
     */
    public function borrar_del_lead(int $lead_id): void
    {
        $grabaciones = $this->grabaciones_del_lead($lead_id);
        $llamadas    = LeadCall::query()->where('lead_id', $lead_id)->pluck('id')->all();

        $videos = LeadVideollamadaVideo::query()
            ->where(function ($donde) use ($lead_id, $grabaciones, $llamadas) {
                $donde->where('lead_id', $lead_id)
                    ->orWhereIn('diagnostico_grabacion_id', $grabaciones)
                    ->orWhereIn('lead_call_id', $llamadas);
            })
            ->get();
        foreach ($videos as $video) {
            if ((string) $video->ruta !== '') {
                Storage::disk($video->disco ?: 'local')->deleteDirectory(dirname($video->ruta));
            }
            $video->delete();
        }

        Storage::disk((string) config('videollamada_videos.disco', 'local'))->deleteDirectory(self::CARPETA . '/' . $lead_id);
    }

    // ------------------------------------------------------------------------------------------
    // Lo que ve el panel
    // ------------------------------------------------------------------------------------------

    /**
     * Videos y transcripciones de las videollamadas de un lead. Lo del diagnóstico sólo para quien ve la conversación personal.
     *
     * @param int      $lead_id      Id del lead.
     * @param Admin    $admin        Quién mira.
     * @param int|null $lead_call_id Si viene, sólo esa llamada.
     *
     * @return array{videos: array<int, array<string, mixed>>, transcripciones: array<int, array<string, mixed>>}
     */
    public function listar_del_lead(int $lead_id, $admin, ?int $lead_call_id = null): array
    {
        $ve_diagnostico = DiagnosticoWhatsappSettings::puede_ver_la_conversacion($admin);
        $grabaciones    = $this->grabaciones_del_lead($lead_id);

        $consulta = LeadVideollamadaVideo::query()->where(function ($donde) use ($lead_id, $grabaciones) {
            $donde->where('lead_id', $lead_id)->orWhereIn('diagnostico_grabacion_id', $grabaciones);
        });
        if (! $ve_diagnostico) {
            $consulta->where('origen', LeadVideollamadaVideo::ORIGEN_LLAMADA);
        }
        if ($lead_call_id !== null) {
            $consulta->where('lead_call_id', $lead_call_id);
        }

        /* Sin traer el texto a memoria: sólo ids y fechas. */
        $transcripciones = [];
        $llamadas        = LeadCall::query()->where('lead_id', $lead_id)->whereNotNull('transcript')->where('transcript', '!=', '');
        if ($lead_call_id !== null) {
            $llamadas->whereKey($lead_call_id);
        }
        foreach ($llamadas->get(['id', 'started_at', 'scheduled_at', 'created_at']) as $call) {
            $transcripciones[] = $this->item_de_transcripcion('llamada', $call->id, $call->started_at ?: ($call->scheduled_at ?: $call->created_at));
        }
        if ($ve_diagnostico && $lead_call_id === null) {
            $filas = DiagnosticoGrabacion::query()
                ->whereIn('id', $grabaciones)
                ->whereNotNull('transcripcion')->where('transcripcion', '!=', '')
                ->get(['id', 'terminada_at', 'join_at', 'created_at']);
            foreach ($filas as $fila) {
                $transcripciones[] = $this->item_de_transcripcion('diagnostico', $fila->id, $fila->terminada_at ?: ($fila->join_at ?: $fila->created_at));
            }
        }
        usort($transcripciones, function ($a, $b) {
            return strcmp((string) $b['fecha'], (string) $a['fecha']);
        });

        return ['videos' => $this->presentar_lista($consulta), 'transcripciones' => $transcripciones];
    }

    /**
     * Videos de las videollamadas de un diagnóstico (la ruta ya exige ver la conversación personal).
     *
     * @param int $cuestionario_id Id del diagnóstico.
     *
     * @return array<int, array<string, mixed>>|null Null si el diagnóstico no existe.
     */
    public function listar_del_cuestionario(int $cuestionario_id): ?array
    {
        if (! LeadCuestionario::query()->whereKey($cuestionario_id)->exists()) {
            return null;
        }
        $grabaciones = DiagnosticoGrabacion::query()->where('lead_cuestionario_id', $cuestionario_id)->pluck('id')->all();

        return $this->presentar_lista(LeadVideollamadaVideo::query()->whereIn('diagnostico_grabacion_id', $grabaciones));
    }

    /**
     * El texto de una transcripción de un lead.
     *
     * @param int    $lead_id     Id del lead.
     * @param string $origen      `llamada` o `diagnostico`.
     * @param int    $registro_id Id de la llamada o de la grabación.
     * @param Admin  $admin       Quién mira.
     *
     * @return string|null Null si no existe, es de otro lead, no tiene texto o no la puede ver.
     */
    public function transcripcion(int $lead_id, string $origen, int $registro_id, $admin): ?string
    {
        $texto = null;
        if ($origen === LeadVideollamadaVideo::ORIGEN_LLAMADA) {
            $texto = LeadCall::query()->where('lead_id', $lead_id)->whereKey($registro_id)->value('transcript');
        } elseif ($origen === LeadVideollamadaVideo::ORIGEN_DIAGNOSTICO && DiagnosticoWhatsappSettings::puede_ver_la_conversacion($admin)
            && in_array($registro_id, $this->grabaciones_del_lead($lead_id), true)) {
            $texto = DiagnosticoGrabacion::query()->whereKey($registro_id)->value('transcripcion');
        }

        return $texto !== null && (string) $texto !== '' ? (string) $texto : null;
    }

    /**
     * Enlaces firmados para ver y descargar un video.
     *
     * @param int   $video_id Id de la fila.
     * @param Admin $admin    Quién lo pide.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function enlace(int $video_id, $admin): array
    {
        $video = $this->visible($video_id, $admin);
        if ($video === null) {
            return $this->inexistente();
        }
        if ($video->estado !== LeadVideollamadaVideo::ESTADO_LISTO) {
            return ['status' => 409, 'body' => ['message' => 'El video todavía no está listo.', 'code' => 'video_no_listo']];
        }
        if (! $this->archivo_disponible($video)) {
            return $this->inexistente();
        }

        $vence = Carbon::now()->addHours((int) config('videollamada_videos.horas_enlace', 6));

        return ['status' => 200, 'body' => [
            'url'          => URL::temporarySignedRoute('lead.videollamada.video.file', $vence, ['id' => $video->id]),
            'descarga_url' => URL::temporarySignedRoute('lead.videollamada.video.file', $vence, ['id' => $video->id, 'disposition' => 'attachment']),
            'vence_at'     => $vence->toIso8601String(),
        ]];
    }

    /**
     * Vuelve a pedir la descarga de un video que falló.
     *
     * @param int   $video_id Id de la fila.
     * @param Admin $admin    Quién lo pide.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reintentar(int $video_id, $admin): array
    {
        $video = $this->visible($video_id, $admin);
        if ($video === null) {
            return $this->inexistente();
        }
        if (! $this->puede_reintentar($video) || ! $this->volver_a_encolar($video)) {
            return ['status' => 409, 'body' => ['message' => 'Ese video no se puede volver a pedir.', 'code' => 'video_no_reintentable']];
        }

        $video->refresh();
        $video->update(['error' => null]);

        return ['status' => 200, 'body' => ['video' => $this->presentar($video)]];
    }

    /**
     * Ruta absoluta del archivo de un video en un disco local, contenida en la raíz del disco.
     *
     * @param LeadVideollamadaVideo $video Fila.
     *
     * @return string|null Null si no está o cae fuera del disco.
     */
    public function ruta_local(LeadVideollamadaVideo $video): ?string
    {
        if ((string) $video->ruta === '') {
            return null;
        }
        $disco = Storage::disk($video->disco ?: 'local');
        $raiz  = realpath($disco->path(''));
        $ruta  = realpath($disco->path($video->ruta));
        if ($raiz === false || $ruta === false || strpos($ruta, rtrim($raiz, '/') . '/') !== 0 || ! is_file($ruta)) {
            return null;
        }

        return $ruta;
    }

    /**
     * Si el disco es local (archivos en este servidor).
     *
     * @param string $disco Nombre del disco.
     *
     * @return bool
     */
    public function es_local(string $disco): bool
    {
        return config('filesystems.disks.' . $disco . '.driver') === 'local';
    }

    // ------------------------------------------------------------------------------------------
    // Ayudas
    // ------------------------------------------------------------------------------------------

    /**
     * Si el archivo de un video listo está.
     *
     * @param LeadVideollamadaVideo $video Fila.
     *
     * @return bool
     */
    private function archivo_disponible(LeadVideollamadaVideo $video): bool
    {
        $disco = $video->disco ?: 'local';

        return $this->es_local($disco)
            ? $this->ruta_local($video) !== null
            : (string) $video->ruta !== '' && Storage::disk($disco)->exists($video->ruta);
    }

    /**
     * La fila, si existe y el admin la puede ver.
     *
     * @param int   $video_id Id.
     * @param Admin $admin    Quién mira.
     *
     * @return LeadVideollamadaVideo|null
     */
    private function visible(int $video_id, $admin): ?LeadVideollamadaVideo
    {
        $video = LeadVideollamadaVideo::query()->find($video_id);
        if ($video === null || $video->estado === LeadVideollamadaVideo::ESTADO_CANCELADO) {
            return null;
        }
        if ($video->origen === LeadVideollamadaVideo::ORIGEN_DIAGNOSTICO && ! DiagnosticoWhatsappSettings::puede_ver_la_conversacion($admin)) {
            return null;
        }

        return $video;
    }

    /**
     * Respuesta 404 común.
     *
     * @return array{status: int, body: array<string, mixed>}
     */
    private function inexistente(): array
    {
        return ['status' => 404, 'body' => ['message' => 'No hay un video con ese id.', 'code' => 'video_inexistente']];
    }

    /**
     * Ids de las grabaciones de diagnóstico de un lead (por su `lead_id` o por el de su diagnóstico).
     *
     * @param int $lead_id Id del lead.
     *
     * @return array<int, int>
     */
    private function grabaciones_del_lead(int $lead_id): array
    {
        $cuestionarios = LeadCuestionario::withTrashed()->where('lead_id', $lead_id)->pluck('id')->all();

        return DiagnosticoGrabacion::query()
            ->where(function ($donde) use ($lead_id, $cuestionarios) {
                $donde->where('lead_id', $lead_id)->orWhereIn('lead_cuestionario_id', $cuestionarios);
            })
            ->pluck('id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();
    }

    /**
     * Las filas de una consulta como las ve el panel: sin canceladas, la más nueva primero.
     *
     * @param \Illuminate\Database\Eloquent\Builder $consulta
     *
     * @return array<int, array<string, mixed>>
     */
    private function presentar_lista($consulta): array
    {
        $videos = $consulta
            ->where('estado', '!=', LeadVideollamadaVideo::ESTADO_CANCELADO)
            ->orderByRaw('COALESCE(grabado_at, esperar_desde, created_at) DESC')
            ->orderBy('id', 'desc')
            ->get();

        $lista = [];
        foreach ($videos as $video) {
            $lista[] = $this->presentar($video);
        }

        return $lista;
    }

    /**
     * Un video para el panel: nunca ruta, disco, bot ni URL de Recall.
     *
     * @param LeadVideollamadaVideo $video Fila.
     *
     * @return array<string, mixed>
     */
    private function presentar(LeadVideollamadaVideo $video): array
    {
        return [
            'id'                       => (int) $video->id,
            'origen'                   => (string) $video->origen,
            'lead_call_id'             => $video->lead_call_id,
            'diagnostico_grabacion_id' => $video->diagnostico_grabacion_id,
            'estado'                   => (string) $video->estado,
            'error'                    => (string) $video->error !== '' ? (string) $video->error : null,
            'se_reintenta'             => $video->estado === LeadVideollamadaVideo::ESTADO_ERROR && $video->proximo_intento_at !== null,
            'puede_reintentar'         => $this->puede_reintentar($video),
            'bytes'                    => $video->bytes,
            'duracion_segundos'        => $video->duracion_segundos,
            'grabado_at'               => $video->grabado_at !== null ? $video->grabado_at->toIso8601String() : null,
            'listo_at'                 => $video->listo_at !== null ? $video->listo_at->toIso8601String() : null,
        ];
    }

    /**
     * Si tiene sentido volver a pedirlo: falló y Recall todavía lo tiene.
     *
     * @param LeadVideollamadaVideo $video Fila.
     *
     * @return bool
     */
    private function puede_reintentar(LeadVideollamadaVideo $video): bool
    {
        $vence = $this->vencimiento($video);

        return $video->estado === LeadVideollamadaVideo::ESTADO_ERROR && (string) $video->recall_recording_id !== ''
            && $vence !== null && $vence->greaterThan(Carbon::now());
    }

    /**
     * Hasta cuándo tiene Recall el video.
     *
     * @param LeadVideollamadaVideo $video Fila.
     *
     * @return Carbon|null
     */
    private function vencimiento(LeadVideollamadaVideo $video)
    {
        if ($video->vence_at !== null) {
            return $video->vence_at;
        }

        return $video->grabado_at !== null ? $video->grabado_at->copy()->addDays((int) config('videollamada_videos.dias_en_recall', 7)) : null;
    }

    /**
     * Un renglón de la lista de transcripciones.
     *
     * @param string      $origen `llamada` o `diagnostico`.
     * @param int         $id     Id del registro.
     * @param Carbon|null $fecha  Cuándo fue.
     *
     * @return array{origen: string, id: int, fecha: string|null}
     */
    private function item_de_transcripcion(string $origen, $id, $fecha): array
    {
        return ['origen' => $origen, 'id' => (int) $id, 'fecha' => $fecha !== null ? Carbon::parse($fecha)->toIso8601String() : null];
    }

    /**
     * Una fecha de Recall (UTC) en la hora de la aplicación.
     *
     * @param mixed $valor Texto ISO 8601.
     *
     * @return Carbon|null
     */
    private function fecha($valor)
    {
        if (! is_string($valor) || $valor === '') {
            return null;
        }
        try {
            return Carbon::parse($valor)->setTimezone(config('app.timezone'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Bytes en GB con un decimal y coma.
     *
     * @param float $bytes
     *
     * @return string
     */
    private function en_gb($bytes): string
    {
        return number_format($bytes / 1073741824, 1, ',', '.');
    }
}
