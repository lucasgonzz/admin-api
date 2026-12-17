<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Jobs\TranscribePersonalAudioJob;
use App\Models\LeadCuestionario;
use App\Models\WhatsappConfig;
use App\Services\WhatsappSendService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Fakes\BytesDeAudioSinteticos;

/**
 * Lo que Lucas manda a mano desde la conversación del diagnóstico: texto en varias burbujas y audio (misión diagnostico-whatsapp-auto, API-3; criterios CA17
 * a CA21 del PLAN §6 y contrato C1 del PLAN «MC-2»).
 *
 * Con la ventana de 24 h abierta y el número personal listo, el texto sale por la Cloud API de Kapso (`WhatsappPersonalEnvioService`), UN POST por burbuja y en
 * orden, sin el tope de 10 segundos entre burbujas del mismo lote; con la ventana cerrada (o el número sin estar listo) se encola un envío `admin`
 * para el worker de WhatsApp Web (202). El audio sólo sale con la ventana abierta, con UNA subida y UN envío, sin reintento (un reintento duplicaría la nota
 * de voz en el WhatsApp del lead).
 *
 * 🔴 Hoy están EN ROJO: las rutas `cuestionarios/{id}/conversacion/enviar|audio`, la columna `whatsapp_personal_messages.enviado_por_admin_id`, la tabla
 * `whatsapp_web_envios` y los cambios a `WhatsappSendService` (reintento del audio, `last_uploaded_media_id()`) no existen.
 */
class EnvioHumanoDelDiagnosticoTest extends BaseDeDiagnosticoWhatsapp
{
    use BytesDeAudioSinteticos;

    /** @var LeadCuestionario Diagnóstico de José (teléfono `TEL_CLIENTE`) con la ventana abierta. */
    private $cuestionario;

    /** @var array<int, string> Archivos temporales creados por el test para subirlos como audio. */
    private $temporales = [];

    /**
     * Un diagnóstico de José con la ventana de 24 h abierta y Kapso contestando bien.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cuestionario = $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE]);
        $this->abrir_ventana(self::TEL_CLIENTE);
        $this->fakear_http($this->stub_de_kapso_ok());
    }

    /**
     * Borra los archivos temporales de audio.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->temporales as $ruta) {
            if (is_file($ruta)) {
                @unlink($ruta);
            }
        }

        parent::tearDown();
    }

    /**
     * `POST conversacion/enviar` como Lucas.
     *
     * @param array<string, mixed> $cuerpo Cuerpo del pedido.
     * @param int|null             $id     Cuestionario (null = el de José).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_texto(array $cuerpo, ?int $id = null)
    {
        return $this->pedir_como_admin($this->lucas, 'POST', $this->ruta_conversacion($id !== null ? $id : (int) $this->cuestionario->id, '/enviar'), $cuerpo);
    }

    /**
     * `POST conversacion/audio` (multipart) como Lucas, con un archivo temporal de los bytes dados.
     *
     * @param string               $bytes   Contenido del archivo.
     * @param string               $nombre  Nombre original del archivo.
     * @param string               $mime    Mime que declara el navegador.
     * @param array<string, mixed> $campos  Campos del formulario (`op`…); `audio` lo pone el helper.
     * @param int|null             $id      Cuestionario (null = el de José).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function subir_audio(string $bytes, string $nombre = 'nota.ogg', string $mime = 'audio/ogg', array $campos = [], ?int $id = null)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'diag_audio_');
        file_put_contents($ruta, $bytes);
        $this->temporales[] = $ruta;

        $this->app['auth']->forgetGuards();
        Auth::forgetGuards();
        Sanctum::actingAs($this->lucas);

        return $this->post(
            $this->ruta_conversacion($id !== null ? $id : (int) $this->cuestionario->id, '/audio'),
            array_merge(['audio' => new UploadedFile($ruta, $nombre, $mime, null, true), 'op' => 'op-audio-0001'], $campos),
            ['Accept' => 'application/json']
        );
    }

    /**
     * Stub de Kapso para el audio: la subida devuelve `MEDIA-UP-1` y el envío un wamid.
     *
     * @param int $estado_del_envio Estado HTTP de `POST /messages`.
     *
     * @return array<string, mixed>
     */
    private function stub_de_audio(int $estado_del_envio = 200): array
    {
        return [
            'https://api.kapso.ai/meta/whatsapp/v24.0/' . self::PNI_PERSONAL . '/media' => Http::response(['id' => 'MEDIA-UP-1'], 200),
            $this->url_de_envio(self::PNI_PERSONAL)                                     => Http::response($estado_del_envio === 200 ? ['messages' => [['id' => 'wamid.AUDIO.1']]] : ['error' => 'boom'], $estado_del_envio),
        ];
    }

