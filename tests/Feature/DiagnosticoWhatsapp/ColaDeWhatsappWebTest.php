<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\AdminSetting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * La cola de envíos por WhatsApp Web que consume el worker de lucas-pc (misión diagnostico-whatsapp-auto, API-2; criterios CA10 a CA15 del PLAN §6 y
 * contrato C2 del PLAN «MC-2»).
 *
 * El worker (un navegador propio vinculado al número personal) le pide al admin, con el token de un AGENTE, el próximo envío vencido
 * (`POST api/admin/whatsapp-web-envios/reclamar`), lo escribe como una persona y reporta el resultado (`POST .../{id}/resultado`); además manda un
 * latido (`POST .../latido`). Las tres rutas son sólo de agentes (un humano o un `solo_leads` reciben 404), nunca piden código de confirmación
 * (no son `terceros`) y la auditoría no guarda las burbujas (son chats privados).
 *
 * Los envíos se siembran directo en `whatsapp_web_envios` (tabla del PLAN §2) con `sembrar_envio()`; los errores tienen la forma
 * `{message, code}`.
 *
 * 🔴 Hoy están EN ROJO: la tabla `whatsapp_web_envios`, las rutas `whatsapp-web-envios/*` y el comando `whatsapp-web:mantener` no existen.
 */
class ColaDeWhatsappWebTest extends BaseDeDiagnosticoWhatsapp
{
    /**
     * Siembra un envío vencido y lo reclama como el worker. Devuelve el envío tal como lo recibe el worker.
     *
     * @param array<string, mixed> $campos Columnas del envío sembrado (ver {@see sembrar_envio()}).
     *
     * @return array<string, mixed> El nodo `envio` de la respuesta del reclamo (con `id`, `lease_token`, `burbujas`…).
     */
    private function reclamar_uno(array $campos = []): array
    {
        $this->sembrar_envio($campos);

        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc', 'version' => '1.0.0']);
        $respuesta->assertStatus(200);
        $this->assertIsArray($respuesta->json('envio'), 'Precondición: el reclamo devolvió un envío.');

        return $respuesta->json('envio');
    }

    /**
     * Reporta el resultado de un envío como el worker.
     *
     * @param array<string, mixed> $envio Nodo `envio` del reclamo.
     * @param array<string, mixed> $datos Campos del reporte que pisan los de siempre (`lease_token`, `resultado`, `burbujas_enviadas`…).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function reportar(array $envio, array $datos)
    {
        return $this->como_worker('POST', 'whatsapp-web-envios/' . $envio['id'] . '/resultado', array_merge([
            'lease_token'       => $envio['lease_token'],
            'resultado'         => 'enviado',
            'burbujas_enviadas' => count($envio['burbujas']),
        ], $datos));
    }

    /**
     * La fila de un envío en la base.
     *
     * @param int $id Id del envío.
     *
     * @return object
     */
    private function fila(int $id)
    {
        return DB::table('whatsapp_web_envios')->where('id', $id)->first();
    }

