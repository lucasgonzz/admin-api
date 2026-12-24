<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\LeadCuestionario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * La conversación de WhatsApp de un diagnóstico, vista desde el admin (misión diagnostico-whatsapp-auto, API-3; criterios CA16, CA22 y CA23 del PLAN §6
 * y contrato C1 del PLAN «MC-2»).
 *
 * `GET api/admin/cuestionarios/{id}/conversacion` devuelve los mensajes del número personal de Lucas con ese teléfono (mismo contrato de mensaje que el panel
 * de oportunidades), la ventana de 24 h, el primer contacto, los envíos por WhatsApp Web, la sugerencia vigente y el estado del worker. Sólo lo ve un admin
 * humano que figure en `cuestionario.conversacion_admin_ids` (por defecto el 1): cualquier otro humano o un agente recibe 404 como si la ruta no
 * existiera, un «Sólo Leads» 403 `solo_leads`, sin token 401. También se cancelan y reprograman desde acá los envíos por WhatsApp Web, y el listado
 * `GET api/admin/cuestionarios` suma las marcas de WhatsApp (con una cantidad fija de consultas).
 *
 * 🔴 Hoy están EN ROJO: las rutas `cuestionarios/{id}/conversacion*`, `cuestionarios/{id}/envios-web/*`, las tablas `whatsapp_web_envios` y
 * `diagnostico_sugerencias` y el middleware `admin.conversacion_personal` no existen.
 */
class ConversacionDelDiagnosticoTest extends BaseDeDiagnosticoWhatsapp
{
    /** Claves de un mensaje del contrato C1. */
    const CLAVES_DE_MENSAJE = ['id', 'canal', 'direccion', 'autor', 'autor_nombre', 'origen', 'tipo', 'texto', 'transcripcion', 'media', 'enviado_at', 'estado'];

    /** Claves de un envío del contrato C1. */
    const CLAVES_DE_ENVIO = ['id', 'origen', 'estado', 'burbujas', 'programado_para', 'vence_at', 'enviado_at', 'burbujas_enviadas', 'ecos_recibidos', 'detalle', 'cancelable', 'reprogramable', 'reenviable'];

    /** Claves de una sugerencia del contrato C1. */
    const CLAVES_DE_SUGERENCIA = ['id', 'estado', 'origen', 'burbujas', 'razonamiento', 'advertencias', 'responde_a_mensaje_id', 'creada_at', 'error'];

    /** @var LeadCuestionario Diagnóstico de José (teléfono `TEL_CLIENTE`). */
    private $cuestionario;

    /**
     * Un diagnóstico de José y su chat con el número personal: un entrante, dos salientes (el eco de la app y uno por la API), un audio entrante
     * transcripto y un mensaje de OTRO chat que no tiene que aparecer.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cuestionario = $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE]);

        $this->sembrar_mensaje(['direccion' => 'in', 'origen' => 'cloud_api', 'cuerpo' => 'Hola, vi el formulario', 'contact_name' => 'José Agustín Sánchez', 'sent_at' => $this->a_las('2026-12-12 09:00:00')]);
        $this->sembrar_mensaje(['direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola José! Cómo estás', 'estado' => 'enviado', 'sent_at' => $this->a_las('2026-12-12 09:05:00')]);
        $this->sembrar_mensaje(['direccion' => 'out', 'origen' => 'cloud_api', 'cuerpo' => 'Habla Lucas de ComercioCity', 'estado' => 'entregado', 'sent_at' => $this->a_las('2026-12-12 09:06:00')]);
        $this->sembrar_mensaje([
            'direccion'      => 'in',
            'origen'         => 'cloud_api',
            'tipo'           => 'audio',
            'cuerpo'         => 'quiero ver el stock',
            'media_id'       => 'MEDIA-AUD-1',
            'media_mime'     => 'audio/ogg',
            'media_filename' => 'audio.ogg',
            'sent_at'        => $this->a_las('2026-12-12 09:30:00'),
        ]);
        $this->sembrar_mensaje(['chat_telefono' => '+5493417770000', 'direccion' => 'in', 'cuerpo' => 'ESTE-ES-DE-OTRO-CHAT', 'sent_at' => $this->a_las('2026-12-12 09:10:00')]);
    }

    /**
     * GET de la conversación del cuestionario de José, como Lucas por default.
     *
     * @param array<string, mixed>                $query Query string (`limite`, `antes_de`).
     * @param \App\Models\Admin|null|false        $admin Admin que pide (false = Lucas, null = sin autenticar).
     * @param int|null                            $id    Id del cuestionario (null = el de José).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function leer(array $query = [], $admin = false, ?int $id = null)
    {
        return $this->pedir_como_admin($admin === false ? $this->lucas : $admin, 'GET', $this->ruta_conversacion($id !== null ? $id : (int) $this->cuestionario->id), $query);
    }

    /**
     * Lee la conversación del cuestionario de José como Lucas, exige un 200 y devuelve el cuerpo ya decodificado.
     *
     * @return array<string, mixed>
     */
    private function leer_ok(): array
    {
        $respuesta = $this->leer();
        $respuesta->assertStatus(200);

        return (array) $respuesta->json();
    }

