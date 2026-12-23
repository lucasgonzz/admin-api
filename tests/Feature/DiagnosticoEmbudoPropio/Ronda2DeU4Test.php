<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Jobs\ProcesarGrabacionDelDiagnosticoJob;
use App\Models\RecallConfig;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * Ronda 2 de la unidad U4 de la misión diagnostico-embudo-propio (bot de Recall que graba la videollamada del diagnóstico). Lo que dejó la revisión de la
 * ronda 1 (.mision/REVISION-U4-1A/1B/1C.md) y las decisiones del Coordinador:
 *
 *  1. Cancelar / mandar ahora: estado final `cancelado`; `DELETE cuestionarios/{id}/grabaciones/{gid}` saca al bot (borra el programado, hace salir al que ya
 *     está en la llamada) y deja la fila `cancelado` aunque Recall falle; `POST grabaciones` con `ahora: true` entra ya y reemplaza a un bot programado; el
 *     409 sigue para una grabación en la llamada o procesando; `join_at` sólo si NO es `ahora`, la reunión es futura (> 10 min) y el link es el de la
 *     reunión; al editar la fecha de la reunión el bot programado se cancela y la respuesta trae `aviso_grabacion`.
 *  2. El conciliador mide la ventana sobre `COALESCE(join_at, created_at)` (un bot programado 3 días antes no queda `programado` para siempre).
 *  3. Una falla momentánea de Recall (5xx, red, descarga) deja la grabación `procesando` y el conciliador la vuelve a tomar; cuenta intentos y recién pasa a
 *     `error` tras 6 intentos o 24 h; sin transcripción confirmada el error dice el motivo real (`sub_code`) con fallback al código.
 *  4. El procesado se encola una sola vez (update condicional con `encolado_at`) y el job toma la grabación con candado (`tomada_at`); el conciliador sólo
 *     re-encola pasados 10 minutos.
 *  5. La transcripción y el resumen sólo van en el listado y la ficha a quien puede ver la conversación; el listado no trae la transcripción completa.
 *
 * Recall, DeepSeek, Google y Meta nunca se llaman de verdad: `Http::fake`.
 *
 * 🔴 Hoy está EN ROJO: no hay endpoint de cancelación, estado `cancelado`, columnas `intentos`, `encolado_at`, `tomada_at` ni `sub_code`.
 */
class Ronda2DeU4Test extends BaseDelEmbudoPropio
{
    /** Base de la API de Recall. */
    const RECALL = 'https://us-west-2.recall.ai/api/v1';

    /** Link de Meet de las pruebas. */
    const MEET = 'https://meet.google.com/abc-defg-hij';

    /** Transcripción cruda que devuelve Recall. */
    const UTTERANCES = [
        ['speaker' => 'Lucas', 'words' => [['text' => 'Hola'], ['text' => 'Raúl']]],
        ['speaker' => 'Raúl', 'words' => [['text' => 'Hola,'], ['text' => 'quiero'], ['text' => 'ordenar'], ['text' => 'el'], ['text' => 'stock']]],
    ];

    /** Transcripción ya formateada. */
    const TRANSCRIPCION = "Lucas: Hola Raúl\nRaúl: Hola, quiero ordenar el stock";

    /** @var array<string, string> Último código de estado que contesta el Recall simulado por bot (por defecto `done`). */
    private $estado_de_bots = [];

    /** @var int Estado HTTP con el que contesta `GET bot/{id}/` (200 = bien). */
    private $get_del_bot = 200;

    /** @var int Estado HTTP con el que contesta la descarga de la transcripción (200 = bien). */
    private $descarga = 200;

    /** @var bool Si el bot no trae grabaciones (sin transcripción). */
    private $sin_grabaciones = false;

    /** @var int Estado HTTP con el que contesta la cancelación del bot (`DELETE bot/{id}/` y `leave_call`). */
    private $cancelacion = 200;

    /** @var int Contador de bots dados de alta. */
    private $bots_creados = 0;