    /**
     * CA10 — Un reclamo con un envío vencido devuelve 200 con el envío completo del contrato C2 y lo deja `reclamado` con su lease; un segundo
     * reclamo (aunque haya otro vencido) devuelve `{"envio": null}`: uno por vez en todo el sistema.
     *
     * @return void
     */
    public function test_reclamo_y_un_solo_reclamado(): void
    {
        $primero = $this->sembrar_envio(['programado_para' => Carbon::now()->subMinutes(10), 'contacto_nombre' => 'Marcela Pérez']);
        $segundo = $this->sembrar_envio(['programado_para' => Carbon::now()->subMinutes(5)]);

        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc', 'version' => '1.0.0']);

        $respuesta->assertStatus(200);
        $envio = $respuesta->json('envio');
        $this->assertSame($primero, (int) $envio['id'], 'Se reclama el programado más viejo.');
        $this->assertSame('admin', $envio['origen']);
        $this->assertSame(self::TEL_CLIENTE, $envio['telefono']);
        $this->assertSame(self::TEL_CLIENTE_WA, $envio['telefono_wa'], 'Sólo dígitos, como lo pide WhatsApp Web.');
        $this->assertSame('Marcela Pérez', $envio['contacto_nombre']);
        $this->assertSame(['Hola José! Cómo estás', 'Habla Lucas de ComercioCity'], $envio['burbujas']);
        $this->assertIsString($envio['uuid']);
        $this->assertSame(40, strlen((string) $envio['lease_token']), 'Token de lease de 40 caracteres.');
        $this->assertNotEmpty($envio['lease_vence_at']);
        $this->assertEqualsWithDelta(10, $this->minutos_entre(Carbon::now(), Carbon::parse($envio['lease_vence_at'])), 0.5, 'El lease dura 10 minutos.');

        $fila = $this->fila($primero);
        $this->assertSame('reclamado', $fila->estado);
        $this->assertSame('lucas-pc', $fila->worker);
        $this->assertSame(1, (int) $fila->intentos);
        $this->assertSame($envio['lease_token'], $fila->lease_token);
        $this->assertNotNull($fila->reclamado_at);
        $this->assertSame('programado', $this->fila($segundo)->estado, 'El otro sigue esperando.');

        $otra_vez = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $otra_vez->assertStatus(200);
        $this->assertArrayHasKey('envio', $otra_vez->json());
        $this->assertNull($otra_vez->json('envio'), 'Con uno reclamado y su lease vigente no se entrega otro.');
    }