    /**
     * Esperado de CA16: Lucas lee la conversación y recibe el contrato C1 completo: el cuestionario, el teléfono, los mensajes de ESE chat en
     * orden (con el mismo contrato de mensaje del panel de oportunidades), la ventana, el primer contacto, los envíos web, la sugerencia y el worker.
     *
     * @return void
     */
    public function test_mensajes_y_contrato(): void
    {
        $respuesta = $this->leer();

        $respuesta->assertStatus(200);
        $json = $respuesta->json();
        foreach (['cuestionario', 'telefono', 'mensajes', 'hay_mas', 'antes_de', 'ventana', 'primer_contacto', 'envios_web', 'sugerencia', 'worker'] as $clave) {
            $this->assertArrayHasKey($clave, $json, 'Falta «' . $clave . '» en la respuesta.');
        }

        $this->assertSame((int) $this->cuestionario->id, (int) $json['cuestionario']['id']);
        $this->assertSame((string) $this->cuestionario->uuid, $json['cuestionario']['uuid']);
        $this->assertSame('calificado', $json['cuestionario']['resultado']);
        $this->assertSame('José Agustín Sánchez', $json['cuestionario']['contacto']['nombre']);
        $this->assertArrayHasKey('lead_id', $json['cuestionario']);
        $this->assertSame(self::TEL_CLIENTE, $json['telefono']);

        /* Los cuatro mensajes del chat de José, del más viejo al más nuevo, sin el del otro chat. */
        $mensajes = $json['mensajes'];
        $this->assertCount(4, $mensajes);
        $this->assertFalse($json['hay_mas']);
        $this->assertNull($json['antes_de']);
        $this->assertSame(['Hola, vi el formulario', 'Hola José! Cómo estás', 'Habla Lucas de ComercioCity', 'quiero ver el stock'], array_column($mensajes, 'texto'));
        foreach ($mensajes as $mensaje) {
            $this->assertEqualsCanonicalizing(self::CLAVES_DE_MENSAJE, array_keys($mensaje));
            $this->assertSame('personal', $mensaje['canal']);
            $this->assertMatchesRegularExpression('/^personal:\d+$/', $mensaje['id']);
        }

        $entrante = $mensajes[0];
        $this->assertSame('in', $entrante['direccion']);
        $this->assertSame('contacto', $entrante['autor']);
        $this->assertSame('cloud_api', $entrante['origen']);
        $this->assertSame('text', $entrante['tipo']);
        $this->assertFalse($entrante['transcripcion']);
        $this->assertNull($entrante['media']);

        $eco = $mensajes[1];
        $this->assertSame('out', $eco['direccion']);
        $this->assertSame('lucas', $eco['autor']);
        $this->assertSame('business_app', $eco['origen']);

        $audio = $mensajes[3];
        $this->assertSame('audio', $audio['tipo']);
        $this->assertTrue($audio['transcripcion'], 'Un audio con texto es una transcripción.');
        $this->assertSame('audio/ogg', $audio['media']['mime']);
        $id_audio = (int) substr($audio['id'], strlen('personal:'));
        $this->assertStringContainsString('conversation-personal-media/' . $id_audio . '/file', $audio['media']['url']);
        $this->assertStringContainsString('signature=', $audio['media']['url'], 'La media va por una URL firmada.');

        /* Ventana: el último entrante fue a las 09:30, la ventana vence a las 09:30 del día siguiente. */
        $this->assertTrue($json['ventana']['abierta']);
        $this->assertTrue(Carbon::parse($json['ventana']['vence_at'])->equalTo($this->a_las('2026-12-13 09:30:00')));

        $this->assertNull($json['primer_contacto']);
        $this->assertSame([], $json['envios_web']);
        $this->assertNull($json['sugerencia']);
        $this->assertFalse($json['worker']['activo']);
    }