    /**
     * Deja a Lucas como único admin que ve la conversación, Recall configurado y los servicios externos simulados.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id],
            'services.deepseek.api_key'           => 'sk-deepseek-u4-r2',
            'services.deepseek.base_url'          => 'https://api.deepseek.com/anthropic',
        ]);

        RecallConfig::query()->update(['is_active' => false]);
        RecallConfig::create(['recall_api_key' => 'clave-recall-de-prueba', 'webhook_secret' => null, 'is_active' => true]);
        $this->simular_servicios();
    }

    // ------------------------------------------------------------------------------------------
    // Ayudas
    // ------------------------------------------------------------------------------------------

    /**
     * Cambia el cliente HTTP por uno con Recall, DeepSeek, Google y Meta simulados; lo que contesta Recall se maneja con las propiedades del test.
     *
     * @return void
     */
    private function simular_servicios(): void
    {
        Http::swap(new Factory());
        Http::fake(function (Request $request) {
            $url = (string) $request->url();

            /* Alta del bot. */
            if ($request->method() === 'POST' && $url === self::RECALL . '/bot/') {
                $this->bots_creados++;

                return Http::response(['id' => 'bot-' . $this->bots_creados], 200);
            }

            /* Cancelación: borrar el bot programado o hacer salir al que está en la llamada. */
            if (($request->method() === 'DELETE' && preg_match('#/api/v1/bot/[^/]+/$#', $url) === 1)
                || ($request->method() === 'POST' && preg_match('#/api/v1/bot/[^/]+/leave_call/$#', $url) === 1)) {
                return $this->cancelacion >= 400 ? Http::response(['detail' => 'Falla simulada'], $this->cancelacion) : Http::response('', $this->cancelacion === 200 ? 200 : 204);
            }

            /* Datos del bot. */
            if ($request->method() === 'GET' && preg_match('#/api/v1/bot/([^/]+)/$#', $url, $partes) === 1) {
                if ($this->get_del_bot >= 400) {
                    return Http::response(['detail' => 'Falla simulada de Recall'], $this->get_del_bot);
                }
                $codigo = isset($this->estado_de_bots[$partes[1]]) ? $this->estado_de_bots[$partes[1]] : 'done';

                return Http::response([
                    'id'             => $partes[1],
                    'status_changes' => [['code' => 'joining_call'], ['code' => $codigo]],
                    'recordings'     => $this->sin_grabaciones ? [] : [['media_shortcuts' => ['transcript' => ['data' => ['download_url' => 'https://recall-archivos.test/transcript-' . $partes[1] . '.json']]]]],
                ], 200);
            }

            /* La transcripción pre-firmada. */
            if (strpos($url, 'https://recall-archivos.test/') === 0) {
                return $this->descarga >= 400 ? Http::response('', $this->descarga) : Http::response(self::UTTERANCES, 200);
            }

            /* El resumen. */
            if (strpos($url, 'api.deepseek.com') !== false) {
                $resumen = ['escenario_cierre' => 'A', 'precio_acordado' => ['licencia_usd' => 400], 'personas_adicionales' => []];

                return Http::response([
                    'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn',
                    'content' => [['type' => 'text', 'text' => json_encode($resumen, JSON_UNESCAPED_UNICODE)]],
                ], 200);
            }

            return $this->responder_como_google($request);
        });
    }

    /**
     * Un diagnóstico calificado con su lead, con link y fecha de reunión.
     *
     * @param string|null $meet_url Link de Meet de la reunión.
     * @param string|null $inicio   Inicio `AAAA-MM-DD HH:MM:SS` (null = sin fecha).
     *
     * @return array{uuid: string, telefono: string, lead: \App\Models\Lead|null, respuesta: \Illuminate\Testing\TestResponse, cuestionario: \App\Models\LeadCuestionario}
     */
    private function diagnostico_con_reunion(?string $meet_url = self::MEET, ?string $inicio = null): array
    {
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDays(1));
        DB::table('lead_cuestionarios')->where('id', $enviado['cuestionario']->id)->update([
            'reunion_estado'   => $inicio !== null ? 'agendada' : null,
            'reunion_inicio'   => $inicio,
            'reunion_meet_url' => $meet_url,
        ]);