    /**
     * Esperado de CA17: con la ventana abierta, dos burbujas salen por la Cloud API del número PERSONAL, en orden y sin 429 entre ellas; quedan dos filas
     * `out/cloud_api` con `op_id` `<op>:1` y `<op>:2` y el admin que las mandó; repetir el mismo pedido no manda nada más.
     *
     * @return void
     */
    public function test_ventana_abierta_varias_burbujas(): void
    {
        $respuesta = $this->enviar_texto(['burbujas' => ['Hola José, te cuento algo', 'Y otra cosa más'], 'op' => 'op-humano-0001']);

        $respuesta->assertStatus(200);
        $this->assertSame('cloud_api', $respuesta->json('canal'));
        $enviados = $respuesta->json('enviados');
        $this->assertCount(2, $enviados);
        foreach ($enviados as $indice => $enviado) {
            $this->assertSame($indice + 1, $enviado['n']);
            $this->assertIsInt($enviado['mensaje_id']);
            $this->assertContains($enviado['estado'], ['enviado', 'simulado']);
        }

        $pedidos = $this->pedidos_del_personal('/messages');
        $this->assertCount(2, $pedidos, 'Una llamada a Kapso por burbuja.');
        $this->assertSame('Hola José, te cuento algo', $pedidos[0]->data()['text']['body']);
        $this->assertSame('Y otra cosa más', $pedidos[1]->data()['text']['body']);
        $this->assertSame(self::TEL_CLIENTE_WA, $pedidos[0]->data()['to']);

        $filas = DB::table('whatsapp_personal_messages')->where('direccion', 'out')->where('op_id', 'like', 'op-humano-0001:%')->orderBy('id')->get();
        $this->assertCount(2, $filas);
        $this->assertSame(['op-humano-0001:1', 'op-humano-0001:2'], $filas->pluck('op_id')->all());
        foreach ($filas as $fila) {
            $this->assertSame('cloud_api', $fila->origen);
            $this->assertSame(self::TEL_CLIENTE, $fila->chat_telefono);
            $this->assertSame(self::PNI_PERSONAL, $fila->phone_number_id);
            $this->assertSame((int) $this->lucas->id, (int) $fila->enviado_por_admin_id);
            $this->assertSame('enviado', $fila->estado);
        }
        $this->assertSame(['Hola José, te cuento algo', 'Y otra cosa más'], $filas->pluck('cuerpo')->all());
        $this->assertSame([(int) $enviados[0]['mensaje_id'], (int) $enviados[1]['mensaje_id']], $filas->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all());

        /* El mismo pedido otra vez: ni un POST más a Kapso. */
        $repetido = $this->enviar_texto(['burbujas' => ['Hola José, te cuento algo', 'Y otra cosa más'], 'op' => 'op-humano-0001']);
        $repetido->assertStatus(200);
        $this->assertCount(2, $this->pedidos_del_personal('/messages'), 'Repetir la op no vuelve a mandar.');
        $this->assertSame(2, DB::table('whatsapp_personal_messages')->where('op_id', 'like', 'op-humano-0001:%')->count());
    }

    /**
     * Esperado de C1: la misma `op` con otro contenido es 409 `op_con_otro_contenido`, y no sale nada nuevo.
     *
     * @return void
     */
    public function test_la_misma_op_con_otro_contenido_es_409(): void
    {
        $this->enviar_texto(['burbujas' => ['Primero'], 'op' => 'op-humano-0002'])->assertStatus(200);

        $otro = $this->enviar_texto(['burbujas' => ['Otro texto distinto'], 'op' => 'op-humano-0002']);

        $otro->assertStatus(409);
        $this->assertSame('op_con_otro_contenido', $otro->json('code'));
        $this->assertCount(1, $this->pedidos_del_personal('/messages'));
    }