    /**
     * Esperado de CA16: con la ventana cerrada (el único entrante tiene más de 24 h) `ventana.abierta` es falso y no hay vencimiento.
     *
     * @return void
     */
    public function test_ventana_cerrada(): void
    {
        $telefono     = '+5493415553333';
        $cuestionario = $this->crear_cuestionario(['telefono' => $telefono]);
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'in', 'cuerpo' => 'Hola, hace rato', 'sent_at' => Carbon::now()->subHours(30)]);

        $respuesta = $this->leer([], false, (int) $cuestionario->id);

        $respuesta->assertStatus(200);
        $this->assertFalse($respuesta->json('ventana.abierta'));
        $this->assertNull($respuesta->json('ventana.vence_at'));
        $this->assertCount(1, $respuesta->json('mensajes'));
    }

    /**
     * Esperado de CA16: el teléfono del diagnóstico encuentra el chat aunque el número personal lo tenga guardado como `54` sin 9 o sin el país.
     *
     * @return void
     */
    public function test_encuentra_el_chat_con_el_telefono_en_otro_formato(): void
    {
        $telefono     = '+5493415554444';
        $cuestionario = $this->crear_cuestionario(['telefono' => $telefono]);
        $this->sembrar_mensaje(['chat_telefono' => '+543415554444', 'direccion' => 'in', 'cuerpo' => 'Guardado como 54 sin nueve', 'sent_at' => Carbon::now()->subMinutes(20)]);

        $respuesta = $this->leer([], false, (int) $cuestionario->id);

        $respuesta->assertStatus(200);
        $this->assertSame(['Guardado como 54 sin nueve'], array_column($respuesta->json('mensajes'), 'texto'));
    }

    /**
     * Esperado de CA16 / C1: un cuestionario que no existe es 404 `cuestionario_inexistente`; un cursor roto es 422 `cursor_invalido`.
     *
     * @return void
     */
    public function test_errores_comunes_de_la_lectura(): void
    {
        $inexistente = $this->leer([], false, 987654321);
        $inexistente->assertStatus(404);
        $this->assertSame('cuestionario_inexistente', $inexistente->json('code'));

        $roto = $this->leer(['antes_de' => '%%no-es-un-cursor%%']);
        $roto->assertStatus(422);
        $this->assertSame('cursor_invalido', $roto->json('code'));
    }

    /**
     * Esperado de CA16: `antes_de` pagina hacia atrás sin repetir mensajes: con 7 mensajes y `limite=3`, tres páginas (3, 3, 1) con los más nuevos primero y
     * `hay_mas` falso al final.
     *
     * @return void
     */
    public function test_paginacion(): void
    {
        $telefono     = '+5493415555555';
        $cuestionario = $this->crear_cuestionario(['telefono' => $telefono]);
        for ($i = 1; $i <= 7; $i++) {
            $this->sembrar_mensaje([
                'chat_telefono' => $telefono,
                'direccion'     => $i % 2 === 0 ? 'out' : 'in',
                'origen'        => $i % 2 === 0 ? 'business_app' : 'cloud_api',
                'cuerpo'        => 'Mensaje ' . $i,
                'sent_at'       => $this->a_las('2026-12-12 08:0' . $i . ':00'),
            ]);
        }

        $primera = $this->leer(['limite' => 3], false, (int) $cuestionario->id);
        $primera->assertStatus(200);
        $this->assertSame(['Mensaje 5', 'Mensaje 6', 'Mensaje 7'], array_column($primera->json('mensajes'), 'texto'));
        $this->assertTrue($primera->json('hay_mas'));
        $this->assertNotEmpty($primera->json('antes_de'));

        $segunda = $this->leer(['limite' => 3, 'antes_de' => $primera->json('antes_de')], false, (int) $cuestionario->id);
        $this->assertSame(['Mensaje 2', 'Mensaje 3', 'Mensaje 4'], array_column($segunda->json('mensajes'), 'texto'));
        $this->assertTrue($segunda->json('hay_mas'));

        $tercera = $this->leer(['limite' => 3, 'antes_de' => $segunda->json('antes_de')], false, (int) $cuestionario->id);
        $this->assertSame(['Mensaje 1'], array_column($tercera->json('mensajes'), 'texto'));
        $this->assertFalse($tercera->json('hay_mas'));
        $this->assertNull($tercera->json('antes_de'));
    }

    /**
     * Esperado de CA16: Lucas ve la conversación; otro humano y un agente reciben 404 «Not Found.»; un «Sólo Leads» recibe 403 con `solo_leads`; sin token
     * 401; y con `conversacion_admin_ids = [lucas, otro]` el otro humano también la ve.
     *
     * @return void
     */
    public function test_acceso_por_perfil(): void
    {
        $otro       = $this->crear_humano('Otro humano');
        $solo_leads = $this->crear_solo_leads();
        $this->iniciar_agente();

        $this->leer()->assertStatus(200);

        $this->leer([], null)->assertStatus(401);

        $ajeno = $this->leer([], $otro);
        $ajeno->assertStatus(404);
        $this->assertSame('Not Found.', $ajeno->json('message'));

        $agente = $this->pedir_como($this->token_agente, 'GET', $this->ruta_conversacion((int) $this->cuestionario->id));
        $agente->assertStatus(404);
        $this->assertSame('Not Found.', $agente->json('message'));

        $perfil = $this->leer([], $solo_leads);
        $perfil->assertStatus(403);
        $this->assertSame('solo_leads', $perfil->json('code'));

        config(['cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id, (int) $otro->id]]);
        $this->leer([], $otro)->assertStatus(200);
    }

    /**
     * Esperado de C1 / API-3: ninguna de las operaciones que escriben (enviar, audio, sugerencia, descartar, cancelar, reprogramar) deja pasar a un
     * humano que no está en la lista: 404, sin escribir nada y sin salir a la red.
     *
     * @return void
     */
    public function test_las_operaciones_de_escritura_tambien_son_404_para_otro_humano(): void
    {
        $otro = $this->crear_humano('Otro humano');
        $id   = (int) $this->cuestionario->id;
        $envio = $this->sembrar_envio(['lead_cuestionario_id' => $id]);
        $sugerencia = $this->sembrar_sugerencia(['lead_cuestionario_id' => $id]);
        $this->abrir_ventana();

        $antes_mensajes = DB::table('whatsapp_personal_messages')->count();
        $antes_envios   = DB::table('whatsapp_web_envios')->count();
        $pedidos_antes  = $this->pedidos_http();

        $pedidos = [
            ['POST', $this->ruta_conversacion($id, '/enviar'), ['burbujas' => ['hola'], 'op' => 'op-ajena-00001']],
            ['POST', $this->ruta_conversacion($id, '/sugerencia'), []],
            ['POST', $this->ruta_conversacion($id, '/sugerencia/' . $sugerencia . '/descartar'), []],
            ['POST', '/api/admin/cuestionarios/' . $id . '/envios-web/' . $envio . '/cancelar', []],
            ['POST', '/api/admin/cuestionarios/' . $id . '/envios-web/' . $envio . '/reprogramar', []],
        ];
        foreach ($pedidos as $pedido) {
            $respuesta = $this->pedir_como_admin($otro, $pedido[0], $pedido[1], $pedido[2]);
            $respuesta->assertStatus(404);
            $this->assertSame('Not Found.', $respuesta->json('message'), $pedido[1]);
        }

        $this->assertSame($antes_mensajes, DB::table('whatsapp_personal_messages')->count());
        $this->assertSame($antes_envios, DB::table('whatsapp_web_envios')->count());
        $this->assertSame('programado', DB::table('whatsapp_web_envios')->where('id', $envio)->value('estado'));
        $this->assertSame('lista', DB::table('diagnostico_sugerencias')->where('id', $sugerencia)->value('estado'));
        $this->assertSame($pedidos_antes, $this->pedidos_http(), 'No salió nada a la red.');
    }

    /**
     * Esperado de C1 / API-3: las ocho rutas humanas existen con la forma del contrato, pasan por `auth:sanctum`, `admin.solo_leads` y
     * `admin.conversacion_personal`, y el alias del middleware apunta a `SoloAdminsDelPersonal`. Ninguna URI nueva contiene `whatsapp-personal`.
     *
     * @return void
     */
    public function test_las_rutas_y_su_proteccion(): void
    {
        $esperadas = [
            'GET api/admin/cuestionarios/{id}/conversacion',
            'POST api/admin/cuestionarios/{id}/conversacion/enviar',
            'POST api/admin/cuestionarios/{id}/conversacion/audio',
            'POST api/admin/cuestionarios/{id}/conversacion/sugerencia',
            'POST api/admin/cuestionarios/{id}/conversacion/sugerencia/{sid}/descartar',
            'POST api/admin/cuestionarios/{id}/envios-web/{eid}/cancelar',
            'POST api/admin/cuestionarios/{id}/envios-web/{eid}/reprogramar',
        ];

        $encontradas = [];
        foreach (Route::getRoutes() as $ruta) {
            $uri = $ruta->uri();
            if (strpos($uri, 'cuestionarios/{id}/conversacion') === false && strpos($uri, 'cuestionarios/{id}/envios-web') === false) {
                continue;
            }

            $encontradas[] = implode('|', array_diff($ruta->methods(), ['HEAD'])) . ' ' . $uri;
            $middlewares   = $ruta->gatherMiddleware();
            foreach (['auth:sanctum', 'admin.solo_leads', 'admin.conversacion_personal'] as $requerido) {
                $this->assertContains($requerido, $middlewares, $uri . ' tiene que pasar por ' . $requerido);
            }
            $this->assertStringNotContainsString('whatsapp-personal', $uri);
        }

        sort($encontradas);
        $ordenadas = $esperadas;
        sort($ordenadas);
        $this->assertSame($ordenadas, $encontradas);

        $alias = $this->app->make(\Illuminate\Routing\Router::class)->getMiddleware();
        $this->assertArrayHasKey('admin.conversacion_personal', $alias);
        $this->assertSame('App\\Http\\Middleware\\SoloAdminsDelPersonal', ltrim((string) $alias['admin.conversacion_personal'], '\\'));
    }

    /**
     * Esperado de CA16 / C1: el primer contacto trae el objeto `Envio` completo (con `cancelable` / `reprogramable` según su estado) y `envios_web` sólo
     * los de origen `admin`, los últimos 20, el más nuevo al final.
     *
     * @return void
     */
    public function test_primer_contacto_y_envios_web(): void
    {
        $id = (int) $this->cuestionario->id;

        $this->sembrar_envio([
            'origen'               => 'primer_contacto',
            'lead_cuestionario_id' => $id,
            'estado'               => 'programado',
            'programado_para'      => $this->a_las('2026-12-12 10:10:00'),
            'vence_at'             => $this->a_las('2026-12-12 16:10:00'),
            'burbujas'             => ['Hola José! Cómo estás', 'Habla Lucas de ComercioCity', 'Te escribo por el formulario que completaste recién', 'Qué no te está funcionando?'],
        ]);
        for ($i = 1; $i <= 22; $i++) {
            $this->sembrar_envio([
                'origen'               => 'admin',
                'lead_cuestionario_id' => $id,
                'estado'               => 'enviado',
                'burbujas'             => ['Manual ' . $i],
                'burbujas_enviadas'    => 1,
                'created_at'           => $this->a_las('2026-12-11 08:00:00')->addMinutes($i),
            ]);
        }

        $respuesta = $this->leer();
        $respuesta->assertStatus(200);

        $primer = $respuesta->json('primer_contacto');
        $this->assertEqualsCanonicalizing(self::CLAVES_DE_ENVIO, array_keys($primer));
        $this->assertSame('primer_contacto', $primer['origen']);
        $this->assertSame('programado', $primer['estado']);
        $this->assertCount(4, $primer['burbujas']);
        $this->assertTrue(Carbon::parse($primer['programado_para'])->equalTo($this->a_las('2026-12-12 10:10:00')));
        $this->assertTrue(Carbon::parse($primer['vence_at'])->equalTo($this->a_las('2026-12-12 16:10:00')));
        $this->assertNull($primer['enviado_at']);
        $this->assertSame(0, $primer['burbujas_enviadas']);
        $this->assertSame(0, $primer['ecos_recibidos']);
        $this->assertTrue($primer['cancelable']);
        $this->assertFalse($primer['reprogramable']);

        $web = $respuesta->json('envios_web');
        $this->assertCount(20, $web, 'Los últimos 20 envíos manuales.');
        $this->assertSame('Manual 3', $web[0]['burbujas'][0], 'Los dos más viejos quedaron afuera.');
        $this->assertSame('Manual 22', $web[19]['burbujas'][0], 'El más nuevo va al final.');
        foreach ($web as $envio) {
            $this->assertSame('admin', $envio['origen']);
            $this->assertFalse($envio['cancelable']);
        }
    }

    /**
     * Esperado de C1: `cancelable` es verdadero sólo en `programado` y `reprogramable` sólo en `vencido` y `fallo`.
     *
     * @return void
     */
    public function test_cancelable_y_reprogramable_segun_el_estado(): void
    {
        $id = (int) $this->cuestionario->id;
        $esperado = [
            'programado'        => [true, false],
            'reclamado'         => [false, false],
            'enviado'           => [false, false],
            'vencido'           => [false, true],
            'fallo'             => [false, true],
            'incierto'          => [false, false],
            'cancelado'         => [false, false],
            'no_tiene_whatsapp' => [false, false],
        ];

        foreach ($esperado as $estado => $flags) {
            DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $id)->delete();
            $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $id, 'estado' => $estado]);

            $primer = $this->leer_ok()['primer_contacto'];
            $this->assertSame($estado, $primer['estado']);
            $this->assertSame($flags[0], $primer['cancelable'], 'cancelable de «' . $estado . '».');
            $this->assertSame($flags[1], $primer['reprogramable'], 'reprogramable de «' . $estado . '».');
        }
    }

    /**
     * Esperado de CA16 / PLAN §2 (conciliación de sólo lectura): `ecos_recibidos` de un envío `enviado` cuenta las burbujas que tienen un mensaje
     * saliente de cuerpo idéntico (sin espacios de más) en el chat, de hasta 10 minutos antes del envío en adelante. No escribe nada.
     *
     * @return void
     */
    public function test_ecos_recibidos_de_un_envio_enviado(): void
    {
        $telefono     = '+5493415552222';
        $cuestionario = $this->crear_cuestionario(['telefono' => $telefono]);
        $this->sembrar_envio([
            'origen'               => 'primer_contacto',
            'lead_cuestionario_id' => $cuestionario->id,
            'chat_telefono'        => $telefono,
            'estado'               => 'enviado',
            'burbujas'             => ['Hola José! Cómo estás', 'Habla Lucas de ComercioCity', 'Te escribo por el formulario'],
            'burbujas_enviadas'    => 3,
            'enviado_at'           => $this->a_las('2026-12-12 09:20:00'),
        ]);

        /* Mismo texto, un espacio de más: cuenta. */
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola José! Cómo estás ', 'sent_at' => $this->a_las('2026-12-12 09:21:00')]);
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Habla Lucas de ComercioCity', 'sent_at' => $this->a_las('2026-12-12 09:21:30')]);
        /* El mismo texto de la primera burbuja de mucho antes: no suma una segunda vez ni cuenta. */
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola José! Cómo estás', 'sent_at' => $this->a_las('2026-12-12 08:00:00')]);
        /* Un entrante con el texto de la tercera burbuja: no es un eco. */
        $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'in', 'origen' => 'cloud_api', 'cuerpo' => 'Te escribo por el formulario', 'sent_at' => $this->a_las('2026-12-12 09:22:00')]);

        $antes = DB::table('whatsapp_personal_messages')->count();
        $respuesta = $this->leer([], false, (int) $cuestionario->id);

        $respuesta->assertStatus(200);
        $this->assertSame(2, $respuesta->json('primer_contacto.ecos_recibidos'));
        $this->assertSame(3, $respuesta->json('primer_contacto.burbujas_enviadas'));
        $this->assertSame($antes, DB::table('whatsapp_personal_messages')->count(), 'La conciliación es de sólo lectura.');
    }

    /**
     * Esperado de C1: la sugerencia vigente es la última que esté `lista` o `fallida` (una descartada o ya enviada no se muestra) y trae el contrato
     * completo, con sus advertencias.
     *
     * @return void
     */
    public function test_sugerencia_vigente(): void
    {
        $id = (int) $this->cuestionario->id;

        $primera = $this->sembrar_sugerencia([
            'lead_cuestionario_id' => $id,
            'estado'               => 'lista',
            'origen'               => 'manual',
            'burbujas'             => ['Buenísimo José, eso lo tenemos muy trabajado', 'Lo del cash flow lo vemos en la reunión'],
            'razonamiento'         => 'Pidió control de stock y cash flow.',
            'advertencias'         => [['codigo' => 'precio_fuera_de_lista', 'texto' => 'Menciona un precio que no es USD 400.']],
        ]);
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $id, 'estado' => 'descartada']);

        $sugerencia = $this->leer_ok()['sugerencia'];
        $this->assertEqualsCanonicalizing(self::CLAVES_DE_SUGERENCIA, array_keys($sugerencia));
        $this->assertSame($primera, (int) $sugerencia['id'], 'Una descartada posterior no tapa a la lista.');
        $this->assertSame('lista', $sugerencia['estado']);
        $this->assertSame('manual', $sugerencia['origen']);
        $this->assertSame(['Buenísimo José, eso lo tenemos muy trabajado', 'Lo del cash flow lo vemos en la reunión'], $sugerencia['burbujas']);
        $this->assertSame('Pidió control de stock y cash flow.', $sugerencia['razonamiento']);
        $this->assertSame([['codigo' => 'precio_fuera_de_lista', 'texto' => 'Menciona un precio que no es USD 400.']], $sugerencia['advertencias']);
        $this->assertNull($sugerencia['responde_a_mensaje_id']);
        $this->assertNull($sugerencia['error']);
        $this->assertNotEmpty($sugerencia['creada_at']);

        $fallida = $this->sembrar_sugerencia(['lead_cuestionario_id' => $id, 'estado' => 'fallida', 'burbujas' => null, 'error' => 'DeepSeek no respondió']);
        $vigente = $this->leer_ok()['sugerencia'];
        $this->assertSame($fallida, (int) $vigente['id'], 'La última lista o fallida es la vigente.');
        $this->assertSame('fallida', $vigente['estado']);
        $this->assertSame('DeepSeek no respondió', $vigente['error']);
    }

    /**
     * Esperado de CA22 (cancelar): un `programado` pasa a `cancelado` con quién y cuándo; uno `reclamado` (o ya enviado) es 409 `no_cancelable` y no
     * cambia; un envío inexistente, o de otro diagnóstico, es 404 `envio_inexistente`.
     *
     * @return void
     */
    public function test_cancelar(): void
    {
        $id        = (int) $this->cuestionario->id;
        $ruta      = function (int $cuestionario, int $envio) {
            return '/api/admin/cuestionarios/' . $cuestionario . '/envios-web/' . $envio . '/cancelar';
        };
        $programado = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $id]);

        $respuesta = $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, $programado));
        $respuesta->assertStatus(200);
        $this->assertEqualsCanonicalizing(self::CLAVES_DE_ENVIO, array_keys($respuesta->json('envio')));
        $this->assertSame('cancelado', $respuesta->json('envio.estado'));
        $fila = DB::table('whatsapp_web_envios')->where('id', $programado)->first();
        $this->assertSame('cancelado', $fila->estado);
        $this->assertSame((int) $this->lucas->id, (int) $fila->cancelado_por_admin_id);
        $this->assertNotNull($fila->cancelado_at);

        foreach (['reclamado', 'enviado'] as $estado) {
            $envio = $this->sembrar_envio(['lead_cuestionario_id' => $id, 'estado' => $estado]);
            $no    = $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, $envio));
            $no->assertStatus(409);
            $this->assertSame('no_cancelable', $no->json('code'));
            $this->assertSame($estado, DB::table('whatsapp_web_envios')->where('id', $envio)->value('estado'));
        }

        $inexistente = $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, 987654321));
        $inexistente->assertStatus(404);
        $this->assertSame('envio_inexistente', $inexistente->json('code'));

        /* Un envío de otro diagnóstico (otro teléfono) no se puede cancelar desde éste. */
        $otro_cuestionario = $this->crear_cuestionario(['telefono' => '+5493415556666']);
        $ajeno = $this->sembrar_envio(['lead_cuestionario_id' => $otro_cuestionario->id, 'chat_telefono' => '+5493415556666']);
        $this->pedir_como_admin($this->lucas, 'POST', $ruta($id, $ajeno))->assertStatus(404);
        $this->assertSame('programado', DB::table('whatsapp_web_envios')->where('id', $ajeno)->value('estado'));
    }

    /**
     * Esperado de CA22 (reprogramar): un `vencido` (o `fallo`) vuelve a `programado` para 1 minuto después con 6 horas de vigencia; uno `programado` o
     * `incierto` es 409 `no_reprogramable`; si en el medio Lucas le escribió, es 409 `ya_contactado` y el primer contacto queda `omitido_ya_contactado`.
     *
     * @return void
     */
    public function test_reprogramar(): void
    {
        $id   = (int) $this->cuestionario->id;
        $ruta = function (int $envio) use ($id) {
            return '/api/admin/cuestionarios/' . $id . '/envios-web/' . $envio . '/reprogramar';
        };

        foreach (['vencido', 'fallo'] as $estado) {
            $envio = $this->sembrar_envio([
                'origen'               => 'admin',
                'lead_cuestionario_id' => $id,
                'estado'               => $estado,
                'programado_para'      => Carbon::now()->subHours(7),
                'vence_at'             => Carbon::now()->subHour(),
            ]);

            $respuesta = $this->pedir_como_admin($this->lucas, 'POST', $ruta($envio));
            $respuesta->assertStatus(200);
            $this->assertSame('programado', $respuesta->json('envio.estado'), $estado);

            $fila = DB::table('whatsapp_web_envios')->where('id', $envio)->first();
            $this->assertSame('programado', $fila->estado);
            $this->assertEqualsWithDelta(0, $this->minutos_entre(Carbon::now(), $this->momento_de($fila->programado_para)), 0.5, 'Sale en el momento.');
            $this->assertEqualsWithDelta(360, $this->minutos_entre(Carbon::now(), $this->momento_de($fila->vence_at)), 2, 'Vigente por 6 horas más.');
        }

        foreach (['programado', 'incierto'] as $estado) {
            $envio = $this->sembrar_envio(['lead_cuestionario_id' => $id, 'estado' => $estado]);
            $no    = $this->pedir_como_admin($this->lucas, 'POST', $ruta($envio));
            $no->assertStatus(409);
            $this->assertSame('no_reprogramable', $no->json('code'));
        }

        /* Un primer contacto vencido, pero Lucas ya le escribió mientras tanto. */
        $primer = $this->sembrar_envio([
            'origen'               => 'primer_contacto',
            'lead_cuestionario_id' => $id,
            'estado'               => 'vencido',
            'programado_para'      => Carbon::now()->subHours(7),
            'vence_at'             => Carbon::now()->subHour(),
        ]);
        $this->sembrar_mensaje(['direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Ya le escribí a mano', 'sent_at' => Carbon::now()->subMinutes(5)]);

        $contactado = $this->pedir_como_admin($this->lucas, 'POST', $ruta($primer));
        $contactado->assertStatus(409);
        $this->assertSame('ya_contactado', $contactado->json('code'));
        $this->assertSame('omitido_ya_contactado', DB::table('whatsapp_web_envios')->where('id', $primer)->value('estado'));
    }

    /**
     * Crea tres diagnósticos con sus marcas de WhatsApp para los tests del listado.
     *
     * A: primer contacto enviado, el lead respondió y hay una sugerencia lista. B: sin nada. C: primer contacto programado, sin respuesta.
     *
     * @param string $marca Texto único en el negocio, para aislar las filas con `?q=`.
     *
     * @return array{A: LeadCuestionario, B: LeadCuestionario, C: LeadCuestionario}
     */
    private function sembrar_marcas(string $marca): array
    {
        $filas = [];
        foreach (['A' => '+5493415557001', 'B' => '+5493415557002', 'C' => '+5493415557003'] as $letra => $telefono) {
            $filas[$letra] = $this->crear_cuestionario([
                'telefono'   => $telefono,
                'negocio'    => 'Negocio ' . $marca . ' ' . $letra,
                'created_at' => $this->a_las('2031-04-01 10:00:00')->addMinutes(ord($letra)),
            ]);
        }

        $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $filas['A']->id, 'chat_telefono' => '+5493415557001', 'estado' => 'enviado', 'enviado_at' => Carbon::now()->subHours(2)]);
        $this->sembrar_mensaje(['chat_telefono' => '+5493415557001', 'direccion' => 'in', 'origen' => 'cloud_api', 'cuerpo' => 'Hola, quisiera un control de stock', 'sent_at' => Carbon::now()->subHour()]);
        $this->sembrar_sugerencia(['lead_cuestionario_id' => $filas['A']->id, 'chat_telefono' => '+5493415557001', 'estado' => 'lista']);

        $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $filas['C']->id, 'chat_telefono' => '+5493415557003', 'estado' => 'programado']);

        return $filas;
    }

    /**
     * Esperado de CA23: para Lucas el listado trae `conversacion_habilitada = true` y por fila `whatsapp {primer_contacto, respondio, sugerencia_lista}`;
     * para otro humano o un agente, `false` y `whatsapp = null` (el listado sigue funcionando).
     *
     * @return void
     */
    public function test_marcas_del_listado(): void
    {
        $filas = $this->sembrar_marcas('MARCAS');
        $ruta  = '/api/admin/cuestionarios';

        $respuesta = $this->pedir_como_admin($this->lucas, 'GET', $ruta, ['q' => 'Negocio MARCAS', 'per_page' => 50]);
        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('conversacion_habilitada'));

        $por_id = [];
        foreach ($respuesta->json('cuestionarios') as $fila) {
            $por_id[(int) $fila['id']] = $fila;
        }
        $this->assertCount(3, $por_id);

        // Se comparan sólo las tres marcas originales: el bloque `whatsapp` creció (ultimo_mensaje_at, ultimo_mensaje_direccion, sin_ver) y tiene sus propios tests.
        $this->assertSame(['primer_contacto' => 'enviado', 'respondio' => true, 'sugerencia_lista' => true], \Illuminate\Support\Arr::only($por_id[(int) $filas['A']->id]['whatsapp'], ['primer_contacto', 'respondio', 'sugerencia_lista']));
        $this->assertSame(['primer_contacto' => null, 'respondio' => false, 'sugerencia_lista' => false], \Illuminate\Support\Arr::only($por_id[(int) $filas['B']->id]['whatsapp'], ['primer_contacto', 'respondio', 'sugerencia_lista']));
        $this->assertSame(['primer_contacto' => 'programado', 'respondio' => false, 'sugerencia_lista' => false], \Illuminate\Support\Arr::only($por_id[(int) $filas['C']->id]['whatsapp'], ['primer_contacto', 'respondio', 'sugerencia_lista']));

        $otro = $this->pedir_como_admin($this->crear_humano('Otro humano'), 'GET', $ruta, ['q' => 'Negocio MARCAS', 'per_page' => 50]);
        $otro->assertStatus(200);
        $this->assertFalse($otro->json('conversacion_habilitada'));
        $this->assertCount(3, $otro->json('cuestionarios'));
        foreach ($otro->json('cuestionarios') as $fila) {
            $this->assertArrayHasKey('whatsapp', $fila);
            $this->assertNull($fila['whatsapp']);
        }

        $this->iniciar_agente();
        $agente = $this->pedir_como($this->token_agente, 'GET', $ruta . '?' . http_build_query(['q' => 'Negocio MARCAS', 'per_page' => 50]));
        $agente->assertStatus(200);
        $this->assertFalse($agente->json('conversacion_habilitada'));
    }

    /**
     * Esperado de CA23: la cantidad de consultas del listado no crece con el tamaño de la página (la misma cuenta con 3 y con 12 filas).
     *
     * @return void
     */
    public function test_consultas_constantes(): void
    {
        $this->sembrar_marcas('CONSULTAS');
        $contar = function () {
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();
            $respuesta = $this->pedir_como_admin($this->lucas, 'GET', '/api/admin/cuestionarios', ['q' => 'Negocio CONSULTAS', 'per_page' => 50]);
            $cantidad  = count(DB::connection()->getQueryLog());
            DB::connection()->disableQueryLog();
            $respuesta->assertStatus(200);

            return [$cantidad, count($respuesta->json('cuestionarios'))];
        };

        /* Una primera pasada descarta las consultas de una sola vez (cachés y ajustes que se leen la primera vez). */
        $contar();
        list($pocas, $filas_pocas) = $contar();
        $this->assertSame(3, $filas_pocas, 'Precondición: tres filas.');

        for ($i = 1; $i <= 9; $i++) {
            $telefono     = '+54934155580' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $cuestionario = $this->crear_cuestionario(['telefono' => $telefono, 'negocio' => 'Negocio CONSULTAS X' . $i, 'created_at' => $this->a_las('2031-04-02 10:00:00')->addMinutes($i)]);
            $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $cuestionario->id, 'chat_telefono' => $telefono, 'estado' => 'enviado']);
            $this->sembrar_mensaje(['chat_telefono' => $telefono, 'direccion' => 'in', 'cuerpo' => 'Hola ' . $i, 'sent_at' => Carbon::now()->subMinutes($i)]);
            $this->sembrar_sugerencia(['lead_cuestionario_id' => $cuestionario->id, 'chat_telefono' => $telefono, 'estado' => 'lista']);
        }

        list($muchas, $filas_muchas) = $contar();
        $this->assertSame(12, $filas_muchas, 'Precondición: doce filas.');
        $this->assertSame($pocas, $muchas, 'La cantidad de consultas no puede crecer con las filas (' . $pocas . ' con 3 contra ' . $muchas . ' con 12).');
    }
}