        return $enviado;
    }

    /**
     * `POST api/admin/cuestionarios/{id}/grabaciones`.
     *
     * @param int                  $id     Id del diagnóstico.
     * @param array<string, mixed> $cuerpo `{meet_url?, ahora?}`.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_bot(int $id, array $cuerpo = [])
    {
        return $this->postJson('/api/admin/cuestionarios/' . $id . '/grabaciones', $cuerpo);
    }

    /**
     * `DELETE api/admin/cuestionarios/{id}/grabaciones/{grabacion_id}`.
     *
     * @param int $id           Id del diagnóstico.
     * @param int $grabacion_id Id de la grabación.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function cancelar_bot(int $id, int $grabacion_id)
    {
        return $this->deleteJson('/api/admin/cuestionarios/' . $id . '/grabaciones/' . $grabacion_id);
    }

    /**
     * El webhook de Recall con un evento del bot.
     *
     * @param string $evento   `bot.done`, `bot.call_ended`…
     * @param string $bot_id   Id del bot.
     * @param string $sub_code Detalle del evento.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function webhook_de_recall(string $evento, string $bot_id, string $sub_code = ''): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/webhook/recall', [
            'event' => $evento,
            'data'  => [
                'data' => ['code' => str_replace('bot.', '', $evento), 'sub_code' => $sub_code !== '' ? $sub_code : null, 'updated_at' => Carbon::now()->toIso8601String()],
                'bot'  => ['id' => $bot_id, 'metadata' => []],
            ],
        ]);
    }

    /**
     * La fila de grabación de un diagnóstico (la más nueva).
     *
     * @param int $cuestionario_id Id del diagnóstico.
     *
     * @return \stdClass|null
     */
    private function grabacion_de(int $cuestionario_id)
    {
        return DB::table('diagnostico_grabaciones')->where('lead_cuestionario_id', $cuestionario_id)->orderBy('id', 'desc')->first();
    }

    /**
     * Inserta una grabación directo en la base.
     *
     * @param int                  $cuestionario_id Id del diagnóstico.
     * @param array<string, mixed> $columnas        Columnas que pisan los valores de siempre.
     *
     * @return int Id de la fila.
     */
    private function insertar_grabacion(int $cuestionario_id, array $columnas = []): int
    {
        return (int) DB::table('diagnostico_grabaciones')->insertGetId(array_merge([
            'lead_cuestionario_id' => $cuestionario_id,
            'meet_url'             => self::MEET,
            'estado'               => 'programado',
            'created_at'           => Carbon::now()->subHour()->toDateTimeString(),
            'updated_at'           => Carbon::now()->subHour()->toDateTimeString(),
        ], $columnas));
    }

    /**
     * Los pedidos de la prueba a Recall que coinciden con un método y una parte de la URL.
     *
     * @param string $metodo  `GET`, `POST` o `DELETE`.
     * @param string $contiene Texto que tiene que tener la URL.
     *
     * @return array<int, Request>
     */
    private function pedidos(string $metodo, string $contiene): array
    {
        $lista = [];
        foreach (Http::recorded() as $par) {
            $request = $par[0];
            if ($request->method() === $metodo && strpos((string) $request->url(), $contiene) !== false) {
                $lista[] = $request;
            }
        }

        return $lista;
    }

    /**
     * Cuántos jobs de procesado quedaron encolados.
     *
     * @return int
     */
    private function jobs_de_grabacion_encolados(): int
    {
        return count(Queue::pushed(ProcesarGrabacionDelDiagnosticoJob::class));
    }

    /**
     * Corre un job de procesado a mano (la base deja la cola simulada).
     *
     * @param int $grabacion_id Id de la grabación.
     *
     * @return void
     */
    private function correr_el_job(int $grabacion_id): void
    {
        (new ProcesarGrabacionDelDiagnosticoJob($grabacion_id))->handle();
    }

    // ------------------------------------------------------------------------------------------
    // 1. Cancelar y mandar ahora
    // ------------------------------------------------------------------------------------------

    /**
     * Cancelar un bot programado lo borra en Recall (`DELETE bot/{id}/`); cancelar el que ya está en la llamada lo hace salir (`leave_call`). En los dos casos
     * la fila queda `cancelado`, deja de bloquear y un evento tardío del webhook no la reabre.
     *
     * @return void
     */
    public function test_cancelar_el_bot_programado_y_el_que_esta_en_la_llamada(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, Carbon::now()->addDays(2)->startOfHour()->toDateTimeString());
        $id      = (int) $enviado['cuestionario']->id;

        $this->estado_de_bots = ['bot-1' => 'ready', 'bot-2' => 'in_call_recording'];
        $this->enviar_bot($id)->assertStatus(201);
        $gid = (int) $this->grabacion_de($id)->id;

        $respuesta = $this->cancelar_bot($id, $gid);
        $respuesta->assertStatus(200);
        $this->assertSame('cancelado', $respuesta->json('grabacion.estado'));
        $this->assertTrue((bool) $respuesta->json('recall_cancelado'), 'La respuesta dice que Recall lo canceló.');
        $this->assertCount(1, $this->pedidos('DELETE', '/bot/bot-1/'), 'El bot programado se borra en Recall.');
        $this->assertSame('cancelado', $this->grabacion_de($id)->estado);

        /* Ya no bloquea: se puede mandar otro, que esta vez ya está en la llamada. */
        $this->enviar_bot($id)->assertStatus(201);
        $segunda = (int) $this->grabacion_de($id)->id;
        $this->webhook_de_recall('bot.in_call_recording', 'bot-2')->assertStatus(200);
        $this->assertSame('en_la_llamada', $this->grabacion_de($id)->estado);

        $this->cancelar_bot($id, $segunda)->assertStatus(200)->assertJsonPath('grabacion.estado', 'cancelado');
        $this->assertCount(1, $this->pedidos('POST', '/bot/bot-2/leave_call/'), 'El bot que está en la llamada sale de la llamada.');
        $this->assertCount(0, $this->pedidos('DELETE', '/bot/bot-2/'), 'A un bot que ya entró no se lo borra.');

        /* Un evento tardío del webhook no reabre una grabación cancelada. */
        $this->webhook_de_recall('bot.done', 'bot-2')->assertStatus(200);
        $this->assertSame('cancelado', $this->grabacion_de($id)->estado);
        $this->assertSame(0, $this->jobs_de_grabacion_encolados(), 'Una grabación cancelada no se procesa.');
    }

    /**
     * Si Recall falla al cancelar, la grabación igual queda `cancelado` (para no bloquear a Lucas), con el error anotado, y la respuesta lo dice.
     *
     * @return void
     */
    public function test_cancelar_con_recall_caido_deja_cancelado_y_lo_dice(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, Carbon::now()->addDays(2)->startOfHour()->toDateTimeString());
        $id      = (int) $enviado['cuestionario']->id;
        $this->estado_de_bots = ['bot-1' => 'ready'];
        $this->enviar_bot($id)->assertStatus(201);
        $gid = (int) $this->grabacion_de($id)->id;

        $this->cancelacion = 500;
        $respuesta = $this->cancelar_bot($id, $gid);
        $respuesta->assertStatus(200);
        $this->assertSame('cancelado', $respuesta->json('grabacion.estado'));
        $this->assertFalse((bool) $respuesta->json('recall_cancelado'), 'La respuesta dice que Recall no pudo cancelarlo.');
        $this->assertNotSame('', trim((string) $respuesta->json('aviso')), 'La respuesta avisa que hay que sacar al bot a mano.');
        $fila = $this->grabacion_de($id);
        $this->assertSame('cancelado', $fila->estado);
        $this->assertNotSame('', trim((string) $fila->error), 'El error de Recall queda anotado en la fila.');
    }

    /**
     * Sólo se cancela lo que está programado o en la llamada: una grabación procesando o lista es 409; una que no existe o es de otro diagnóstico es 404;
     * sólo Lucas (otro admin humano 404, «Sólo Leads» 403).
     *
     * @return void
     */
    public function test_cancelar_validaciones_y_permisos(): void
    {
        $a  = $this->diagnostico_con_reunion();
        $b  = $this->diagnostico_con_reunion();
        $ia = (int) $a['cuestionario']->id;
        $ib = (int) $b['cuestionario']->id;

        $procesando = $this->insertar_grabacion($ia, ['estado' => 'procesando', 'recall_bot_id' => 'bot-p']);
        $lista      = $this->insertar_grabacion($ia, ['estado' => 'lista', 'recall_bot_id' => 'bot-l', 'transcripcion' => 'ya estaba']);
        $this->cancelar_bot($ia, $procesando)->assertStatus(409);
        $this->cancelar_bot($ia, $lista)->assertStatus(409);
        $this->assertSame('procesando', DB::table('diagnostico_grabaciones')->where('id', $procesando)->value('estado'));
        $this->assertSame('lista', DB::table('diagnostico_grabaciones')->where('id', $lista)->value('estado'));

        $programada = $this->insertar_grabacion($ia, ['estado' => 'programado', 'recall_bot_id' => 'bot-x']);
        $this->cancelar_bot($ib, $programada)->assertStatus(404);
        $this->cancelar_bot($ia, 987654)->assertStatus(404);
        $this->cancelar_bot(987654, $programada)->assertStatus(404);
        $this->assertSame('programado', DB::table('diagnostico_grabaciones')->where('id', $programada)->value('estado'));

        $this->loguear_a($this->crear_admin_del_tablero('Otro'));
        $this->cancelar_bot($ia, $programada)->assertStatus(404);
        $this->loguear_a($this->crear_admin_del_tablero('Juan', true));
        $this->cancelar_bot($ia, $programada)->assertStatus(403);
        $this->assertSame('programado', DB::table('diagnostico_grabaciones')->where('id', $programada)->value('estado'));
        $this->assertCount(0, $this->pedidos('DELETE', '/bot/'));
    }

    /**
     * «Mandar ahora» (`ahora: true`) entra ya aunque la reunión sea futura, sin `join_at`; y reemplaza a un bot programado que todavía no entró (lo cancela en
     * Recall y crea el nuevo, sin 409). Una grabación en la llamada o procesando sigue siendo 409 y no se toca.
     *
     * @return void
     */
    public function test_mandar_ahora_reemplaza_al_programado_y_el_409_sigue_para_los_demas(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, Carbon::now()->addDays(2)->startOfHour()->toDateTimeString());
        $id      = (int) $enviado['cuestionario']->id;
        $this->estado_de_bots = ['bot-1' => 'ready'];

        /* Programado para la reunión. */
        $this->enviar_bot($id)->assertStatus(201);
        $programada = (int) $this->grabacion_de($id)->id;
        $this->assertNotNull($this->grabacion_de($id)->join_at);

        /* Mandar ahora: reemplaza. */
        $this->enviar_bot($id, ['ahora' => true])->assertStatus(201);
        $this->assertCount(1, $this->pedidos('DELETE', '/bot/bot-1/'), 'El bot programado se cancela en Recall.');
        $this->assertSame('cancelado', DB::table('diagnostico_grabaciones')->where('id', $programada)->value('estado'));
        $nueva = $this->grabacion_de($id);
        $this->assertSame('programado', $nueva->estado);
        $this->assertNull($nueva->join_at, 'Mandar ahora no lleva hora de entrada.');
        $altas = $this->pedidos('POST', '/bot/');
        $altas = array_values(array_filter($altas, function ($pedido) {
            return (string) $pedido->url() === self::RECALL . '/bot/';
        }));
        $this->assertCount(2, $altas);
        $this->assertArrayNotHasKey('join_at', $altas[1]->data(), 'El alta de «mandar ahora» entra ya.');
        $this->assertSame(2, (int) DB::table('diagnostico_grabaciones')->where('lead_cuestionario_id', $id)->count());

        /* El 409 sigue para una grabación en la llamada o procesando. */
        DB::table('diagnostico_grabaciones')->where('id', $nueva->id)->update(['estado' => 'en_la_llamada']);
        $this->enviar_bot($id, ['ahora' => true])->assertStatus(409);
        DB::table('diagnostico_grabaciones')->where('id', $nueva->id)->update(['estado' => 'procesando']);
        $this->enviar_bot($id)->assertStatus(409);
        $this->assertSame('procesando', DB::table('diagnostico_grabaciones')->where('id', $nueva->id)->value('estado'));
        $this->assertCount(1, $this->pedidos('DELETE', '/bot/'), 'No se canceló ningún otro bot.');
    }

    /**
     * `join_at` sólo si el link enviado es el de la reunión: si Lucas pega otro link, el bot entra ya.
     *
     * @return void
     */
    public function test_join_at_solo_con_el_link_de_la_reunion(): void
    {
        $inicio  = Carbon::now()->addHours(3)->startOfMinute();
        $enviado = $this->diagnostico_con_reunion(self::MEET, $inicio->toDateTimeString());
        $id      = (int) $enviado['cuestionario']->id;

        /* Otro link: va ahora. */
        $this->enviar_bot($id, ['meet_url' => 'https://zoom.us/j/123456789'])->assertStatus(201);
        $this->assertNull($this->grabacion_de($id)->join_at, 'Con otro link el bot entra ya.');
        $altas = $this->pedidos('POST', '/bot/');
        $this->assertArrayNotHasKey('join_at', $altas[0]->data());
        DB::table('diagnostico_grabaciones')->where('lead_cuestionario_id', $id)->update(['estado' => 'cancelado']);

        /* El mismo link que el de la reunión: programado. */
        $this->enviar_bot($id, ['meet_url' => self::MEET])->assertStatus(201);
        $this->assertNotNull($this->grabacion_de($id)->join_at, 'Con el link de la reunión el bot se programa.');
    }

    /**
     * Al editar la fecha de la reunión, un bot `programado` con `join_at` se cancela en Recall y la respuesta del `PUT` trae `aviso_grabacion`; si no hay bot
     * programado no hay aviso y una grabación que ya está en la llamada no se toca.
     *
     * @return void
     */
    public function test_editar_la_fecha_cancela_el_bot_programado_y_avisa(): void
    {
        $inicio  = Carbon::now()->addDays(2)->startOfHour();
        $enviado = $this->diagnostico_con_reunion(self::MEET, $inicio->toDateTimeString());
        $id      = (int) $enviado['cuestionario']->id;
        $this->estado_de_bots = ['bot-1' => 'ready'];
        $this->enviar_bot($id)->assertStatus(201);
        $this->assertNotNull($this->grabacion_de($id)->join_at);

        $nueva = $inicio->copy()->addDays(1)->format('Y-m-d H:i');
        $respuesta = $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', ['inicio' => $nueva]);
        $respuesta->assertStatus(200);
        $this->assertSame('Se canceló el bot programado: mandalo de nuevo para la fecha nueva.', $respuesta->json('aviso_grabacion'));
        $this->assertSame('cancelado', $this->grabacion_de($id)->estado);
        $this->assertCount(1, $this->pedidos('DELETE', '/bot/bot-1/'));

        /* Sin bot programado: sin aviso. */
        $segunda = $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', ['inicio' => $inicio->copy()->addDays(2)->format('Y-m-d H:i')]);
        $segunda->assertStatus(200);
        $this->assertNull($segunda->json('aviso_grabacion'));

        /* Un bot que ya está en la llamada no se toca. */
        $this->insertar_grabacion($id, ['estado' => 'en_la_llamada', 'recall_bot_id' => 'bot-7', 'join_at' => Carbon::now()->subMinutes(5)->toDateTimeString()]);
        $tercera = $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', ['inicio' => $inicio->copy()->addDays(3)->format('Y-m-d H:i')]);
        $tercera->assertStatus(200);
        $this->assertNull($tercera->json('aviso_grabacion'));
        $this->assertSame('en_la_llamada', $this->grabacion_de($id)->estado);
    }

    // ------------------------------------------------------------------------------------------
    // 2. Conciliador: ventana sobre COALESCE(join_at, created_at)
    // ------------------------------------------------------------------------------------------

    /**
     * Un bot programado 3 días antes (creado hace 3 días) no queda `programado` para siempre: el conciliador lo mira mientras `join_at` esté dentro de la
     * ventana o por delante, lo da por perdido 3 h después de su hora de entrada y no lo toca si su hora de entrada es de hace más de 24 h.
     *
     * @return void
     */
    public function test_el_conciliador_mide_la_ventana_desde_la_hora_de_entrada(): void
    {
        $a = $this->diagnostico_con_reunion();
        $b = $this->diagnostico_con_reunion();
        $c = $this->diagnostico_con_reunion();
        $hace_tres_dias = Carbon::now()->subDays(3)->toDateTimeString();

        $this->estado_de_bots = ['bot-a' => 'joining_call', 'bot-b' => 'ready', 'bot-c' => 'joining_call'];
        $this->insertar_grabacion((int) $a['cuestionario']->id, ['recall_bot_id' => 'bot-a', 'created_at' => $hace_tres_dias, 'updated_at' => $hace_tres_dias, 'join_at' => Carbon::now()->subHours(4)->toDateTimeString()]);
        $this->insertar_grabacion((int) $b['cuestionario']->id, ['recall_bot_id' => 'bot-b', 'created_at' => $hace_tres_dias, 'updated_at' => $hace_tres_dias, 'join_at' => Carbon::now()->addHours(20)->toDateTimeString()]);
        $this->insertar_grabacion((int) $c['cuestionario']->id, ['recall_bot_id' => 'bot-c', 'created_at' => $hace_tres_dias, 'updated_at' => $hace_tres_dias, 'join_at' => Carbon::now()->subHours(30)->toDateTimeString()]);

        $this->artisan('diagnostico:grabaciones-conciliar')->assertExitCode(0);

        $perdido = $this->grabacion_de((int) $a['cuestionario']->id);
        $this->assertSame('error', $perdido->estado, 'Programado 3 días antes y vencido: se da por perdido.');
        $this->assertSame('El bot no entró a la videollamada', $perdido->error);
        $this->assertSame('programado', $this->grabacion_de((int) $b['cuestionario']->id)->estado, 'Un bot que todavía no llegó a su hora sigue programado.');
        $this->assertCount(1, $this->pedidos('GET', '/bot/bot-b/'), 'Se lo consulta aunque se haya creado hace 3 días.');
        $this->assertCount(0, $this->pedidos('GET', '/bot/bot-c/'), 'Su hora de entrada es de hace más de 24 h: no se consulta.');
        $this->assertSame('programado', $this->grabacion_de((int) $c['cuestionario']->id)->estado);
    }

    // ------------------------------------------------------------------------------------------
    // 3. Falla momentánea de Recall y motivo real
    // ------------------------------------------------------------------------------------------

    /**
     * Una falla momentánea de Recall (5xx al pedir el bot) deja la grabación `procesando` (no `error`), cuenta el intento, libera el candado y el conciliador la
     * vuelve a encolar pasados 10 minutos; cuando Recall vuelve queda `lista`.
     *
     * @return void
     */
    public function test_una_falla_momentanea_de_recall_no_es_un_error_y_se_reintenta(): void
    {
        $enviado = $this->diagnostico_con_reunion();
        $id      = (int) $enviado['cuestionario']->id;
        $this->enviar_bot($id)->assertStatus(201);
        $gid = (int) $this->grabacion_de($id)->id;

        $this->webhook_de_recall('bot.done', 'bot-1')->assertStatus(200);
        $this->assertSame(1, $this->jobs_de_grabacion_encolados());

        $this->get_del_bot = 503;
        $this->correr_el_job($gid);
        $fila = $this->grabacion_de($id);
        $this->assertSame('procesando', $fila->estado, 'Una falla momentánea no deja la grabación en error.');
        $this->assertSame(1, (int) $fila->intentos, 'Se cuenta el intento.');
        $this->assertNull($fila->tomada_at, 'El job libera la grabación para el próximo intento.');
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_realizada_at'));

        /* Recién encolada: el conciliador no la vuelve a encolar. */
        $this->artisan('diagnostico:grabaciones-conciliar')->assertExitCode(0);
        $this->assertSame(1, $this->jobs_de_grabacion_encolados(), 'No se re-encola antes de los 10 minutos.');

        /* Pasados 10 minutos y con Recall de vuelta, el conciliador la vuelve a tomar. */
        DB::table('diagnostico_grabaciones')->where('id', $gid)->update(['encolado_at' => Carbon::now()->subMinutes(11)->toDateTimeString()]);
        $this->get_del_bot = 200;
        $this->artisan('diagnostico:grabaciones-conciliar')->assertExitCode(0);
        $this->assertSame(2, $this->jobs_de_grabacion_encolados(), 'Pasado el tiempo prudente el conciliador la re-encola.');
        $this->correr_el_job($gid);
        $fila = $this->grabacion_de($id);
        $this->assertSame('lista', $fila->estado);
        $this->assertSame(self::TRANSCRIPCION, $fila->transcripcion);
    }

    /**
     * También es momentánea una descarga de la transcripción que falla. Tras 6 intentos pasa a `error` con el motivo; con más de 24 h desde la hora de
     * entrada (o desde que se creó) también.
     *
     * @return void
     */
    public function test_tras_seis_intentos_o_24_horas_pasa_a_error_con_motivo(): void
    {
        $a = $this->diagnostico_con_reunion();
        $b = $this->diagnostico_con_reunion();
        $c = $this->diagnostico_con_reunion();

        /* La descarga falla: sigue procesando con 5 intentos; el sexto lo deja en error. */
        $this->descarga = 500;
        $quinto = $this->insertar_grabacion((int) $a['cuestionario']->id, ['estado' => 'procesando', 'recall_bot_id' => 'bot-a', 'intentos' => 4]);
        $this->correr_el_job($quinto);
        $fila = $this->grabacion_de((int) $a['cuestionario']->id);
        $this->assertSame('procesando', $fila->estado);
        $this->assertSame(5, (int) $fila->intentos);

        $this->correr_el_job($quinto);
        $fila = $this->grabacion_de((int) $a['cuestionario']->id);
        $this->assertSame('error', $fila->estado, 'Al sexto intento fallido pasa a error.');
        $this->assertStringContainsString('6 intentos', (string) $fila->error);
        $this->assertStringContainsString('Recall', (string) $fila->error);
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', (int) $a['cuestionario']->id)->value('reunion_realizada_at'));

        /* Más de 24 h desde que se creó (sin hora de entrada): error con el motivo. */
        $this->descarga = 200;
        $this->get_del_bot = 502;
        $vieja = $this->insertar_grabacion((int) $b['cuestionario']->id, [
            'estado' => 'procesando', 'recall_bot_id' => 'bot-b', 'intentos' => 0,
            'created_at' => Carbon::now()->subHours(26)->toDateTimeString(), 'updated_at' => Carbon::now()->subHours(26)->toDateTimeString(),
        ]);
        $this->correr_el_job($vieja);
        $fila = $this->grabacion_de((int) $b['cuestionario']->id);
        $this->assertSame('error', $fila->estado);
        $this->assertStringContainsString('24 horas', (string) $fila->error);

        /* Reciente y con pocos intentos: sigue procesando. */
        $reciente = $this->insertar_grabacion((int) $c['cuestionario']->id, ['estado' => 'procesando', 'recall_bot_id' => 'bot-c', 'intentos' => 0]);
        $this->correr_el_job($reciente);
        $this->assertSame('procesando', $this->grabacion_de((int) $c['cuestionario']->id)->estado);
    }

    /**
     * Sin transcripción confirmada el error dice el motivo real que dio Recall (el `sub_code` del `call_ended`), con un mapeo simple y, si no se conoce, el
     * código tal cual. Un `bot.fatal` también traduce el código sin perderlo.
     *
     * @return void
     */
    public function test_sin_transcripcion_el_error_dice_el_motivo_real(): void
    {
        $this->sin_grabaciones = true;

        $a = $this->diagnostico_con_reunion();
        $ia = (int) $a['cuestionario']->id;
        $this->enviar_bot($ia)->assertStatus(201);
        $this->webhook_de_recall('bot.call_ended', 'bot-1', 'timeout_exceeded_waiting_room')->assertStatus(200);
        $this->webhook_de_recall('bot.done', 'bot-1')->assertStatus(200);
        $this->correr_el_job((int) $this->grabacion_de($ia)->id);
        $fila = $this->grabacion_de($ia);
        $this->assertSame('error', $fila->estado);
        $this->assertStringContainsString('sala de espera', (string) $fila->error, 'Dice que nadie admitió al bot, no el error genérico.');
        $this->assertStringNotContainsString('Recall no devolvió transcripción', (string) $fila->error);

        $b = $this->diagnostico_con_reunion();
        $ib = (int) $b['cuestionario']->id;
        $this->enviar_bot($ib)->assertStatus(201);
        $this->webhook_de_recall('bot.call_ended', 'bot-2', 'codigo_raro_xyz')->assertStatus(200);
        $this->webhook_de_recall('bot.done', 'bot-2')->assertStatus(200);
        $this->correr_el_job((int) $this->grabacion_de($ib)->id);
        $this->assertStringContainsString('codigo_raro_xyz', (string) $this->grabacion_de($ib)->error, 'Un motivo que no se conoce se muestra con su código.');

        $c = $this->diagnostico_con_reunion();
        $ic = (int) $c['cuestionario']->id;
        $this->enviar_bot($ic)->assertStatus(201);
        $this->webhook_de_recall('bot.fatal', 'bot-3', 'meeting_not_found')->assertStatus(200);
        $caida = $this->grabacion_de($ic);
        $this->assertSame('error', $caida->estado);
        $this->assertStringContainsString('meeting_not_found', (string) $caida->error);
        $this->assertStringContainsString('link', (string) $caida->error, 'El código se traduce a algo que se entiende.');
    }

    // ------------------------------------------------------------------------------------------
    // 4. El procesado se encola y se toma una sola vez
    // ------------------------------------------------------------------------------------------

    /**
     * Un `bot.done` repetido (reintento del webhook), un `analysis_done` y el conciliador no vuelven a encolar el procesado: sólo lo hace el conciliador
     * pasados 10 minutos desde el último encolado.
     *
     * @return void
     */
    public function test_el_procesado_se_encola_una_sola_vez(): void
    {
        $enviado = $this->diagnostico_con_reunion();
        $id      = (int) $enviado['cuestionario']->id;
        $this->enviar_bot($id)->assertStatus(201);

        $this->webhook_de_recall('bot.call_ended', 'bot-1')->assertStatus(200);
        $this->webhook_de_recall('bot.done', 'bot-1')->assertStatus(200);
        $this->webhook_de_recall('bot.done', 'bot-1')->assertStatus(200);
        $this->webhook_de_recall('bot.analysis_done', 'bot-1')->assertStatus(200);
        $this->assertSame(1, $this->jobs_de_grabacion_encolados(), 'Un solo encolado aunque el webhook insista.');
        $this->assertNotNull($this->grabacion_de($id)->encolado_at, 'Queda anotado cuándo se encoló.');

        $this->artisan('diagnostico:grabaciones-conciliar')->assertExitCode(0);
        $this->assertSame(1, $this->jobs_de_grabacion_encolados(), 'El conciliador no la vuelve a encolar enseguida.');

        DB::table('diagnostico_grabaciones')->where('lead_cuestionario_id', $id)->update(['encolado_at' => Carbon::now()->subMinutes(11)->toDateTimeString()]);
        $this->artisan('diagnostico:grabaciones-conciliar')->assertExitCode(0);
        $this->assertSame(2, $this->jobs_de_grabacion_encolados(), 'Pasados 10 minutos sí.');
    }

    /**
     * El job toma la grabación con candado: si otro job ya la tomó (o ya está en estado final) sale sin llamar a Recall ni al modelo; dos corridas seguidas
     * resumen una sola vez.
     *
     * @return void
     */
    public function test_el_job_sale_si_otro_ya_la_tomo_y_no_procesa_dos_veces(): void
    {
        $a = $this->diagnostico_con_reunion();
        $b = $this->diagnostico_con_reunion();

        /* Otro job la tomó hace un minuto: este sale sin tocar nada. */
        $tomada = $this->insertar_grabacion((int) $a['cuestionario']->id, ['estado' => 'procesando', 'recall_bot_id' => 'bot-t', 'tomada_at' => Carbon::now()->subMinute()->toDateTimeString()]);
        $this->correr_el_job($tomada);
        $this->assertCount(0, $this->pedidos('GET', '/bot/bot-t/'), 'No consulta a Recall: otro job ya la tiene.');
        $this->assertSame('procesando', $this->grabacion_de((int) $a['cuestionario']->id)->estado);

        /* Dos corridas seguidas: un solo resumen. */
        $libre = $this->insertar_grabacion((int) $b['cuestionario']->id, ['estado' => 'procesando', 'recall_bot_id' => 'bot-u']);
        $this->correr_el_job($libre);
        $this->correr_el_job($libre);
        $this->assertSame('lista', $this->grabacion_de((int) $b['cuestionario']->id)->estado);
        $this->assertCount(0, $this->pedidos('POST', 'api.deepseek.com'), 'Ya no se resume (misión videollamada-grabar-video).');
        $this->assertCount(1, $this->pedidos('GET', '/bot/bot-u/'), 'Se consulta a Recall una sola vez.');
    }

    // ------------------------------------------------------------------------------------------
    // 5. Privacidad de la transcripción
    // ------------------------------------------------------------------------------------------

    /**
     * La transcripción y el resumen de la videollamada son tan privados como el chat de Lucas: otro admin humano no recibe `grabaciones` ni en el listado ni
     * en la ficha ni en las respuestas de marca y fecha; Lucas las recibe en la ficha completas, y en el listado sin la transcripción (sólo estado, resumen
     * e id, más `tiene_transcripcion`): el detalle la pide con `GET grabaciones`.
     *
     * @return void
     */
    public function test_la_transcripcion_solo_la_ve_quien_ve_la_conversacion(): void
    {
        $enviado = $this->diagnostico_con_reunion();
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;
        $this->insertar_grabacion($id, [
            'estado'        => 'lista',
            'recall_bot_id' => 'bot-9',
            'transcripcion' => self::TRANSCRIPCION,
            'resumen'       => json_encode(['escenario_cierre' => 'A'], JSON_UNESCAPED_UNICODE),
            'terminada_at'  => Carbon::now()->subMinutes(5)->toDateTimeString(),
        ]);

        /* Lucas: listado sin la transcripción completa, ficha con ella y GET grabaciones con ella. */
        $listado = $this->getJson('/api/admin/cuestionarios?per_page=50');
        $listado->assertStatus(200);
        $propio = null;
        foreach ($listado->json('cuestionarios') as $item) {
            if ((int) $item['id'] === $id) {
                $propio = $item;
            }
        }
        $this->assertNotNull($propio);
        $this->assertSame('lista', $propio['grabaciones'][0]['estado']);
        $this->assertSame('A', $propio['grabaciones'][0]['resumen']['escenario_cierre']);
        $this->assertArrayHasKey('id', $propio['grabaciones'][0]);
        $this->assertTrue((bool) $propio['grabaciones'][0]['tiene_transcripcion']);
        $this->assertArrayNotHasKey('transcripcion', $propio['grabaciones'][0], 'El listado no manda la transcripción completa.');
        $this->assertStringNotContainsString('quiero ordenar el stock', $listado->getContent());

        $ficha = $this->getJson('/api/admin/lead/' . $lead_id . '/cuestionarios');
        $this->assertSame(self::TRANSCRIPCION, $ficha->json('cuestionarios.0.grabaciones.0.transcripcion'));
        $detalle = $this->getJson('/api/admin/cuestionarios/' . $id . '/grabaciones');
        $this->assertSame(self::TRANSCRIPCION, $detalle->json('grabaciones.0.transcripcion'));

        /* Otro admin humano (no está en la lista de la conversación): nada de la videollamada, en ninguna respuesta. */
        $this->loguear_a($this->crear_admin_del_tablero('Otro'));
        $listado = $this->getJson('/api/admin/cuestionarios?per_page=50');
        $listado->assertStatus(200);
        foreach ($listado->json('cuestionarios') as $item) {
            $this->assertArrayNotHasKey('grabaciones', $item, 'Otro admin no recibe las grabaciones en el listado.');
        }
        $this->assertStringNotContainsString('quiero ordenar el stock', $listado->getContent());
        $this->assertStringNotContainsString('escenario_cierre', $listado->getContent());

        $ficha = $this->getJson('/api/admin/lead/' . $lead_id . '/cuestionarios');
        $ficha->assertStatus(200);
        $this->assertArrayNotHasKey('grabaciones', $ficha->json('cuestionarios.0'), 'Otro admin no recibe las grabaciones en la ficha.');
        $this->assertStringNotContainsString('quiero ordenar el stock', $ficha->getContent());

        $marca = $this->marcar_como($id, 'bueno');
        $marca->assertStatus(200);
        $this->assertStringNotContainsString('quiero ordenar el stock', $marca->getContent());
        $this->assertStringNotContainsString('escenario_cierre', $marca->getContent());
        $fecha = $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', ['inicio' => Carbon::now()->addDays(3)->format('Y-m-d H:i')]);
        $fecha->assertStatus(200);
        $this->assertStringNotContainsString('quiero ordenar el stock', $fecha->getContent());
        $this->assertStringNotContainsString('escenario_cierre', $fecha->getContent());
    }
}