    /**
     * Esperado de C1: validaciones del pedido de envío. 1 a 6 burbujas de 1 a 4096 caracteres tras recortar espacios (`burbujas_invalidas`), `op` de 8 a 80
     * caracteres `[A-Za-z0-9._:-]` (`op_invalida`) y ninguna clave de más (`clave_desconocida`): todo 422 y sin salir a la red.
     *
     * @return void
     */
    public function test_validaciones_del_envio(): void
    {
        $casos = [
            'sin burbujas'               => [['burbujas' => [], 'op' => 'op-valida-0001'], 'burbujas_invalidas'],
            'burbujas no es una lista'   => [['burbujas' => 'hola', 'op' => 'op-valida-0001'], 'burbujas_invalidas'],
            'siete burbujas'             => [['burbujas' => ['a', 'b', 'c', 'd', 'e', 'f', 'g'], 'op' => 'op-valida-0001'], 'burbujas_invalidas'],
            'una burbuja vacía'          => [['burbujas' => ['hola', '   '], 'op' => 'op-valida-0001'], 'burbujas_invalidas'],
            'una burbuja de 4097'        => [['burbujas' => [str_repeat('x', 4097)], 'op' => 'op-valida-0001'], 'burbujas_invalidas'],
            'op demasiado corta'         => [['burbujas' => ['hola'], 'op' => 'corto'], 'op_invalida'],
            'op con espacios'            => [['burbujas' => ['hola'], 'op' => 'op con espacios'], 'op_invalida'],
            'op demasiado larga'         => [['burbujas' => ['hola'], 'op' => str_repeat('a', 81)], 'op_invalida'],
            'sin op'                     => [['burbujas' => ['hola']], 'op_invalida'],
            'una clave que no existe'    => [['burbujas' => ['hola'], 'op' => 'op-valida-0001', 'lote' => 'op-valida-0001'], 'clave_desconocida'],
            'el admin_id no se acepta'   => [['burbujas' => ['hola'], 'op' => 'op-valida-0001', 'admin_id' => 99], 'clave_desconocida'],
        ];

        foreach ($casos as $descripcion => $caso) {
            $respuesta = $this->enviar_texto($caso[0]);
            $respuesta->assertStatus(422);
            $this->assertSame($caso[1], $respuesta->json('code'), $descripcion);
        }

        $this->assertCount(0, $this->pedidos_del_personal('/messages'), 'Ningún pedido inválido sale a Kapso.');
        $this->assertSame(0, DB::table('whatsapp_personal_messages')->where('direccion', 'out')->count());
    }

    /**
     * Con 20 salientes recientes, el texto de Diagnóstico sale igual por Cloud API.
     *
     * @return void
     */
    public function test_texto_con_cupo_horario_completo(): void
    {
        $this->completar_cupo_horario();

        $respuesta = $this->enviar_texto(['burbujas' => ['Una más'], 'op' => 'op-humano-0003']);

        $respuesta->assertOk()->assertJsonPath('canal', 'cloud_api');
        $this->assertCount(1, $this->pedidos_del_personal('/messages'));
        $this->assertDatabaseHas('whatsapp_personal_messages', [
            'chat_telefono' => self::TEL_CLIENTE,
            'origen'        => 'cloud_api',
            'op_id'         => 'op-humano-0003:1',
        ]);
    }

    /**
     * Con el cupo horario completo, un envío reciente al mismo lead sigue imponiendo la pausa por destinatario.
     *
     * @return void
     */
    public function test_pausa_por_destinatario_con_cupo_horario_completo(): void
    {
        $this->completar_cupo_horario();
        $this->sembrar_mensaje([
            'chat_telefono' => self::TEL_CLIENTE,
            'direccion'     => 'out',
            'origen'        => 'cloud_api',
            'estado'        => 'enviado',
            'op_id'         => 'reciente-mismo-lead',
            'created_at'    => Carbon::now()->toDateTimeString(),
        ]);

        $respuesta = $this->enviar_texto(['burbujas' => ['Una más'], 'op' => 'op-humano-0004']);

        $respuesta->assertStatus(429)
            ->assertJsonPath('code', 'tope_de_envios')
            ->assertJsonPath('message', 'Ya se le escribió a ese teléfono hace menos de 10 segundos.');
        $this->assertCount(0, $this->pedidos_del_personal('/messages'));
    }

