<?php

namespace Tests\Feature\VideollamadaVideos;

use App\Models\Lead;
use App\Models\LeadCall;
use App\Models\RecallConfig;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\DiagnosticoEmbudoPropio\BaseDelEmbudoPropio;

/**
 * Entorno común de los tests de la misión videollamada-grabar-video: Recall simulado (bots, grabaciones, video y transcripción), cola y disco
 * simulados, Lucas logueado y registro de todo lo que se escribe en el log. No es un test.
 *
 * Los nombres nuevos (tabla, jobs, comandos) van como literales o por su clase: antes de la implementación cada test falla porque no existen.
 */
abstract class BaseDeVideosDeVideollamada extends BaseDelEmbudoPropio
{
    /** Base de la API de Recall. */
    const RECALL = 'https://us-west-2.recall.ai/api/v1';

    /** Host de las URL firmadas simuladas (video y transcripción). */
    const ARCHIVOS = 'https://recall-videos.test/';

    /** Link de Meet de las pruebas. */
    const MEET = 'https://meet.google.com/abc-defg-hij';

    /** Cola donde corren los jobs nuevos. */
    const COLA = 'videollamadas-video';

    /** @var array<string, array<string, mixed>> Bots de Recall por id: `codigo`, `codigo_at`, `sub_code`, `recordings`, `http`, `texto`, `transcript_http`. */
    protected $bots = [];

    /** @var array<string, array<string, mixed>> Archivos de video por id de grabación: `contenido`, `anunciado`, `status`. */
    protected $archivos = [];

    /** @var int Contador de bots dados de alta. */
    protected $bots_creados = 0;

    /** @var int Contador de consultas del bot (cada una firma URL distintas). */
    protected $firmas = 0;

    /** @var array<int, string> Todo lo que se escribió en el log (mensaje + contexto). */
    protected $registro = [];

    /**
     * Deja Recall configurado y simulado, la cola y el disco `local` simulados y Lucas como único que ve la conversación.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id],
            'services.deepseek.api_key'           => 'sk-deepseek-videos',
            'services.deepseek.base_url'          => 'https://api.deepseek.com/anthropic',
        ]);

        RecallConfig::query()->update(['is_active' => false]);
        RecallConfig::create(['recall_api_key' => 'clave-recall-de-prueba', 'webhook_secret' => null, 'is_active' => true]);

        Queue::fake();
        Storage::fake('local');

        Event::listen(MessageLogged::class, function (MessageLogged $evento) {
            $this->registro[] = $evento->message . ' ' . json_encode($evento->context, JSON_UNESCAPED_SLASHES);
        });

        $this->simular_recall();
    }

    /**
     * Cambia el cliente HTTP por uno con Recall, sus archivos firmados, DeepSeek, Google y Meta simulados.
     *
     * @return void
     */
    protected function simular_recall(): void
    {
        Http::swap(new Factory());
        Http::fake(function (Request $request) {
            $url = (string) $request->url();

            if ($request->method() === 'POST' && $url === self::RECALL . '/bot/') {
                $this->bots_creados++;

                return Http::response(['id' => 'bot-' . $this->bots_creados], 201);
            }

            if ($request->method() === 'GET' && preg_match('#/api/v1/bot/([^/]+)/$#', $url, $partes) === 1) {
                return $this->responder_bot($partes[1]);
            }

            if (strpos($url, self::ARCHIVOS . 'transcript-') === 0) {
                $bot_id = substr(explode('.json', $url)[0], strlen(self::ARCHIVOS . 'transcript-'));
                $bot    = $this->bots[$bot_id];
                if ($bot['transcript_http'] >= 400) {
                    return Http::response('', $bot['transcript_http']);
                }

                return Http::response([['speaker' => 'Lucas', 'words' => [['text' => $bot['texto']]]]], 200);
            }

            if (strpos($url, self::ARCHIVOS) === 0) {
                $id      = basename((string) parse_url($url, PHP_URL_PATH), '.mp4');
                $archivo = $this->archivos[$id];
                if ($archivo['status'] >= 400) {
                    return Http::response('', $archivo['status']);
                }
                if ($request->hasHeader('Range')) {
                    $total = $archivo['anunciado'] !== null ? $archivo['anunciado'] : strlen($archivo['contenido']);

                    return Http::response('x', 206, ['Content-Range' => 'bytes 0-0/' . $total]);
                }

                return Http::response($archivo['contenido'], 200);
            }

            if (strpos($url, 'api.deepseek.com') !== false) {
                return Http::response([
                    'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn',
                    'content' => [['type' => 'text', 'text' => json_encode(['escenario_cierre' => 'A', 'personas_adicionales' => [['nombre' => 'Marta']]])]],
                ], 200);
            }

            return $this->responder_como_google($request);
        });
    }

