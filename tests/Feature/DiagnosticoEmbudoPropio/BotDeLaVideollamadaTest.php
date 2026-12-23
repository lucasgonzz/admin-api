<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Jobs\ProcesarGrabacionDelDiagnosticoJob;
use App\Models\LeadCall;
use App\Models\LeadEventoMeta;
use App\Models\RecallConfig;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * U4 de la misión diagnostico-embudo-propio: el bot de Recall que entra a la videollamada del diagnóstico, la transcribe y la resume (D5).
 * Criterios CA20, CA21, CA22 y CA23 del PLAN.
 *
 * Reglas que fijan estos tests:
 *  - `POST api/admin/cuestionarios/{id}/grabaciones` (sólo Lucas, subgrupo `conversacion_personal`) manda el bot con el link pegado o con el
 *    `reunion_meet_url` del diagnóstico: 422 sin link, con un host que no es de videollamada o sin Recall configurado; 409 si ya hay una en curso; 502 y fila
 *    `error` si Recall falla. Si la reunión es futura y falta más de 10 minutos, el bot se programa con `join_at`.
 *  - El webhook de Recall actualiza el estado de la grabación (`en_la_llamada`, `procesando`, `error`) y con `bot.done` la deja `lista` con la transcripción
 *    formateada y el resumen. La grabación NO tiene los efectos de una llamada del closer: ni `LeadCall`, ni `LeadPartner`, ni cambio de `status` del lead, ni
 *    mensaje saliente. Sí pone `reunion_realizada_at` y registra la etapa en Meta (camino de U1).
 *  - El camino de `LeadCall` (un `bot.done` de un bot de llamada del closer) sigue como siempre.
 *  - El conciliador (`diagnostico:grabaciones-conciliar`, cada 5 minutos) cubre lo que el webhook no avisó.
 *  - El diagnóstico y la ficha del lead traen las grabaciones; el perfil «Sólo Leads» no las recibe; el agente las lee por el endpoint de conversaciones.
 *
 * Recall, DeepSeek, Google y Meta nunca se llaman de verdad: `Http::fake` (el cliente de los tests frena cualquier pedido sin fake).
 *
 * 🔴 Hoy están EN ROJO: la ruta, la tabla `diagnostico_grabaciones` y el comando no existen.
 */
class BotDeLaVideollamadaTest extends BaseDelEmbudoPropio
{
    /** Base de la API de Recall. */
    const RECALL = 'https://us-west-2.recall.ai/api/v1';

    /** Clave de ingesta de Claude para el test del agente. */
    const CLAVE = 'clave-de-prueba-u4';

    /** Link de Meet de las pruebas. */
    const MEET = 'https://meet.google.com/abc-defg-hij';

    /** Transcripción cruda que devuelve Recall (dos intervenciones). */
    const UTTERANCES = [
        ['speaker' => 'Lucas', 'words' => [['text' => 'Hola'], ['text' => 'Raúl']]],
        ['speaker' => 'Raúl', 'words' => [['text' => 'Hola,'], ['text' => 'quiero'], ['text' => 'ordenar'], ['text' => 'el'], ['text' => 'stock']]],
    ];

    /** Transcripción ya formateada con la que tiene que quedar la grabación. */
    const TRANSCRIPCION = "Lucas: Hola Raúl\nRaúl: Hola, quiero ordenar el stock";

    /** @var array<string, string> Estado del bot por id (el último `status_changes.code` que contesta el Recall simulado). */
    private $estado_de_bots = [];

    /** @var array<string, int> Estado HTTP con el que contesta el alta de bot (por defecto 200). */
    private $alta_de_bot = ['estado' => 200];

    /** @var int Contador de bots dados de alta (arma ids `bot-1`, `bot-2`…). */
    private $bots_creados = 0;