    /**
     * Completa el cupo horario del número personal con salientes a otros destinatarios.
     *
     * @return void
     */
    private function completar_cupo_horario(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->sembrar_mensaje([
                'chat_telefono' => '+5493415559' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'direccion'     => 'out',
                'origen'        => 'cloud_api',
                'cuerpo'        => 'Mensaje ' . $i,
                'estado'        => 'enviado',
                'op_id'         => 'tope-previo-' . $i,
                'sent_at'       => Carbon::now()->subMinutes(10),
                'created_at'    => Carbon::now()->subMinutes(10)->toDateTimeString(),
            ]);
        }
    }

    /**
     * Esperado de CA18: con la ventana cerrada el texto no sale por Kapso: se encola un envío `admin` para el worker de WhatsApp Web (202 con el
     * envío), programado para ya y vigente 6 horas, con quién lo creó.
     *
     * @return void
     */
    public function test_ventana_cerrada_va_a_la_cola(): void
    {
        $telefono     = '+5493415559991';
        $cuestionario = $this->crear_cuestionario(['telefono' => $telefono]);
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'in', 'cuerpo' => 'Hola, hace rato', 'sent_at' => Carbon::now()->subHours(30)]);

        $respuesta = $this->enviar_texto(['burbujas' => ['Hola, te escribo por acá', 'Contame qué necesitás'], 'op' => 'op-humano-0004'], (int) $cuestionario->id);

        $respuesta->assertStatus(202);
        $this->assertSame('whatsapp_web', $respuesta->json('canal'));
        $envio = $respuesta->json('envio');
        $this->assertEqualsCanonicalizing(ConversacionDelDiagnosticoTest::CLAVES_DE_ENVIO, array_keys($envio));
        $this->assertSame('admin', $envio['origen']);
        $this->assertSame('programado', $envio['estado']);
        $this->assertSame(['Hola, te escribo por acá', 'Contame qué necesitás'], $envio['burbujas']);
        $this->assertTrue($envio['cancelable']);

        $fila = DB::table('whatsapp_web_envios')->where('id', $envio['id'])->first();
        $this->assertSame('admin', $fila->origen);
        $this->assertSame('programado', $fila->estado);
        $this->assertSame($telefono, $fila->chat_telefono);
        $this->assertSame((int) $cuestionario->id, (int) $fila->lead_cuestionario_id);
        $this->assertSame((int) $this->lucas->id, (int) $fila->creado_por_admin_id);
        $this->assertEqualsWithDelta(0, $this->minutos_entre(Carbon::now(), $this->momento_de($fila->programado_para)), 1, 'Sale ya.');
        $this->assertEqualsWithDelta(360, $this->minutos_entre(Carbon::now(), $this->momento_de($fila->vence_at)), 2, 'Vigente 6 horas.');
        $this->assertSame(['Hola, te escribo por acá', 'Contame qué necesitás'], json_decode((string) $fila->burbujas, true));

        $this->assertCount(0, $this->pedidos_del_personal('/messages'), 'Con la ventana cerrada no se le habla a Kapso.');
        $this->assertSame(0, DB::table('whatsapp_personal_messages')->where('op_id', 'like', 'op-humano-0004%')->count());
    }

    /**
     * Esperado de CA18: con el número personal sin estar listo (apagado) el texto también va a la cola de WhatsApp Web aunque la ventana esté abierta.
     *
     * @return void
     */
    public function test_numero_no_listo_va_a_la_cola(): void
    {
        WhatsappConfig::query()->where('proposito', 'personal')->update(['is_active' => false]);

        $respuesta = $this->enviar_texto(['burbujas' => ['Hola'], 'op' => 'op-humano-0005']);

        $respuesta->assertStatus(202);
        $this->assertSame('whatsapp_web', $respuesta->json('canal'));
        $this->assertCount(0, $this->pedidos_del_personal('/messages'));
        $this->assertSame(1, DB::table('whatsapp_web_envios')->where('origen', 'admin')->where('chat_telefono', self::TEL_CLIENTE)->count());
    }

    /**
     * Esperado de CA19: si Kapso falla con un 500 en la segunda burbuja, el pedido es 502 `envio_incierto` con `enviados = 1`, la tercera no se intenta y la
     * fila de la segunda queda `incierto`; con un rechazo 400 es 422 `envio_rechazado` y la fila queda `fallido`.
     *
     * @return void
     */
    public function test_falla_a_mitad(): void
    {
        $this->fakear_http([
            $this->url_de_envio(self::PNI_PERSONAL) => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.MITAD.1']]], 200)
                ->push(['error' => 'boom'], 500)
                ->push(['messages' => [['id' => 'wamid.MITAD.3']]], 200),
        ]);

        $respuesta = $this->enviar_texto(['burbujas' => ['Primera', 'Segunda', 'Tercera'], 'op' => 'op-humano-0006']);

        $respuesta->assertStatus(502);
        $this->assertSame('envio_incierto', $respuesta->json('code'));
        $this->assertSame(1, $respuesta->json('enviados'));
        $this->assertCount(2, $this->pedidos_del_personal('/messages'), 'La tercera no se intenta, y la segunda no se reintenta.');
        $this->assertSame('enviado', DB::table('whatsapp_personal_messages')->where('op_id', 'op-humano-0006:1')->value('estado'));
        $this->assertSame('incierto', DB::table('whatsapp_personal_messages')->where('op_id', 'op-humano-0006:2')->value('estado'));
        $this->assertSame(0, DB::table('whatsapp_personal_messages')->where('op_id', 'op-humano-0006:3')->count());

        /* Pasan unos minutos: el tope de 10 segundos por teléfono sólo corta envíos casi simultáneos. */
        $this->fijar_ahora('2026-12-12 10:05:00');
        $this->fakear_http([
            $this->url_de_envio(self::PNI_PERSONAL) => Http::sequence()
                ->push(['messages' => [['id' => 'wamid.RECHAZO.1']]], 200)
                ->push(['error' => ['message' => 'Invalid parameter']], 400),
        ]);

        $rechazo = $this->enviar_texto(['burbujas' => ['Uno', 'Dos'], 'op' => 'op-humano-0007']);

        $rechazo->assertStatus(422);
        $this->assertSame('envio_rechazado', $rechazo->json('code'));
        $this->assertSame(1, $rechazo->json('enviados'));
        $this->assertSame('fallido', DB::table('whatsapp_personal_messages')->where('op_id', 'op-humano-0007:2')->value('estado'));
    }

    /**
     * Esperado de CA20 (audio): con la ventana abierta un audio ogg hace UNA subida y UN envío; deja una fila `audio` con el `media_id` subido y quién lo
     * mandó, borra el archivo y encola la transcripción en `database` si está habilitada. El envío funciona con el cupo horario personal completo.
     *
     * @return void
     */
    public function test_audio_con_cupo_horario_completo(): void
    {
        $this->completar_cupo_horario();
        Storage::fake('local');
        config(['services.openai_transcription.enabled' => true, 'services.openai_transcription.api_key' => 'clave-de-prueba']);
        $this->fakear_http($this->stub_de_audio());

        $respuesta = $this->subir_audio($this->bytes_ogg_opus());

        $respuesta->assertStatus(200);
        $this->assertIsInt($respuesta->json('mensaje_id'));
        $this->assertContains($respuesta->json('estado'), ['enviado', 'simulado']);

        $this->assertCount(1, $this->pedidos_del_personal('/media'), 'Una subida.');
        $envios = $this->pedidos_del_personal('/messages');
        $this->assertCount(1, $envios, 'Un envío.');
        $this->assertSame('audio', $envios[0]->data()['type']);
        $this->assertSame('MEDIA-UP-1', $envios[0]->data()['audio']['id']);
        $this->assertSame(self::TEL_CLIENTE_WA, $envios[0]->data()['to']);

        $fila = DB::table('whatsapp_personal_messages')->where('id', $respuesta->json('mensaje_id'))->first();
        $this->assertNotNull($fila);
        $this->assertSame('audio', $fila->tipo);
        $this->assertSame('out', $fila->direccion);
        $this->assertSame('cloud_api', $fila->origen);
        $this->assertSame(self::TEL_CLIENTE, $fila->chat_telefono);
        $this->assertSame('MEDIA-UP-1', $fila->media_id);
        $this->assertSame('audio/ogg', $fila->media_mime);
        $this->assertSame('op-audio-0001', $fila->op_id);
        $this->assertSame((int) $this->lucas->id, (int) $fila->enviado_por_admin_id);

        $this->assertSame([], Storage::disk('local')->allFiles(), 'El audio no se queda en el servidor.');

        $id = (int) $respuesta->json('mensaje_id');
        Queue::assertPushed(TranscribePersonalAudioJob::class, function ($job) use ($id) {
            return (int) $job->message_id === $id && $job->connection === 'database';
        });
    }

    /**
     * Esperado de CA20 (audio): sin la transcripción habilitada no se encola ningún trabajo de transcripción.
     *
     * @return void
     */
    public function test_audio_sin_transcripcion_no_encola(): void
    {
        Storage::fake('local');
        config(['services.openai_transcription.enabled' => false]);
        $this->fakear_http($this->stub_de_audio());

        $this->subir_audio($this->bytes_ogg_opus())->assertStatus(200);

        Queue::assertNotPushed(TranscribePersonalAudioJob::class);
    }

    /**
     * Esperado de CA20 (audio con Kapso caído): si el envío da 500 hay EXACTAMENTE un POST a `/messages` (nada de reintentos: duplicaría la nota de voz), la
     * respuesta es 502 `envio_incierto` y la fila queda `incierto`.
     *
     * @return void
     */
    public function test_audio_sin_reintento_si_kapso_falla(): void
    {
        Storage::fake('local');
        $this->fakear_http($this->stub_de_audio(500));

        $respuesta = $this->subir_audio($this->bytes_ogg_opus());

        $respuesta->assertStatus(502);
        $this->assertSame('envio_incierto', $respuesta->json('code'));
        $this->assertCount(1, $this->pedidos_del_personal('/messages'), 'Un solo POST de envío: un reintento duplicaría el audio.');
        $this->assertSame('incierto', DB::table('whatsapp_personal_messages')->where('op_id', 'op-audio-0001')->value('estado'));
        $this->assertSame([], Storage::disk('local')->allFiles(), 'Tampoco se queda el archivo si falló.');
    }

    /**
     * Esperado de CA20 (ventana cerrada): el audio no puede salir por WhatsApp Web, así que con la ventana cerrada es 422 `ventana_cerrada` con el texto del
     * contrato y no se le habla a Kapso (ni siquiera para subir el archivo).
     *
     * @return void
     */
    public function test_audio_con_la_ventana_cerrada(): void
    {
        Storage::fake('local');
        $telefono     = '+5493415559992';
        $cuestionario = $this->crear_cuestionario(['telefono' => $telefono]);
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'in', 'cuerpo' => 'Hola, hace rato', 'sent_at' => Carbon::now()->subHours(30)]);
        $this->fakear_http($this->stub_de_audio());

        $respuesta = $this->subir_audio($this->bytes_ogg_opus(), 'nota.ogg', 'audio/ogg', [], (int) $cuestionario->id);

        $respuesta->assertStatus(422);
        $this->assertSame('ventana_cerrada', $respuesta->json('code'));
        $this->assertSame('Con la ventana cerrada sólo se puede mandar texto: sale por WhatsApp Web', $respuesta->json('message'));
        $this->assertCount(0, $this->pedidos_a_kapso(), 'Con la ventana cerrada no se le habla a Kapso.');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * Esperado de C1 (audio inválido): un archivo que no es audio (o que falta, o que pasa los 16 MB) es 422 `audio_invalido` y no sale nada; una `op` mala es
     * `op_invalida`.
     *
     * @return void
     */
    public function test_audio_invalido(): void
    {
        Storage::fake('local');
        $this->fakear_http($this->stub_de_audio());

        $texto = $this->subir_audio('esto no es un audio', 'nota.txt', 'text/plain');
        $texto->assertStatus(422);
        $this->assertSame('audio_invalido', $texto->json('code'));

        $grande = $this->subir_audio($this->bytes_ogg_opus() . str_repeat("\0", 16 * 1024 * 1024 + 1));
        $grande->assertStatus(422);
        $this->assertSame('audio_invalido', $grande->json('code'), 'Más de 16 MB no se acepta.');

        $this->app['auth']->forgetGuards();
        Auth::forgetGuards();
        Sanctum::actingAs($this->lucas);
        $sin_archivo = $this->post($this->ruta_conversacion((int) $this->cuestionario->id, '/audio'), ['op' => 'op-audio-0009'], ['Accept' => 'application/json']);
        $sin_archivo->assertStatus(422);
        $this->assertSame('audio_invalido', $sin_archivo->json('code'));

        $op_mala = $this->subir_audio($this->bytes_ogg_opus(), 'nota.ogg', 'audio/ogg', ['op' => 'corto']);
        $op_mala->assertStatus(422);
        $this->assertSame('op_invalida', $op_mala->json('code'));

        $this->assertCount(0, $this->pedidos_a_kapso(), 'Ningún audio inválido sale a Kapso.');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * Esperado de CA21: `WhatsappSendService::send_audio_attachment` conserva su reintento de siempre (un audio con 500 se reintenta), con `sin_reintentos()`
     * hace un único POST de envío, y guarda el `media_id` subido en un getter nuevo (`last_uploaded_media_id()`).
     *
     * @return void
     */
    public function test_audio_sin_reintento_y_compatibilidad(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('audios-prueba/nota.ogg', $this->bytes_ogg_opus());
        $personal   = WhatsappConfig::delProposito(WhatsappConfig::PROPOSITO_PERSONAL);
        $adjunto    = (object) ['disk' => 'local', 'path' => 'audios-prueba/nota.ogg', 'mime' => 'audio/ogg'];
        $destino    = self::TEL_CLIENTE_WA;

        /* Sin pedir nada, el audio con 500 se reintenta como siempre. */
        $this->fakear_http($this->stub_de_audio(500));
        $comun = (new WhatsappSendService())->para($personal);
        $this->assertNull($comun->send_audio_attachment($destino, $adjunto));
        $this->assertGreaterThan(1, count($this->pedidos_del_personal('/messages')), 'Por defecto el audio sigue reintentando.');

        /* Con sin_reintentos(), un único POST de envío. */
        $this->fakear_http($this->stub_de_audio(500));
        $sin = (new WhatsappSendService())->para($personal)->sin_reintentos();
        $this->assertNull($sin->send_audio_attachment($destino, $adjunto));
        $this->assertCount(1, $this->pedidos_del_personal('/messages'), 'Con sin_reintentos() el audio sale una sola vez.');

        /* Con éxito, el media_id subido queda disponible. */
        $this->fakear_http($this->stub_de_audio());
        $bien = (new WhatsappSendService())->para($personal)->sin_reintentos();
        $this->assertSame('wamid.AUDIO.1', $bien->send_audio_attachment($destino, $adjunto));
        $this->assertSame('MEDIA-UP-1', $bien->last_uploaded_media_id());
    }

    /**
     * Guarda de seguridad (CA17, PLAN §2): el agente NO puede usar las claves internas `lote` ni `admin_id` de `WhatsappPersonalEnvioService` por la ruta de
     * agentes `whatsapp-personal/enviar`: su lista de parámetros es cerrada y es 422, sin salir a Kapso. (Ya es verde hoy: protege que la misión no la abra.)
     *
     * @return void
     */
    public function test_el_agente_no_puede_usar_las_claves_internas(): void
    {
        $this->iniciar_agente();

        foreach (['lote' => 'op-prueba-000001', 'admin_id' => (int) $this->lucas->id] as $clave => $valor) {
            $respuesta = $this->enviar($this->cuerpo_de_envio([$clave => $valor]));
            $respuesta->assertStatus(422);
        }

        $this->assertCount(0, $this->pedidos_del_personal('/messages'));
    }
}