    /**
     * Respuesta de `GET bot/{id}/` para un bot simulado; un id desconocido es 404.
     *
     * @param string $bot_id Id del bot.
     *
     * @return mixed
     */
    protected function responder_bot(string $bot_id)
    {
        if (! isset($this->bots[$bot_id])) {
            return Http::response(['detail' => 'Not found'], 404);
        }
        $bot = $this->bots[$bot_id];
        if ($bot['http'] >= 400) {
            return Http::response(['detail' => 'Falla simulada'], $bot['http']);
        }

        $this->firmas++;
        $grabaciones = [];
        foreach ($bot['recordings'] as $rec_id => $estado) {
            $atajos = [
                'transcript'  => ['data' => ['download_url' => self::ARCHIVOS . 'transcript-' . $bot_id . '.json']],
                'video_mixed' => [
                    'status' => ['code' => $estado],
                    'format' => 'mp4',
                    'data'   => ['download_url' => $estado === 'done' ? self::ARCHIVOS . $rec_id . '.mp4?firma=SECRETA-' . $this->firmas : null],
                ],
            ];
            $grabaciones[] = [
                'id'              => $rec_id,
                'started_at'      => Carbon::now()->subMinutes(50)->toIso8601String(),
                'completed_at'    => Carbon::now()->subMinutes(5)->toIso8601String(),
                'expires_at'      => Carbon::now()->addDays(7)->toIso8601String(),
                'media_shortcuts' => $atajos,
            ];
        }

        return Http::response([
            'id'             => $bot_id,
            'status_changes' => [
                ['code' => 'joining_call', 'created_at' => Carbon::now()->subHour()->toIso8601String()],
                ['code' => $bot['codigo'], 'sub_code' => $bot['sub_code'], 'created_at' => $bot['codigo_at']],
            ],
            'recordings'     => $grabaciones,
        ], 200);
    }

    /**
     * Declara (o pisa) un bot en el Recall simulado y los archivos de sus grabaciones.
     *
     * @param string                $bot_id     Id del bot.
     * @param array<string, string> $recordings `[id de grabación => estado del video]`.
     * @param array<string, mixed>  $cambios    Claves que pisan las de siempre.
     *
     * @return void
     */
    protected function bot(string $bot_id, array $recordings, array $cambios = []): void
    {
        $this->bots[$bot_id] = array_merge([
            'codigo'          => 'done',
            'codigo_at'       => Carbon::now()->subMinutes(5)->toIso8601String(),
            'sub_code'        => null,
            'recordings'      => $recordings,
            'http'            => 200,
            'texto'           => 'Hola desde ' . $bot_id,
            'transcript_http' => 200,
        ], $cambios);

        foreach (array_keys($recordings) as $rec_id) {
            if (! isset($this->archivos[$rec_id])) {
                $this->archivos[$rec_id] = ['contenido' => $this->mp4($rec_id), 'anunciado' => null, 'status' => 200];
            }
        }
    }

    /**
     * Un mp4 mínimo: 4 bytes de tamaño, `ftyp` y relleno propio de cada grabación.
     *
     * @param string $marca Texto que distingue un archivo de otro.
     *
     * @return string
     */
    protected function mp4(string $marca): string
    {
        return "\x00\x00\x00\x18ftypisom" . str_repeat($marca . '.', 5);
    }

    /**
     * Un lead del embudo en `demo_realizada`.
     *
     * @return Lead
     */
    protected function lead(): Lead
    {
        $lead = Lead::create(['contact_name' => 'Lead de video ' . uniqid(), 'status' => 'demo_realizada']);

        return $lead->fresh();
    }

    /**
     * Una llamada del closer de un lead.
     *
     * @param Lead|null            $lead    Lead (nuevo si es null).
     * @param array<string, mixed> $cambios Columnas que pisan las de siempre.
     *
     * @return LeadCall
     */
    protected function llamada(?Lead $lead = null, array $cambios = []): LeadCall
    {
        $lead = $lead !== null ? $lead : $this->lead();

        return LeadCall::create(array_merge([
            'lead_id'      => $lead->id,
            'meet_url'     => self::MEET,
            'estado'       => 'pendiente',
            'scheduled_at' => Carbon::now()->subMinutes(30),
        ], $cambios))->fresh();
    }