    /**
     * Deja a Lucas como único admin que ve la conversación, Recall configurado, DeepSeek con clave y los servicios externos simulados.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id],
            'services.deepseek.api_key'           => 'sk-deepseek-u4-0001',
            'services.deepseek.base_url'          => 'https://api.deepseek.com/anthropic',
            'services.claude_task_ingest.key'     => self::CLAVE,
        ]);

        $this->configurar_recall(true);
        $this->simular_servicios();
    }

    // ------------------------------------------------------------------------------------------
    // Ayudas
    // ------------------------------------------------------------------------------------------

    /**
     * Deja una única configuración de Recall (activa o no) dentro de la transacción del test.
     *
     * @param bool $activa Si la configuración queda activa.
     *
     * @return void
     */
    private function configurar_recall(bool $activa): void
    {
        RecallConfig::query()->update(['is_active' => false]);
        RecallConfig::create(['recall_api_key' => 'clave-recall-de-prueba', 'webhook_secret' => null, 'is_active' => $activa]);
    }

    /**
     * Cambia el cliente HTTP por uno con el Recall, el DeepSeek, el Google y el Meta simulados.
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
                if ($this->alta_de_bot['estado'] >= 400) {
                    return Http::response(['detail' => 'Falla simulada de Recall'], $this->alta_de_bot['estado']);
                }
                $this->bots_creados++;

                return Http::response(['id' => 'bot-' . $this->bots_creados], 200);
            }

            /* Datos del bot: estados y grabación con la transcripción para descargar. */
            if ($request->method() === 'GET' && preg_match('#/api/v1/bot/([^/]+)/$#', $url, $partes) === 1) {
                $codigo = isset($this->estado_de_bots[$partes[1]]) ? $this->estado_de_bots[$partes[1]] : 'done';

                return Http::response([
                    'id'             => $partes[1],
                    'status_changes' => [['code' => 'joining_call'], ['code' => $codigo]],
                    'recordings'     => [['media_shortcuts' => ['transcript' => ['data' => ['download_url' => 'https://recall-archivos.test/transcript-' . $partes[1] . '.json']]]]],
                ], 200);
            }

            /* La transcripción pre-firmada. */
            if (strpos($url, 'https://recall-archivos.test/') === 0) {
                return Http::response(self::UTTERANCES, 200);
            }

            /* El resumen. */
            if (strpos($url, 'api.deepseek.com') !== false) {
                $resumen = ['escenario_cierre' => 'A', 'precio_acordado' => ['licencia_usd' => 400], 'personas_adicionales' => [['nombre' => 'Marta', 'telefono' => '', 'rol' => 'socia']]];

                return Http::response([
                    'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'end_turn',
                    'content' => [['type' => 'text', 'text' => json_encode($resumen, JSON_UNESCAPED_UNICODE)]],
                ], 200);
            }