    /**
     * CA10 — Sin envíos vencidos (uno futuro, uno ya pasado de su `vence_at`, uno ya enviado) el reclamo devuelve `{"envio": null}`; un
     * `worker` vacío o de más de 60 caracteres es 422 `worker_invalido`.
     *
     * @return void
     */
    public function test_reclamo_sin_envios_para_hoy_y_worker_invalido(): void
    {
        $this->sembrar_envio(['programado_para' => Carbon::now()->addMinutes(8)]);
        $this->sembrar_envio(['programado_para' => Carbon::now()->subHours(8), 'vence_at' => Carbon::now()->subHours(2)]);
        $this->sembrar_envio(['estado' => 'enviado', 'programado_para' => Carbon::now()->subHours(1)]);

        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $respuesta->assertStatus(200);
        $this->assertArrayHasKey('envio', $respuesta->json());
        $this->assertNull($respuesta->json('envio'));

        foreach (['', str_repeat('x', 61)] as $worker) {
            $malo = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => $worker]);
            $malo->assertStatus(422);
            $this->assertSame('worker_invalido', $malo->json('code'));
        }
    }

    /**
     * CA10 — Las tres rutas del worker: sin token 401; un humano (también uno «Sólo Leads») recibe 404 «Not Found.» y no se entera de que existen;
     * un agente pasa.
     *
     * @return void
     */
    public function test_acceso_401_404(): void
    {
        $id = $this->sembrar_envio();
        $humano = $this->crear_humano('Otro humano');
        $solo_leads = $this->crear_solo_leads();

        $rutas = [
            ['POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']],
            ['POST', 'whatsapp-web-envios/' . $id . '/resultado', ['lease_token' => 'x', 'resultado' => 'enviado', 'burbujas_enviadas' => 2]],
            ['POST', 'whatsapp-web-envios/latido', ['worker' => 'lucas-pc', 'vinculado' => true]],
        ];

        foreach ($rutas as $ruta) {
            list($metodo, $uri, $datos) = $ruta;

            $this->pedir_como(null, $metodo, '/api/admin/' . $uri, $datos)->assertStatus(401);

            foreach ([$humano, $solo_leads] as $admin) {
                $respuesta = $this->pedir_como($this->token_de($admin), $metodo, '/api/admin/' . $uri, $datos);
                $respuesta->assertStatus(404);
                $this->assertSame('Not Found.', $respuesta->json('message'), $uri);
            }
        }

        $this->assertSame('programado', $this->fila($id)->estado, 'Nada de lo anterior tocó el envío.');
    }

    /**
     * CA10 — Ninguna de las tres rutas pide código de confirmación (no son `terceros`): quedan como `escritura` en la auditoría y en el
     * catálogo de operaciones del agente, y el agente nunca ve un 428.
     *
     * @return void
     */
    public function test_no_frena_con_428(): void
    {
        $envio = $this->reclamar_uno();

        $reportes = [
            $this->como_worker('POST', 'whatsapp-web-envios/latido', ['worker' => 'lucas-pc', 'vinculado' => true, 'version' => '1.0.0']),
            $this->reportar($envio, ['resultado' => 'enviado']),
            $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']),
        ];
        foreach ($reportes as $respuesta) {
            $this->assertNotSame(428, $respuesta->getStatusCode(), 'El worker no puede quedar frenado por un código de confirmación.');
            $respuesta->assertStatus(200);
        }

        $filas = $this->auditoria_de($this->agente)->filter(function ($fila) {
            return strpos((string) $fila->route_uri, 'whatsapp-web-envios') !== false;
        });
        $this->assertGreaterThanOrEqual(4, $filas->count(), 'Reclamo, latido, resultado y reclamo vacío quedan auditados.');
        foreach ($filas as $fila) {
            $this->assertSame('escritura', $fila->category, $fila->route_uri);
            $this->assertSame(0, (int) $fila->braked, $fila->route_uri);
        }

        $catalogo = $this->como_agente('GET', '/api/admin/agente/operaciones', ['buscar' => 'whatsapp-web-envios']);
        $catalogo->assertStatus(200);
        $rutas = [];
        foreach ((array) $catalogo->json('operaciones') as $operacion) {
            $rutas[$operacion['metodo'] . ' ' . $operacion['ruta']] = $operacion['categoria'];
        }
        foreach (['POST whatsapp-web-envios/reclamar', 'POST whatsapp-web-envios/latido'] as $clave) {
            $this->assertArrayHasKey($clave, $rutas, 'El catálogo del agente lista ' . $clave);
            $this->assertSame('escritura', $rutas[$clave], $clave);
        }
    }

    /**
     * CA10 — Las rutas existen con la forma del contrato C2 y pasan por `auth:sanctum`, `admin.solo_agente` (ANTES de `admin.solo_leads`) y
     * `admin.solo_leads`; ninguna URI contiene `whatsapp-personal` (el test de las siete rutas del personal sigue valiendo).
     *
     * @return void
     */
    public function test_las_rutas_son_de_agentes(): void
    {
        $esperadas = [
            'POST api/admin/whatsapp-web-envios/reclamar',
            'POST api/admin/whatsapp-web-envios/{id}/resultado',
            'POST api/admin/whatsapp-web-envios/latido',
        ];

        $encontradas = [];
        foreach (Route::getRoutes() as $ruta) {
            if (strpos($ruta->uri(), 'whatsapp-web-envios') === false) {
                continue;
            }
            $encontradas[] = implode('|', array_diff($ruta->methods(), ['HEAD'])) . ' ' . $ruta->uri();

            $middlewares = $ruta->gatherMiddleware();
            foreach (['auth:sanctum', 'admin.solo_agente', 'admin.solo_leads'] as $requerido) {
                $this->assertContains($requerido, $middlewares, $ruta->uri() . ' tiene que pasar por ' . $requerido);
            }
            $this->assertLessThan(
                array_search('admin.solo_leads', $middlewares, true),
                array_search('admin.solo_agente', $middlewares, true),
                'solo_agente va antes que solo_leads: un «Sólo Leads» recibe 404 y no el 403 que delata la ruta.'
            );
            $this->assertStringNotContainsString('whatsapp-personal', $ruta->uri());
            $this->assertStringNotContainsString('whatsapp_personal', $ruta->uri());
        }

        sort($encontradas);
        $esperadas_ordenadas = $esperadas;
        sort($esperadas_ordenadas);
        $this->assertSame($esperadas_ordenadas, $encontradas, 'Exactamente las tres rutas del contrato C2.');
    }

    /**
     * CA11 — Si entre la programación y el reclamo apareció un saliente del personal, el reclamo no entrega nada y el envío queda
     * `omitido_ya_contactado`; si apareció un entrante, `omitido_ya_escribio`; con un primer contacto bueno atrás, en el mismo pedido se prueba el
     * siguiente (hasta 5).
     *
     * @return void
     */
    public function test_reclamo_rechequea_contactado(): void
    {
        $cuestionario = $this->crear_cuestionario();
        $con_saliente = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $cuestionario->id, 'programado_para' => Carbon::now()->subMinutes(30)]);
        $this->sembrar_mensaje(['chat_telefono' => self::TEL_CLIENTE, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola, ya te escribí yo', 'sent_at' => Carbon::now()->subMinutes(20)]);

        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $respuesta->assertStatus(200);
        $this->assertNull($respuesta->json('envio'), 'Ya hay un saliente: no se entrega el guion.');
        $this->assertSame('omitido_ya_contactado', $this->fila($con_saliente)->estado);

        /* El lead escribió antes del reclamo (otro teléfono). */
        $otro_tel   = '+5493415550177';
        $otro       = $this->crear_cuestionario(['telefono' => $otro_tel]);
        $con_entrante = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $otro->id, 'chat_telefono' => $otro_tel, 'programado_para' => Carbon::now()->subMinutes(30)]);
        $this->sembrar_mensaje(['chat_telefono' => $otro_tel, 'direccion' => 'in', 'origen' => 'cloud_api', 'cuerpo' => 'Hola, me escribieron del formulario', 'sent_at' => Carbon::now()->subMinutes(5)]);

        $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc'])->assertStatus(200);
        $this->assertSame('omitido_ya_escribio', $this->fila($con_entrante)->estado);

        /* Uno omitido adelante y uno bueno atrás: el mismo pedido entrega el bueno. */
        $viejo_tel  = '+5493415550188';
        $bueno_tel  = '+5493415550199';
        $viejo      = $this->crear_cuestionario(['telefono' => $viejo_tel]);
        $bueno      = $this->crear_cuestionario(['telefono' => $bueno_tel]);
        $omitido_id = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $viejo->id, 'chat_telefono' => $viejo_tel, 'programado_para' => Carbon::now()->subMinutes(40)]);
        $bueno_id   = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $bueno->id, 'chat_telefono' => $bueno_tel, 'programado_para' => Carbon::now()->subMinutes(35)]);
        $this->sembrar_mensaje(['chat_telefono' => $viejo_tel, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola', 'sent_at' => Carbon::now()->subMinutes(10)]);

        $segundo = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $segundo->assertStatus(200);
        $this->assertSame($bueno_id, (int) $segundo->json('envio.id'), 'Se salta el omitido y se entrega el siguiente.');
        $this->assertSame('omitido_ya_contactado', $this->fila($omitido_id)->estado);
        $this->assertSame('reclamado', $this->fila($bueno_id)->estado);
    }

    /**
     * CA11 — Con el interruptor del primer contacto apagado no se reclama un `primer_contacto` (queda programado), pero sí un envío `admin` (lo
     * que Lucas mandó a mano desde el admin).
     *
     * @return void
     */
    public function test_interruptor_apagado_no_reclama_primer_contacto_pero_si_admin(): void
    {
        AdminSetting::set(self::KEY_PRIMER_CONTACTO, '0');
        AdminSetting::flush_memo();

        $cuestionario = $this->crear_cuestionario();
        $primer       = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $cuestionario->id, 'programado_para' => Carbon::now()->subMinutes(30)]);

        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $respuesta->assertStatus(200);
        $this->assertNull($respuesta->json('envio'), 'Apagado el interruptor no sale ningún primer contacto.');
        $this->assertSame('programado', $this->fila($primer)->estado, 'Queda esperando por si se vuelve a prender.');

        $manual = $this->sembrar_envio(['origen' => 'admin', 'programado_para' => Carbon::now()->subMinutes(1)]);
        $con_manual = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $this->assertSame($manual, (int) $con_manual->json('envio.id'), 'Lo que Lucas mandó a mano sale igual.');
    }

    /**
     * Lucas, 19/12/2026: lo que Lucas manda a mano sale antes que un primer contacto automático que ya estaba esperando en la cola.
     *
     * @return void
     */
    public function test_lo_manual_pasa_antes_que_el_primer_contacto_en_espera(): void
    {
        $cuestionario = $this->crear_cuestionario();
        $primer = $this->sembrar_envio(['origen' => 'primer_contacto', 'lead_cuestionario_id' => $cuestionario->id, 'programado_para' => Carbon::now()->subMinutes(30)]);
        $manual = $this->sembrar_envio(['origen' => 'admin', 'programado_para' => Carbon::now()->subMinutes(1)]);

        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $this->assertSame($manual, (int) $respuesta->json('envio.id'), 'El manual sale primero aunque el primer contacto esperaba desde antes.');
        $this->assertSame('programado', $this->fila($primer)->estado);
    }

    /**
     * CA12 — Resultado `enviado`: con el token correcto y todas las burbujas queda `enviado` con su hora; con un token ajeno es 409
     * `lease_invalido` y no cambia nada; repetir el mismo resultado devuelve 200 idéntico; otro resultado sobre uno final es 409 `ya_reportado`.
     *
     * @return void
     */
    public function test_resultado_enviado_token_y_repeticion(): void
    {
        $envio = $this->reclamar_uno();

        $ajeno = $this->reportar($envio, ['lease_token' => str_repeat('a', 40)]);
        $ajeno->assertStatus(409);
        $this->assertSame('lease_invalido', $ajeno->json('code'));
        $this->assertSame('reclamado', $this->fila((int) $envio['id'])->estado, 'Un token ajeno no cambia nada.');

        $bien = $this->reportar($envio, ['detalle' => 'Salió todo bien']);
        $bien->assertStatus(200);
        $this->assertSame((int) $envio['id'], (int) $bien->json('envio.id'));
        $this->assertSame('enviado', $bien->json('envio.estado'));

        $fila = $this->fila((int) $envio['id']);
        $this->assertSame('enviado', $fila->estado);
        $this->assertNotNull($fila->enviado_at);
        $this->assertSame(2, (int) $fila->burbujas_enviadas);
        $this->assertSame('Salió todo bien', $fila->resultado_detalle);

        $repetido = $this->reportar($envio, ['detalle' => 'Salió todo bien']);
        $repetido->assertStatus(200);
        $this->assertSame($bien->json(), $repetido->json(), 'Repetir el mismo reporte da la misma respuesta.');

        $otro = $this->reportar($envio, ['resultado' => 'incierto', 'burbujas_enviadas' => 1]);
        $otro->assertStatus(409);
        $this->assertSame('ya_reportado', $otro->json('code'));
        $this->assertSame('enviado', $this->fila((int) $envio['id'])->estado);
    }

    /**
     * CA12 — Los demás resultados: `no_tiene_whatsapp` es final; `incierto` es final y nunca se vuelve a reclamar; `fallo` con burbujas ya
     * escritas se guarda `incierto`; `enviado` con menos burbujas de las que son se guarda `incierto`.
     *
     * @return void
     */
    public function test_resultados_finales_e_inciertos(): void
    {
        /* No tiene WhatsApp: final. */
        $envio = $this->reclamar_uno();
        $this->reportar($envio, ['resultado' => 'no_tiene_whatsapp', 'burbujas_enviadas' => 0, 'detalle' => 'El número no tiene WhatsApp'])->assertStatus(200);
        $this->assertSame('no_tiene_whatsapp', $this->fila((int) $envio['id'])->estado);

        /* Incierto: final y no se reclama más. */
        $envio = $this->reclamar_uno();
        $this->reportar($envio, ['resultado' => 'incierto', 'burbujas_enviadas' => 1, 'detalle' => 'La segunda burbuja quedó con el reloj'])->assertStatus(200);
        $fila = $this->fila((int) $envio['id']);
        $this->assertSame('incierto', $fila->estado);
        $this->assertSame(1, (int) $fila->burbujas_enviadas);
        $vacio = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
        $this->assertNull($vacio->json('envio'), 'Un incierto no se reintenta: pudo haber salido.');

        /* Fallo con burbujas escritas: pudo haber salido algo, queda incierto. */
        $envio = $this->reclamar_uno();
        $this->reportar($envio, ['resultado' => 'fallo', 'burbujas_enviadas' => 1])->assertStatus(200);
        $this->assertSame('incierto', $this->fila((int) $envio['id'])->estado);

        /* «Enviado» con menos burbujas de las que son: se guarda incierto. */
        $envio = $this->reclamar_uno();
        $this->reportar($envio, ['resultado' => 'enviado', 'burbujas_enviadas' => 1])->assertStatus(200);
        $this->assertSame('incierto', $this->fila((int) $envio['id'])->estado);
    }

    /**
     * CA12 — `fallo` sin burbujas escritas vuelve a `programado` unos 5 minutos después mientras le queden intentos (menos de 3) y no falte
     * menos de un minuto para su vencimiento; al tercer intento queda `fallo` final.
     *
     * @return void
     */
    public function test_fallo_sin_burbujas_reintenta_hasta_tres_veces(): void
    {
        $id = $this->sembrar_envio(['programado_para' => Carbon::now()->subMinutes(1)]);

        for ($intento = 1; $intento <= 3; $intento++) {
            $reclamo = $this->como_worker('POST', 'whatsapp-web-envios/reclamar', ['worker' => 'lucas-pc']);
            $reclamo->assertStatus(200);
            $this->assertSame($id, (int) $reclamo->json('envio.id'), 'Intento ' . $intento . '.');
            $this->assertSame($intento, (int) $this->fila($id)->intentos);

            $this->reportar($reclamo->json('envio'), ['resultado' => 'fallo', 'burbujas_enviadas' => 0, 'detalle' => 'no_vinculado'])->assertStatus(200);

            $fila = $this->fila($id);
            if ($intento < 3) {
                $this->assertSame('programado', $fila->estado, 'Después del intento ' . $intento . ' vuelve a la cola.');
                $this->assertEqualsWithDelta(5, $this->minutos_entre(Carbon::now(), $this->momento_de($fila->programado_para)), 0.5, 'Se reintenta en 5 minutos.');
                $this->fijar_ahora(Carbon::now()->addMinutes(6)->format('Y-m-d H:i:s'));
            } else {
                $this->assertSame('fallo', $fila->estado, 'Al tercer intento es un fallo final.');
            }
        }
    }

    /**
     * CA12 — Un `fallo` cuando falta menos de un minuto para el vencimiento ya no se reprograma: queda `fallo`.
     *
     * @return void
     */
    public function test_fallo_sin_tiempo_para_reintentar_queda_final(): void
    {
        $envio = $this->reclamar_uno(['vence_at' => Carbon::now()->addSeconds(40)]);
        $this->reportar($envio, ['resultado' => 'fallo', 'burbujas_enviadas' => 0])->assertStatus(200);

        $this->assertSame('fallo', $this->fila((int) $envio['id'])->estado);
    }

    /**
     * CA12 — Validaciones del resultado: envío inexistente 404 `envio_inexistente`; resultado desconocido 422 `resultado_invalido`; cantidad de
     * burbujas negativa o mayor que las del envío 422 `burbujas_enviadas_invalido`.
     *
     * @return void
     */
    public function test_resultado_validaciones(): void
    {
        $envio = $this->reclamar_uno();

        $inexistente = $this->como_worker('POST', 'whatsapp-web-envios/999999999/resultado', ['lease_token' => $envio['lease_token'], 'resultado' => 'enviado', 'burbujas_enviadas' => 2]);
        $inexistente->assertStatus(404);
        $this->assertSame('envio_inexistente', $inexistente->json('code'));

        $desconocido = $this->reportar($envio, ['resultado' => 'quizas']);
        $desconocido->assertStatus(422);
        $this->assertSame('resultado_invalido', $desconocido->json('code'));

        foreach ([-1, 3, 99] as $cantidad) {
            $malo = $this->reportar($envio, ['burbujas_enviadas' => $cantidad]);
            $malo->assertStatus(422);
            $this->assertSame('burbujas_enviadas_invalido', $malo->json('code'), 'burbujas_enviadas = ' . $cantidad);
        }

        $this->assertSame('reclamado', $this->fila((int) $envio['id'])->estado, 'Ninguna validación fallida cambia el envío.');
    }

    /**
     * CA13 — `whatsapp-web:mantener`: un `programado` con `vence_at` pasado queda `vencido`; un `reclamado` con el lease vencido queda `incierto`
     * con detalle `lease_vencido`; lo que sigue vigente no se toca.
     *
     * @return void
     */
    public function test_mantener_vence_y_deja_inciertos(): void
    {
        $vencido  = $this->sembrar_envio(['programado_para' => Carbon::now()->subHours(8), 'vence_at' => Carbon::now()->subHours(2)]);
        $vigente  = $this->sembrar_envio(['programado_para' => Carbon::now()->addMinutes(10), 'vence_at' => Carbon::now()->addHours(6)]);
        $colgado  = $this->sembrar_envio(['estado' => 'reclamado', 'lease_token' => str_repeat('b', 40), 'lease_vence_at' => Carbon::now()->subMinutes(3), 'reclamado_at' => Carbon::now()->subMinutes(14), 'intentos' => 1]);
        $en_curso = $this->sembrar_envio(['estado' => 'reclamado', 'lease_token' => str_repeat('c', 40), 'lease_vence_at' => Carbon::now()->addMinutes(7), 'reclamado_at' => Carbon::now()->subMinutes(3), 'intentos' => 1]);

        $this->assertSame(0, Artisan::call('whatsapp-web:mantener'));

        $this->assertSame('vencido', $this->fila($vencido)->estado);
        $this->assertSame('programado', $this->fila($vigente)->estado);
        $this->assertSame('incierto', $this->fila($colgado)->estado);
        $this->assertSame('lease_vencido', $this->fila($colgado)->resultado_detalle);
        $this->assertSame('reclamado', $this->fila($en_curso)->estado, 'Un lease vigente no se toca.');
    }

    /**
     * CA13 — Si el worker reporta tarde (después de que el lease venció y el mantenimiento lo dejó `incierto`), un `enviado` con el token correcto
     * lo corrige a `enviado`; con un token incorrecto sigue siendo 409 `lease_invalido`.
     *
     * @return void
     */
    public function test_reporte_tardio_corrige_el_incierto(): void
    {
        $envio = $this->reclamar_uno();

        $this->fijar_ahora(Carbon::now()->addMinutes(11)->format('Y-m-d H:i:s'));
        Artisan::call('whatsapp-web:mantener');
        $fila = $this->fila((int) $envio['id']);
        $this->assertSame('incierto', $fila->estado);
        $this->assertSame('lease_vencido', $fila->resultado_detalle);

        $this->reportar($envio, ['lease_token' => str_repeat('z', 40)])->assertStatus(409);
        $this->assertSame('incierto', $this->fila((int) $envio['id'])->estado);

        $tardio = $this->reportar($envio, ['resultado' => 'enviado']);
        $tardio->assertStatus(200);
        $this->assertSame('enviado', $this->fila((int) $envio['id'])->estado, 'El reporte tardío con el token correcto gana.');
        $this->assertNotNull($this->fila((int) $envio['id'])->enviado_at);
    }

    /**
     * CA13 — El scheduler corre `whatsapp-web:mantener` cada minuto, en segundo plano y sin heredar el candado del cron (patrón del repo).
     *
     * @return void
     */
    public function test_el_scheduler_programa_mantener_cada_minuto(): void
    {
        $eventos = array_values(array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'whatsapp-web:mantener') !== false;
        }));

        $this->assertCount(1, $eventos, 'Un solo evento para whatsapp-web:mantener.');
        $this->assertSame('* * * * *', $eventos[0]->expression, 'Cada minuto.');
        $this->assertTrue($eventos[0]->runInBackground, 'En segundo plano.');
        $this->assertStringStartsWith('exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; ', $eventos[0]->command, 'Sin heredar el candado del cron.');
    }

    /**
     * CA14 — `POST latido` guarda el último latido (`{at, worker, vinculado, version, detalle}`) y contesta `{ok: true, pendientes}` con los envíos
     * programados que ya podían salir.
     *
     * @return void
     */
    public function test_latido_guarda_y_cuenta_pendientes(): void
    {
        $this->sembrar_envio(['programado_para' => Carbon::now()->subMinutes(3)]);
        $this->sembrar_envio(['programado_para' => Carbon::now()->subMinutes(1)]);
        $this->sembrar_envio(['programado_para' => Carbon::now()->addMinutes(9)]);
        $this->sembrar_envio(['estado' => 'enviado', 'programado_para' => Carbon::now()->subMinutes(30)]);

        $respuesta = $this->como_worker('POST', 'whatsapp-web-envios/latido', ['worker' => 'lucas-pc', 'vinculado' => true, 'version' => '1.0.0', 'detalle' => 'todo bien']);

        $respuesta->assertStatus(200);
        $this->assertTrue($respuesta->json('ok'));
        $this->assertSame(2, (int) $respuesta->json('pendientes'), 'Dos programados con la hora cumplida.');

        AdminSetting::flush_memo();
        $guardado = json_decode((string) AdminSetting::get(self::KEY_LATIDO, ''), true);
        $this->assertIsArray($guardado);
        $this->assertSame('lucas-pc', $guardado['worker']);
        $this->assertTrue($guardado['vinculado']);
        $this->assertSame('1.0.0', $guardado['version']);
        $this->assertSame('todo bien', $guardado['detalle']);
        $this->assertNotEmpty($guardado['at']);
    }

    /**
     * CA14 — En la conversación del diagnóstico, `worker.activo` es verdadero si el último latido tiene menos de 5 minutos y falso si no; sin
     * ningún latido, `ultimo_latido_at` es null.
     *
     * @return void
     */
    public function test_worker_activo_segun_el_latido(): void
    {
        $cuestionario = $this->crear_cuestionario();
        $ruta         = $this->ruta_conversacion((int) $cuestionario->id);

        $sin_latido = $this->pedir_como_admin($this->lucas, 'GET', $ruta);
        $sin_latido->assertStatus(200);
        $this->assertFalse($sin_latido->json('worker.activo'));
        $this->assertNull($sin_latido->json('worker.ultimo_latido_at'));

        $this->como_worker('POST', 'whatsapp-web-envios/latido', ['worker' => 'lucas-pc', 'vinculado' => true])->assertStatus(200);

        $reciente = $this->pedir_como_admin($this->lucas, 'GET', $ruta);
        $this->assertTrue($reciente->json('worker.activo'), 'Un latido de hace segundos es un worker activo.');
        $this->assertTrue($reciente->json('worker.vinculado'));
        $this->assertNotNull($reciente->json('worker.ultimo_latido_at'));

        $this->fijar_ahora(Carbon::now()->addMinutes(6)->format('Y-m-d H:i:s'));
        $viejo = $this->pedir_como_admin($this->lucas, 'GET', $ruta);
        $this->assertFalse($viejo->json('worker.activo'), 'Con más de 5 minutos sin latido el worker se da por caído.');
        $this->assertNotNull($viejo->json('worker.ultimo_latido_at'));
    }

    /**
     * CA15 — La auditoría de los pedidos del agente a `whatsapp-web-envios/*` no guarda las burbujas (son chats privados): queda método, ruta,
     * estado y `[omitido: chat privado]`.
     *
     * @return void
     */
    public function test_auditoria_sin_contenido(): void
    {
        $envio = $this->reclamar_uno(['burbujas' => ['TEXTO-SECRETO-UNO-ABC', 'TEXTO-SECRETO-DOS-XYZ']]);
        $this->reportar($envio, ['detalle' => 'DETALLE-SECRETO-QWE'])->assertStatus(200);

        $filas = $this->auditoria_de($this->agente)->filter(function ($fila) {
            return strpos((string) $fila->route_uri, 'whatsapp-web-envios') !== false;
        });
        $this->assertGreaterThanOrEqual(2, $filas->count(), 'Reclamo y resultado quedan auditados.');

        $todo = '';
        foreach ($filas as $fila) {
            $todo .= json_encode((array) $fila, JSON_UNESCAPED_UNICODE) . "\n";
        }

        foreach (['TEXTO-SECRETO-UNO-ABC', 'TEXTO-SECRETO-DOS-XYZ', 'DETALLE-SECRETO-QWE', $envio['lease_token'], '5493412345678'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $todo, $prohibido . ' no puede quedar en la auditoría.');
        }
        $this->assertStringContainsString('[omitido: chat privado]', $todo);

        foreach ($filas as $fila) {
            $this->assertSame(200, (int) $fila->status_code);
        }
    }
}