    /**
     * Manda el bot a una llamada por el camino real y devuelve el id que dio Recall.
     *
     * @param LeadCall $llamada Llamada.
     *
     * @return string
     */
    protected function mandar_bot(LeadCall $llamada): string
    {
        app(\App\Services\RecallService::class)->send_bot_for_call($llamada);

        return (string) $llamada->fresh()->recall_bot_id;
    }

    /**
     * Una grabación de diagnóstico de un lead con su bot (insertada directo).
     *
     * @param Lead                 $lead    Lead.
     * @param array<string, mixed> $columnas Columnas que pisan las de siempre.
     *
     * @return array{cuestionario_id: int, grabacion_id: int}
     */
    protected function grabacion_de_diagnostico(Lead $lead, array $columnas = []): array
    {
        $cuestionario = $this->crear_diagnostico_directo('calificado', Carbon::now()->subDay()->toDateTimeString(), ['lead_id' => $lead->id]);
        $id           = (int) DB::table('diagnostico_grabaciones')->insertGetId(array_merge([
            'lead_cuestionario_id' => $cuestionario->id,
            'lead_id'              => $lead->id,
            'meet_url'             => self::MEET,
            'estado'               => 'programado',
            'created_at'           => Carbon::now()->subHour()->toDateTimeString(),
            'updated_at'           => Carbon::now()->subHour()->toDateTimeString(),
        ], $columnas));

        return ['cuestionario_id' => (int) $cuestionario->id, 'grabacion_id' => $id];
    }

    /**
     * El webhook de Recall con un evento del bot.
     *
     * @param string $evento Nombre del evento.
     * @param string $bot_id Id del bot.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function webhook(string $evento, string $bot_id)
    {
        return $this->postJson('/api/webhook/recall', ['event' => $evento, 'data' => ['data' => [], 'bot' => ['id' => $bot_id]]]);
    }

    /**
     * Corre los jobs de video encolados que todavía no se corrieron (incluidos los que encolen ellos).
     *
     * @return void
     */
    protected function correr_jobs(): void
    {
        static $clases = ['App\\Jobs\\BuscarVideosDelBotJob', 'App\\Jobs\\DescargarVideoDeVideollamadaJob'];

        do {
            $corrio = false;
            foreach ($clases as $clase) {
                foreach (Queue::pushed($clase) as $job) {
                    if (empty($job->corrido_en_el_test)) {
                        $job->corrido_en_el_test = true;
                        $this->app->call([$job, 'handle']);
                        $corrio = true;
                    }
                }
            }
        } while ($corrio);
    }

    /**
     * Las filas de video, en orden de alta.
     *
     * @param array<string, mixed> $donde Filtro `columna => valor`.
     *
     * @return array<int, \stdClass>
     */
    protected function filas(array $donde = []): array
    {
        return DB::table('lead_videollamada_videos')->where($donde)->orderBy('id')->get()->all();
    }

    /**
     * La única fila de un bot.
     *
     * @param string $bot_id Id del bot.
     *
     * @return \stdClass
     */
    protected function fila_de(string $bot_id)
    {
        $filas = $this->filas(['recall_bot_id' => $bot_id]);
        $this->assertCount(1, $filas, 'Una fila para ' . $bot_id . '.');

        return $filas[0];
    }

    /**
     * Los pedidos HTTP cuya URL contiene un texto.
     *
     * @param string $contiene Fragmento de la URL.
     *
     * @return array<int, Request>
     */
    protected function pedidos(string $contiene): array
    {
        $pedidos = [];
        foreach (Http::recorded() as $par) {
            if (strpos((string) $par[0]->url(), $contiene) !== false) {
                $pedidos[] = $par[0];
            }
        }

        return $pedidos;
    }

    /**
     * Las descargas completas de video (sin la medición con `Range`).
     *
     * @return array<int, Request>
     */
    protected function descargas(): array
    {
        return array_values(array_filter($this->pedidos('.mp4'), function (Request $pedido) {
            return ! $pedido->hasHeader('Range');
        }));
    }

    /**
     * Adelanta el reloj fijo de los tests.
     *
     * @param int $minutos Minutos.
     *
     * @return void
     */
    protected function pasan_minutos(int $minutos): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutos));
    }
}