            /* Google y Meta como en el resto de los tests del módulo. */
            return $this->responder_como_google($request);
        });
    }

    /**
     * Un diagnóstico calificado con su lead, mandado por el camino real.
     *
     * @param string|null $meet_url Link de Meet que queda en la reunión (null = sin link).
     * @param string|null $inicio   Inicio de la reunión `AAAA-MM-DD HH:MM:SS` (null = sin fecha).
     *
     * @return array{uuid: string, telefono: string, lead: \App\Models\Lead|null, respuesta: \Illuminate\Testing\TestResponse, cuestionario: \App\Models\LeadCuestionario}
     */
    private function diagnostico_con_reunion(?string $meet_url = null, ?string $inicio = null): array
    {
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDays(1));
        $this->assertNotNull($enviado['lead'], 'Precondición: el diagnóstico tiene lead.');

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
     * @param array<string, mixed> $cuerpo `{meet_url?}`.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_bot(int $id, array $cuerpo = [])
    {
        return $this->postJson('/api/admin/cuestionarios/' . $id . '/grabaciones', $cuerpo);
    }

    /**
     * El webhook de Recall con un evento del bot.
     *
     * @param string $evento  `bot.done`, `bot.call_ended`, etc.
     * @param string $bot_id  Id del bot.
     * @param string $sub_code Código de detalle (viene en los `bot.fatal`).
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
     * Corre los jobs de procesado de grabación que quedaron encolados. La base de estos tests deja la cola simulada (`Queue::fake`): en producción los
     * corre el worker, acá se los ejecuta a mano después de comprobar que se encolaron.
     *
     * @param int $esperados Cuántos jobs tienen que haber quedado encolados.
     *
     * @return void
     */
    private function correr_los_jobs_de_grabacion(int $esperados): void
    {
        $jobs = Queue::pushed(ProcesarGrabacionDelDiagnosticoJob::class);
        $this->assertCount($esperados, $jobs, 'El procesado se encola (no corre dentro del pedido).');
        foreach ($jobs as $job) {
            $job->handle();
        }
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
     * Inserta una grabación directo en la base (para armar el escenario sin depender del endpoint).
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
     * Los pedidos de la prueba a Recall que son un alta de bot.
     *
     * @return array<int, Request>
     */
    private function altas_de_bot(): array
    {
        $altas = [];
        foreach (Http::recorded() as $par) {
            $request = $par[0];
            if ($request->method() === 'POST' && (string) $request->url() === self::RECALL . '/bot/') {
                $altas[] = $request;
            }
        }

        return $altas;
    }

    /**
     * Lo que NO tiene que cambiar cuando una grabación termina: la cantidad de llamadas del closer, de socios sugeridos y de mensajes salientes del lead,
     * y el `status` del lead.
     *
     * @param int $lead_id Id del lead.
     *
     * @return array<string, mixed>
     */
    private function lo_que_no_debe_cambiar(int $lead_id): array
    {
        return [
            'lead_calls'                 => (int) DB::table('lead_calls')->count(),
            'lead_partners'              => (int) DB::table('lead_partners')->count(),
            'lead_messages_salientes'    => (int) DB::table('lead_messages')->where('sender', '!=', 'lead')->count(),
            'whatsapp_web_envios'        => (int) DB::table('whatsapp_web_envios')->count(),
            'whatsapp_personal_messages' => (int) DB::table('whatsapp_personal_messages')->count(),
            'status_del_lead'            => (string) DB::table('leads')->where('id', $lead_id)->value('status'),
        ];
    }

    // ------------------------------------------------------------------------------------------
    // CA20: mandar el bot
    // ------------------------------------------------------------------------------------------

    /**
     * CA20. Sin link pegado y sin `reunion_meet_url` es 422; un link que no es de una videollamada (otro host, o un host que sólo empieza igual) es 422; sin
     * Recall activo es 422 «Recall no está configurado». Nada de eso llama a Recall ni deja filas.
     *
     * @return void
     */
    public function test_enviar_bot_validaciones_y_join_at(): void
    {
        $enviado = $this->diagnostico_con_reunion(null, null);
        $id      = (int) $enviado['cuestionario']->id;

        $sin_link = $this->enviar_bot($id);
        $sin_link->assertStatus(422);
        $this->assertNotEmpty($sin_link->json('errores'), 'Sin link el 422 trae `errores`.');

        foreach (['https://ejemplo.com/reunion', 'https://meet.google.com.malicioso.test/abc', 'no es un link', 'https://zoom.us.otro.test/j/1'] as $link) {
            $invalido = $this->enviar_bot($id, ['meet_url' => $link]);
            $invalido->assertStatus(422);
            $this->assertNotEmpty($invalido->json('errores'), 'El link «' . $link . '» no es de una videollamada.');
        }

        $this->configurar_recall(false);
        $sin_recall = $this->enviar_bot($id, ['meet_url' => self::MEET]);
        $sin_recall->assertStatus(422);
        $this->assertStringContainsString('Recall no está configurado', json_encode($sin_recall->json(), JSON_UNESCAPED_UNICODE));
        $this->configurar_recall(true);

        $this->assertNull($this->grabacion_de($id), 'Los rechazos no dejan ninguna fila.');
        $this->assertCount(0, $this->altas_de_bot(), 'Los rechazos no llaman a Recall.');

        /* Un diagnóstico inexistente es 404. */
        $this->enviar_bot(999999, ['meet_url' => self::MEET])->assertStatus(404);

        /* Con el link pegado: el bot se da de alta con ese link y la fila queda programada con el id del bot. */
        $ok = $this->enviar_bot($id, ['meet_url' => self::MEET]);
        $ok->assertStatus(201);
        $this->assertSame('programado', $ok->json('grabacion.estado'));
        $fila = $this->grabacion_de($id);
        $this->assertSame('programado', $fila->estado);
        $this->assertSame('bot-1', $fila->recall_bot_id);
        $this->assertSame(self::MEET, $fila->meet_url);
        $this->assertSame((int) $this->lucas->id, (int) $fila->admin_id);
        $altas = $this->altas_de_bot();
        $this->assertCount(1, $altas);
        $this->assertSame(self::MEET, $altas[0]['meeting_url']);
        $this->assertArrayNotHasKey('join_at', $altas[0]->data(), 'Sin reunión futura el bot entra ya.');

        /* Con una activa, otra es 409. */
        $this->enviar_bot($id, ['meet_url' => self::MEET])->assertStatus(409);
        $this->assertSame(1, DB::table('diagnostico_grabaciones')->where('lead_cuestionario_id', $id)->count());

        /* GET lista las grabaciones del diagnóstico. */
        $lista = $this->getJson('/api/admin/cuestionarios/' . $id . '/grabaciones');
        $lista->assertStatus(200);
        $this->assertCount(1, $lista->json('grabaciones'));
        $this->assertSame('programado', $lista->json('grabaciones.0.estado'));
    }

    /**
     * CA20. Sin link pegado se usa el `reunion_meet_url` del diagnóstico; con la reunión dentro de 2 horas el alta lleva `join_at` (el momento de la reunión);
     * con la reunión a 5 minutos (< 10) no lleva `join_at`.
     *
     * @return void
     */
    public function test_usa_el_link_de_la_reunion_y_programa_el_ingreso(): void
    {
        $inicio  = Carbon::now()->addHours(2)->startOfMinute();
        $enviado = $this->diagnostico_con_reunion(self::MEET, $inicio->toDateTimeString());
        $id      = (int) $enviado['cuestionario']->id;

        $this->enviar_bot($id)->assertStatus(201);
        $altas = $this->altas_de_bot();
        $this->assertCount(1, $altas);
        $this->assertSame(self::MEET, $altas[0]['meeting_url'], 'Sin link pegado usa el de la reunión.');
        $this->assertArrayHasKey('join_at', $altas[0]->data(), 'La reunión es futura: el bot se programa.');
        $this->assertTrue(Carbon::parse($altas[0]['join_at'])->equalTo($inicio), 'El bot entra a la hora de la reunión.');
        $this->assertNotNull($this->grabacion_de($id)->join_at, 'La fila guarda cuándo entra el bot.');

        /* Reunión a 5 minutos: no se programa, entra ya. */
        $cerca = $this->diagnostico_con_reunion(self::MEET, Carbon::now()->addMinutes(5)->toDateTimeString());
        $this->enviar_bot((int) $cerca['cuestionario']->id)->assertStatus(201);
        $altas = $this->altas_de_bot();
        $this->assertCount(2, $altas);
        $this->assertArrayNotHasKey('join_at', $altas[1]->data(), 'Con menos de 10 minutos de margen no se programa.');
    }

    /**
     * CA20. Si Recall falla (500) la fila queda `error` con el motivo y la respuesta es 502; una grabación en error no bloquea un reintento.
     *
     * @return void
     */
    public function test_recall_falla_deja_la_fila_en_error_y_se_puede_reintentar(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, null);
        $id      = (int) $enviado['cuestionario']->id;

        $this->alta_de_bot = ['estado' => 500];
        $falla = $this->enviar_bot($id);
        $falla->assertStatus(502);

        $fila = $this->grabacion_de($id);
        $this->assertNotNull($fila, 'La falla deja la fila.');
        $this->assertSame('error', $fila->estado);
        $this->assertNotSame('', trim((string) $fila->error), 'La fila dice por qué falló.');
        $this->assertNull($fila->recall_bot_id);

        $this->alta_de_bot = ['estado' => 200];
        $this->enviar_bot($id)->assertStatus(201);
        $this->assertSame('programado', $this->grabacion_de($id)->estado);
        $this->assertSame(2, (int) DB::table('diagnostico_grabaciones')->where('lead_cuestionario_id', $id)->count());
    }

    /**
     * CA20. Sólo lo ve Lucas (subgrupo `conversacion_personal`): otro admin humano recibe 404, un perfil «Sólo Leads» 403, y no se crea nada.
     *
     * @return void
     */
    public function test_solo_lucas_manda_el_bot(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, null);
        $id      = (int) $enviado['cuestionario']->id;

        $this->loguear_a($this->crear_admin_del_tablero('Otro'));
        $this->enviar_bot($id)->assertStatus(404);
        $this->getJson('/api/admin/cuestionarios/' . $id . '/grabaciones')->assertStatus(404);

        $this->loguear_a($this->crear_admin_del_tablero('Juan', true));
        $this->enviar_bot($id)->assertStatus(403);

        $this->assertNull($this->grabacion_de($id));
        $this->assertCount(0, $this->altas_de_bot());
    }

    // ------------------------------------------------------------------------------------------
    // CA21: el webhook y el resumen
    // ------------------------------------------------------------------------------------------

    /**
     * CA21. Los eventos de estado del bot mueven la grabación (`bot.in_call_recording` → `en_la_llamada`, `bot.call_ended` → `procesando`); `bot.done` deja
     * `lista` con la transcripción formateada y el resumen, `reunion_realizada_at` puesto y la etapa registrada en Meta, sin ningún efecto de llamada del closer
     * (ni `LeadCall`, ni `LeadPartner`, ni cambio de `status`, ni mensaje saliente). `bot.fatal` deja `error` con el `sub_code`.
     *
     * @return void
     */
    public function test_webhook_estados_y_transcripcion_sin_efectos(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, null);
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;
        $this->enviar_bot($id)->assertStatus(201);
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_realizada_at'), 'Precondición: la reunión no está dada por realizada.');
        $antes = $this->lo_que_no_debe_cambiar($lead_id);

        $this->webhook_de_recall('bot.in_call_recording', 'bot-1')->assertStatus(200);
        $this->assertSame('en_la_llamada', $this->grabacion_de($id)->estado);

        $this->webhook_de_recall('bot.call_ended', 'bot-1')->assertStatus(200);
        $this->assertSame('procesando', $this->grabacion_de($id)->estado);

        $this->webhook_de_recall('bot.done', 'bot-1')->assertStatus(200);
        $this->assertSame('procesando', $this->grabacion_de($id)->estado, 'Antes de que corra el job sigue procesando.');
        $this->correr_los_jobs_de_grabacion(1);
        $fila = $this->grabacion_de($id);
        $this->assertSame('lista', $fila->estado);
        $this->assertSame(self::TRANSCRIPCION, $fila->transcripcion);
        $this->assertNotNull($fila->terminada_at);
        /* Sin resumen (misión videollamada-grabar-video): sólo se guarda la transcripción y no se le pide nada al modelo. */
        $this->assertNull($fila->resumen);
        $this->assertCount(0, Http::recorded(function (Request $request) {
            return strpos((string) $request->url(), 'api.deepseek.com') !== false;
        }));

        /* La reunión se da por realizada y la etapa sale hacia Meta (camino de U1). */
        $this->assertNotNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_realizada_at'), 'La grabación lista da la reunión por realizada.');
        $this->assertCount(1, $this->filas_de_evento($lead_id, LeadEventoMeta::CANAL_WEB, 'Schedule'), 'La etapa del embudo queda registrada en Meta.');

        /* Nada de lo que hace una llamada del closer. */
        $this->assertSame($antes, $this->lo_que_no_debe_cambiar($lead_id), 'La grabación del diagnóstico no crea llamadas, socios ni mensajes ni cambia el estado del lead.');

        /* Un segundo diagnóstico: el bot se cae. */
        $otro = $this->diagnostico_con_reunion(self::MEET, null);
        $otro_id = (int) $otro['cuestionario']->id;
        $this->enviar_bot($otro_id)->assertStatus(201);
        $this->webhook_de_recall('bot.fatal', 'bot-2', 'meeting_not_found')->assertStatus(200);
        $caida = $this->grabacion_de($otro_id);
        $this->assertSame('error', $caida->estado);
        $this->assertStringContainsString('meeting_not_found', (string) $caida->error);
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $otro_id)->value('reunion_realizada_at'), 'Un bot caído no da la reunión por realizada.');
    }

    /**
     * CA21. Si Recall no devuelve transcripción, la grabación queda `error` con «Recall no devolvió transcripción» y la reunión NO se da por realizada.
     *
     * @return void
     */
    public function test_transcripcion_vacia_deja_error(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, null);
        $id      = (int) $enviado['cuestionario']->id;
        $this->enviar_bot($id)->assertStatus(201);

        /* El bot no tiene grabaciones: `get_transcript` devuelve null. */
        Http::swap(new Factory());
        Http::fake(function (Request $request) {
            if (preg_match('#/api/v1/bot/([^/]+)/$#', (string) $request->url()) === 1) {
                return Http::response(['id' => 'bot-1', 'status_changes' => [['code' => 'done']], 'recordings' => []], 200);
            }

            return $this->responder_como_google($request);
        });

        $this->webhook_de_recall('bot.done', 'bot-1')->assertStatus(200);
        $this->correr_los_jobs_de_grabacion(1);
        $fila = $this->grabacion_de($id);
        $this->assertSame('error', $fila->estado);
        $this->assertSame('Recall no devolvió transcripción', $fila->error);
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_realizada_at'));
    }

    /**
     * CA21. Un `bot.done` de un bot de una `LeadCall` (llamada del closer) sigue el camino de siempre: la llamada queda `completada` con su resumen y el lead
     * pasa a `closer_activo`; no se crea ninguna grabación de diagnóstico.
     *
     * @return void
     */
    public function test_leadcall_sigue_igual(): void
    {
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDays(1));
        $lead    = $enviado['lead'];
        $this->assertNotNull($lead, 'Precondición: hay un lead.');
        DB::table('leads')->where('id', $lead->id)->update(['status' => 'demo_realizada']);

        $llamada = LeadCall::create([
            'lead_id'       => $lead->id,
            'meet_url'      => self::MEET,
            'recall_bot_id' => 'bot-de-la-llamada',
            'estado'        => 'pendiente',
            'scheduled_at'  => Carbon::now()->subMinutes(30),
        ]);

        $this->webhook_de_recall('bot.done', 'bot-de-la-llamada')->assertStatus(200);

        $llamada->refresh();
        $this->assertSame('completada', (string) $llamada->estado, 'La llamada del closer se procesa como siempre.');
        $this->assertSame(self::TRANSCRIPCION, (string) $llamada->transcript);
        /* Sin resumen (misión videollamada-grabar-video). */
        $this->assertNull($llamada->call_summary);
        $this->assertCount(0, Http::recorded(function (Request $request) {
            return strpos((string) $request->url(), 'api.deepseek.com') !== false;
        }));
        $this->assertSame('closer_activo', (string) DB::table('leads')->where('id', $lead->id)->value('status'));
        $this->assertSame(0, (int) DB::table('diagnostico_grabaciones')->count(), 'Un bot de llamada no crea grabaciones del diagnóstico.');
    }

    // ------------------------------------------------------------------------------------------
    // CA22: el conciliador
    // ------------------------------------------------------------------------------------------

    /**
     * CA22. `diagnostico:grabaciones-conciliar` procesa un bot que terminó (`done`) sin que llegara el webhook, marca `error` el bot caído (`fatal`) y el
     * programado vencido (3 h pasadas de `join_at` sin entrar), refleja `en_la_llamada` y NO toca ni consulta las finales ni las de más de 24 h. Está agendado
     * cada 5 minutos.
     *
     * @return void
     */
    public function test_conciliador(): void
    {
        $a = $this->diagnostico_con_reunion(self::MEET, null);
        $b = $this->diagnostico_con_reunion(self::MEET, null);
        $c = $this->diagnostico_con_reunion(self::MEET, null);
        $d = $this->diagnostico_con_reunion(self::MEET, null);
        $e = $this->diagnostico_con_reunion(self::MEET, null);
        $f = $this->diagnostico_con_reunion(self::MEET, null);

        /* A: terminó y el webhook no llegó. B: se cayó. C: programado y el bot nunca entró. D: está grabando. E: vieja (> 24 h). F: ya lista. */
        $this->estado_de_bots = ['bot-a' => 'done', 'bot-b' => 'fatal', 'bot-c' => 'joining_call', 'bot-d' => 'in_call_recording', 'bot-e' => 'done', 'bot-f' => 'done'];
        $ahora = Carbon::now();
        $this->insertar_grabacion((int) $a['cuestionario']->id, ['estado' => 'procesando', 'recall_bot_id' => 'bot-a']);
        $this->insertar_grabacion((int) $b['cuestionario']->id, ['estado' => 'en_la_llamada', 'recall_bot_id' => 'bot-b']);
        $this->insertar_grabacion((int) $c['cuestionario']->id, ['estado' => 'programado', 'recall_bot_id' => 'bot-c', 'join_at' => $ahora->copy()->subHours(4)->toDateTimeString()]);
        $this->insertar_grabacion((int) $d['cuestionario']->id, ['estado' => 'programado', 'recall_bot_id' => 'bot-d', 'join_at' => $ahora->copy()->subMinutes(20)->toDateTimeString()]);
        $this->insertar_grabacion((int) $e['cuestionario']->id, [
            'estado' => 'procesando', 'recall_bot_id' => 'bot-e',
            'created_at' => $ahora->copy()->subHours(30)->toDateTimeString(), 'updated_at' => $ahora->copy()->subHours(30)->toDateTimeString(),
        ]);
        $this->insertar_grabacion((int) $f['cuestionario']->id, ['estado' => 'lista', 'recall_bot_id' => 'bot-f', 'transcripcion' => 'ya estaba']);

        $this->artisan('diagnostico:grabaciones-conciliar')->assertExitCode(0);

        $this->correr_los_jobs_de_grabacion(1);
        $this->assertSame('lista', $this->grabacion_de((int) $a['cuestionario']->id)->estado, 'Un bot `done` sin webhook se encola y se procesa.');
        $this->assertSame(self::TRANSCRIPCION, $this->grabacion_de((int) $a['cuestionario']->id)->transcripcion);
        $this->assertSame('error', $this->grabacion_de((int) $b['cuestionario']->id)->estado, 'Un bot `fatal` queda en error.');
        $vencida = $this->grabacion_de((int) $c['cuestionario']->id);
        $this->assertSame('error', $vencida->estado);
        $this->assertSame('El bot no entró a la videollamada', $vencida->error);
        $this->assertSame('en_la_llamada', $this->grabacion_de((int) $d['cuestionario']->id)->estado, 'Un bot grabando se refleja.');
        $this->assertSame('procesando', $this->grabacion_de((int) $e['cuestionario']->id)->estado, 'Las de más de 24 h no se tocan.');
        $this->assertSame('ya estaba', $this->grabacion_de((int) $f['cuestionario']->id)->transcripcion, 'Las finales no se tocan.');

        $consultados = [];
        foreach (Http::recorded() as $par) {
            $request = $par[0];
            if ($request->method() === 'GET' && preg_match('#/api/v1/bot/([^/]+)/$#', (string) $request->url(), $partes) === 1) {
                $consultados[] = $partes[1];
            }
        }
        $this->assertNotContains('bot-e', $consultados, 'No se consulta a Recall por una grabación de más de 24 h.');
        $this->assertNotContains('bot-f', $consultados, 'No se consulta a Recall por una grabación final.');

        /* Agendado cada 5 minutos. */
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $eventos = array_values(array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'diagnostico:grabaciones-conciliar') !== false;
        }));
        $this->assertCount(1, $eventos, 'El conciliador está en el scheduler.');
        $this->assertSame('*/5 * * * *', $eventos[0]->expression);
    }

    // ------------------------------------------------------------------------------------------
    // CA23: ficha, listado, Sólo Leads y agente
    // ------------------------------------------------------------------------------------------

    /**
     * CA23. La ficha del lead (`GET lead/{id}/cuestionarios`) y el listado general traen `grabaciones` con estado, error, transcripción, resumen y
     * `terminada_at`; un diagnóstico sin grabaciones trae `[]`; el perfil «Sólo Leads» lee la ficha pero NO recibe la clave.
     *
     * @return void
     */
    public function test_grabaciones_en_la_ficha_y_solo_leads(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, null);
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;
        $this->insertar_grabacion($id, [
            'estado'        => 'lista',
            'recall_bot_id' => 'bot-9',
            'transcripcion' => self::TRANSCRIPCION,
            'resumen'       => json_encode(['escenario_cierre' => 'A'], JSON_UNESCAPED_UNICODE),
            'terminada_at'  => Carbon::now()->subMinutes(5)->toDateTimeString(),
        ]);

        $ficha = $this->getJson('/api/admin/lead/' . $lead_id . '/cuestionarios');
        $ficha->assertStatus(200);
        $this->assertCount(1, $ficha->json('cuestionarios.0.grabaciones'));
        $grabacion = $ficha->json('cuestionarios.0.grabaciones.0');
        $this->assertSame('lista', $grabacion['estado']);
        $this->assertSame(self::TRANSCRIPCION, $grabacion['transcripcion']);
        $this->assertSame('A', $grabacion['resumen']['escenario_cierre']);
        $this->assertNotNull($grabacion['terminada_at']);
        $this->assertArrayHasKey('error', $grabacion);

        $listado = $this->getJson('/api/admin/cuestionarios?per_page=50');
        $listado->assertStatus(200);
        $propio = null;
        foreach ($listado->json('cuestionarios') as $item) {
            if ((int) $item['id'] === $id) {
                $propio = $item;
            }
        }
        $this->assertNotNull($propio, 'El diagnóstico está en el listado.');
        $this->assertSame('lista', $propio['grabaciones'][0]['estado']);

        /* Sin grabaciones: lista vacía. */
        $sin = $this->diagnostico('tibio', Carbon::now()->subDays(1));
        $vacia = $this->getJson('/api/admin/lead/' . $sin['lead']->id . '/cuestionarios');
        $vacia->assertStatus(200);
        $this->assertSame([], $vacia->json('cuestionarios.0.grabaciones'));

        /* Sólo Leads lee la ficha, sin las grabaciones. */
        $this->loguear_a($this->crear_admin_del_tablero('Juan', true));
        $juan = $this->getJson('/api/admin/lead/' . $lead_id . '/cuestionarios');
        $juan->assertStatus(200);
        $this->assertSame('calificado', $juan->json('cuestionarios.0.resultado'));
        $this->assertArrayNotHasKey('grabaciones', $juan->json('cuestionarios.0'), 'El perfil Sólo Leads no recibe la transcripción de la videollamada.');
        $this->assertStringNotContainsString('quiero ordenar el stock', $juan->getContent());
    }

    /**
     * CA23. El agente (`GET api/claude/diagnosticos/conversaciones`) lee la grabación de cada diagnóstico con su estado, resumen y transcripción.
     *
     * @return void
     */
    public function test_el_agente_lee_las_grabaciones(): void
    {
        $enviado = $this->diagnostico_con_reunion(self::MEET, null);
        $id      = (int) $enviado['cuestionario']->id;
        $this->insertar_grabacion($id, [
            'estado'        => 'lista',
            'recall_bot_id' => 'bot-9',
            'transcripcion' => self::TRANSCRIPCION,
            'resumen'       => json_encode(['escenario_cierre' => 'A'], JSON_UNESCAPED_UNICODE),
            'terminada_at'  => Carbon::now()->subMinutes(5)->toDateTimeString(),
        ]);

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $respuesta = $this->withHeaders(['X-Claude-Task-Key' => self::CLAVE])->json('GET', '/api/claude/diagnosticos/conversaciones?id=' . $id);
        $respuesta->assertStatus(200);

        $diagnostico = null;
        foreach ((array) $respuesta->json('diagnosticos') as $item) {
            if ((int) $item['id'] === $id) {
                $diagnostico = $item;
            }
        }
        $this->assertNotNull($diagnostico, 'El diagnóstico está en la lectura del agente.');
        $this->assertCount(1, $diagnostico['grabaciones']);
        $this->assertSame('lista', $diagnostico['grabaciones'][0]['estado']);
        $this->assertSame(self::TRANSCRIPCION, $diagnostico['grabaciones'][0]['transcripcion']);
        $this->assertSame('A', $diagnostico['grabaciones'][0]['resumen']['escenario_cierre']);
    }
}
