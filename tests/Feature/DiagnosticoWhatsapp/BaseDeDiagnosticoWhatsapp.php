<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Models\Admin;
use App\Models\AdminPushSubscription;
use App\Models\AdminSetting;
use App\Models\LeadCuestionario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\WebPush;
use Tests\Feature\WhatsappPersonal\BaseDelNumeroPersonal;

/**
 * Lo compartido por las pruebas de la misión diagnostico-whatsapp-auto (13/12/2026): primer contacto automático por WhatsApp Web a
 * quien completa el diagnóstico web, cola del worker, conversación del diagnóstico en el admin y sugerencias de respuesta.
 *
 * No es un test (el nombre no termina en `Test`): lo extienden los tests de esta carpeta. Cuelga de `BaseDelNumeroPersonal`, que ya trae el
 * número personal de Kapso, el agente, la siembra de mensajes del chat y el HTTP simulado.
 *
 * Reglas que valen para toda la carpeta:
 *
 * 1. **Nada sale a la red.** Cada test que necesita Kapso o DeepSeek antepone su stub con `fakear_http()` / {@see stub_de_deepseek()}.
 * 2. **Las tablas nuevas de la misión se leen con `DB::table()`** (`whatsapp_web_envios`, `diagnostico_sugerencias`): se prueba el contrato
 *    de la TABLA que fija el PLAN §2, no la forma del modelo Eloquent. Las clases nuevas se nombran por literal o por la ruta/comando, así
 *    el rojo de hoy es «la tabla / ruta / comando no existe» y no un error de sintaxis del fixture.
 * 3. **El reloj está clavado** el sábado 12/12/2026 a las 10:00 de Argentina ({@see fijar_ahora()}) y cada test lo mueve si lo necesita.
 * 4. **Lucas es un admin humano creado por el test** y su id queda en `cuestionario.conversacion_admin_ids`: el test no depende de qué
 *    admin tenga la base de testing con el id 1.
 * 5. **`DatabaseTransactions`** (viene de la base del personal): nada queda escrito. Ninguna prueba ejecuta DDL.
 */
abstract class BaseDeDiagnosticoWhatsapp extends BaseDelNumeroPersonal
{
    /** Zona horaria de la app (los horarios del primer contacto y de las sugerencias son de Argentina). */
    const ZONA = 'America/Argentina/Buenos_Aires';

    /** Clave del interruptor del primer contacto automático en `admin_settings` (PLAN §2, API-1). */
    const KEY_PRIMER_CONTACTO = 'diagnostico_primer_contacto_activo';

    /** Clave del último latido del worker de WhatsApp Web en `admin_settings` (PLAN §2, API-2). */
    const KEY_LATIDO = 'whatsapp_web_worker_latido';

    /** @var Admin Lucas: admin humano que sí puede ver la conversación del diagnóstico. */
    protected $lucas;

    /** @var array<int, array<string, mixed>> Notificaciones push que «salieron» (ver {@see espiar_push()}). */
    protected $push_enviados = [];

    /**
     * Deja el entorno: número institucional y personal listos, reloj en el sábado 12/12/2026 10:00 y Lucas habilitado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::flush_memo();

        $this->crear_principal();
        $this->crear_personal();
        $this->fijar_ahora('2026-12-12 10:00:00');

        $this->lucas = $this->crear_humano('Lucas (prueba del diagnóstico)');
        config(['cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id]]);

        /* Los topes anti-bot del endpoint público (10 por hora por IP) no son lo que se mide acá: un test que manda varios diagnósticos no los puede pisar. */
        config(['cuestionario.envios_por_hora' => 1000, 'cuestionario.envios_globales_por_hora' => 1000]);
    }

    /**
     * Suelta el reloj y la memoria de los settings.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        AdminSetting::flush_memo();

        parent::tearDown();
    }

    // ---------------------------------------------------------------------------------------------
    // Reloj
    // ---------------------------------------------------------------------------------------------

    /**
     * Clava el reloj en una fecha y hora de Argentina.
     *
     * @param string $fecha_hora `AAAA-MM-DD HH:MM[:SS]` en hora de Argentina.
     *
     * @return Carbon El momento fijado.
     */
    protected function fijar_ahora(string $fecha_hora): Carbon
    {
        $momento = Carbon::parse($fecha_hora, self::ZONA);
        Carbon::setTestNow($momento);

        return $momento;
    }

    /**
     * Una hora de Argentina como Carbon (sin tocar el reloj).
     *
     * @param string $fecha_hora `AAAA-MM-DD HH:MM[:SS]`.
     *
     * @return Carbon
     */
    protected function a_las(string $fecha_hora): Carbon
    {
        return Carbon::parse($fecha_hora, self::ZONA);
    }

    // ---------------------------------------------------------------------------------------------
    // Cuestionarios (el diagnóstico web)
    // ---------------------------------------------------------------------------------------------

    /**
     * Las seis respuestas del diagnóstico (slugs del contrato con la landing). Por default un comercio de autopartes con sistema conforme.
     *
     * @param array<string, string> $cambios Respuestas que pisan (o se suman, o se sacan con `null`).
     *
     * @return array<string, string>
     */
    protected function respuestas_base(array $cambios = []): array
    {
        $respuestas = array_merge([
            'tipo_negocio' => 'autopartes',
            'personas'     => 'de_4_a_10',
            'organizacion' => 'sistema_conforme',
            'plazo'        => 'este_mes',
            'presupuesto'  => 'si',
            'problema'     => 'stock',
        ], $cambios);

        return array_filter($respuestas, function ($valor) {
            return $valor !== null;
        });
    }

    /**
     * Un celular argentino nuevo, tal como lo tipea la gente y como lo guarda el sistema.
     *
     * @return array{entrada: string, normalizado: string}
     */
    protected function telefono_nuevo(): array
    {
        $final = (string) random_int(1000, 9999);

        return [
            'entrada'     => '341 555-' . $final,
            'normalizado' => '+549341555' . $final,
        ];
    }

    /**
     * Inserta directo una fila de `lead_cuestionarios` (sin pasar por el endpoint público).
     *
     * @param array<string, mixed> $campos Columnas que pisan o suman a las de siempre (`telefono`, `resultado`, `nombre`, `negocio`,
     *                                     `respuestas`, `reunion_*`, `ensayo`, `created_at`…).
     *
     * @return LeadCuestionario
     */
    protected function crear_cuestionario(array $campos = []): LeadCuestionario
    {
        return LeadCuestionario::create(array_merge([
            'uuid'       => (string) Str::uuid(),
            'version'    => 'v1',
            'respuestas' => $this->respuestas_base(),
            'resultado'  => 'calificado',
            'motivo'     => null,
            'nombre'     => 'José Agustín Sánchez',
            'negocio'    => 'Sanchez repuestos',
            'telefono'   => self::TEL_CLIENTE,
            'email'      => 'jose-' . strtolower(Str::random(8)) . '@repuestos.test',
            'atribucion' => ['utm_source' => 'facebook', 'utm_campaign' => 'diagnostico-diciembre'],
            'ensayo'     => false,
        ], $campos));
    }

    /**
     * Manda un diagnóstico por el endpoint público real (`POST api/landing/diagnostico`).
     *
     * @param string               $resultado Qué respuestas lleva: `calificado` (default), `tibio` o `descalificado`.
     * @param array<string, mixed> $cuerpo    Claves de primer nivel que pisan o suman (con `whatsapp` se fija el teléfono, con `respuestas` se pisan
     *                                        las respuestas de ese resultado, con `email` el correo).
     *
     * @return array{respuesta: \Illuminate\Testing\TestResponse, uuid: string, telefono: string, cuestionario: LeadCuestionario|null}
     */
    protected function enviar_diagnostico(string $resultado = 'calificado', array $cuerpo = []): array
    {
        $telefono = $this->telefono_nuevo();

        $respuestas = [
            'tipo_negocio' => 'ferreteria',
            'personas'     => 'de_4_a_10',
            'organizacion' => 'excel',
            'plazo'        => $resultado === 'tibio' ? 'sin_fecha' : 'este_mes',
            'presupuesto'  => $resultado === 'descalificado' ? 'mas_barato' : 'si',
            'problema'     => 'stock',
        ];
        if (isset($cuerpo['respuestas']) && is_array($cuerpo['respuestas'])) {
            $respuestas = array_merge($respuestas, $cuerpo['respuestas']);
            unset($cuerpo['respuestas']);
        }

        $completo = array_merge([
            'respuestas'      => $respuestas,
            'nombre'          => 'Raúl Benítez',
            'negocio'         => 'Ferretería Benítez',
            'whatsapp'        => $telefono['entrada'],
            'email'           => 'raul-' . strtolower(Str::random(8)) . '@ferreteria.test',
            'sitio_web'       => '',
            'abierto_hace_ms' => 41000,
            'version'         => 'v1',
        ], $cuerpo);

        $normalizado = \App\Helpers\WhatsappNormalizer::normalize((string) $completo['whatsapp']);

        $respuesta = $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (prueba del diagnostico)'])->postJson('/api/landing/diagnostico', $completo);

        $uuid         = (string) $respuesta->json('uuid');
        $cuestionario = $uuid !== '' ? LeadCuestionario::query()->where('uuid', $uuid)->first() : null;

        return ['respuesta' => $respuesta, 'uuid' => $uuid, 'telefono' => $normalizado, 'cuestionario' => $cuestionario];
    }

    /**
     * Las filas de `whatsapp_web_envios` de un cuestionario, de la más vieja a la más nueva.
     *
     * @param int $cuestionario_id Id del cuestionario.
     *
     * @return \Illuminate\Support\Collection
     */
    protected function envios_del_cuestionario(int $cuestionario_id)
    {
        return DB::table('whatsapp_web_envios')->where('lead_cuestionario_id', $cuestionario_id)->orderBy('id')->get();
    }

    /**
     * Siembra una fila de `whatsapp_web_envios` (la cola del worker) con valores razonables: un envío de origen `admin`, `programado` y ya vencido
     * (listo para reclamar) con dos burbujas.
     *
     * @param array<string, mixed> $campos Columnas que pisan (`burbujas` acepta un array de textos; las fechas, `Carbon` o string).
     *
     * @return int Id del envío.
     */
    protected function sembrar_envio(array $campos = []): int
    {
        $ahora = Carbon::now();

        $fila = array_merge([
            'uuid'                 => (string) Str::uuid(),
            'origen'               => 'admin',
            'lead_cuestionario_id' => null,
            'chat_telefono'        => self::TEL_CLIENTE,
            'contacto_nombre'      => 'José Agustín Sánchez',
            'burbujas'             => ['Hola José! Cómo estás', 'Habla Lucas de ComercioCity'],
            'estado'               => 'programado',
            'programado_para'      => $ahora->copy()->subMinutes(2),
            'vence_at'             => $ahora->copy()->addHours(6),
            'intentos'             => 0,
            'burbujas_enviadas'    => 0,
            'created_at'           => $ahora,
            'updated_at'           => $ahora,
        ], $campos);

        $fila['burbujas'] = is_array($fila['burbujas']) ? json_encode($fila['burbujas'], JSON_UNESCAPED_UNICODE) : $fila['burbujas'];
        foreach ($fila as $columna => $valor) {
            if ($valor instanceof Carbon) {
                $fila[$columna] = $valor->toDateTimeString();
            }
        }

        return (int) DB::table('whatsapp_web_envios')->insertGetId($fila);
    }

    /**
     * Siembra una fila de `diagnostico_sugerencias`.
     *
     * @param array<string, mixed> $campos Columnas que pisan (`burbujas`, `advertencias` y `burbujas_enviadas` aceptan arrays).
     *
     * @return int Id de la sugerencia.
     */
    protected function sembrar_sugerencia(array $campos = []): int
    {
        $ahora = Carbon::now();

        $fila = array_merge([
            'lead_cuestionario_id' => null,
            'chat_telefono'        => self::TEL_CLIENTE,
            'responde_a_mensaje_id' => null,
            'origen'               => 'automatica',
            'estado'               => 'lista',
            'burbujas'             => ['Buenísimo José, eso lo tenemos muy trabajado'],
            'razonamiento'         => 'Pidió control de stock.',
            'advertencias'         => [],
            'modelo'               => 'deepseek-flash',
            'created_at'           => $ahora,
            'updated_at'           => $ahora,
        ], $campos);

        foreach (['burbujas', 'advertencias', 'burbujas_enviadas'] as $columna) {
            if (isset($fila[$columna]) && is_array($fila[$columna])) {
                $fila[$columna] = json_encode($fila[$columna], JSON_UNESCAPED_UNICODE);
            }
        }
        foreach ($fila as $columna => $valor) {
            if ($valor instanceof Carbon) {
                $fila[$columna] = $valor->toDateTimeString();
            }
        }

        return (int) DB::table('diagnostico_sugerencias')->insertGetId($fila);
    }

    // ---------------------------------------------------------------------------------------------
    // Pedidos como un admin humano / como el agente del worker
    // ---------------------------------------------------------------------------------------------

    /**
     * Pedido JSON como un admin humano (autenticado con Sanctum, como hace el SPA).
     *
     * Olvida los guards antes de cada pedido para poder alternar entre varios admins (y el agente) dentro de un mismo test.
     *
     * @param Admin|null           $admin  Admin que pide; null = sin autenticar.
     * @param string               $metodo GET, POST…
     * @param string               $uri    Ruta completa, p. ej. `/api/admin/cuestionarios/3/conversacion`.
     * @param array<string, mixed> $datos  Cuerpo o query.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function pedir_como_admin(?Admin $admin, string $metodo, string $uri, array $datos = [])
    {
        $this->app['auth']->forgetGuards();
        Auth::forgetGuards();

        if ($admin !== null) {
            Sanctum::actingAs($admin);
        } else {
            $this->app['auth']->setDefaultDriver('web');
        }

        /* En un GET los parámetros van en el query string (el servidor los lee con `$request->query()`), no en el cuerpo. */
        if (strtoupper($metodo) === 'GET' && $datos !== []) {
            $uri  .= (strpos($uri, '?') === false ? '?' : '&') . http_build_query($datos);
            $datos = [];
        }

        return $this->json($metodo, $uri, $datos);
    }

    /**
     * Pedido como el agente del worker de WhatsApp Web (token de agente + `X-Agente-Cliente: whatsapp-web-worker`).
     *
     * @param string               $metodo GET, POST…
     * @param string               $ruta   Ruta sin `/api/admin/`, p. ej. `whatsapp-web-envios/reclamar`.
     * @param array<string, mixed> $datos  Cuerpo.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function como_worker(string $metodo, string $ruta, array $datos = [])
    {
        if ($this->token_agente === null) {
            $this->iniciar_agente();
        }

        return $this->pedir_como($this->token_agente, $metodo, '/api/admin/' . ltrim($ruta, '/'), $datos, ['X-Agente-Cliente' => 'whatsapp-web-worker']);
    }

    /**
     * Ruta de la conversación de un cuestionario.
     *
     * @param int    $cuestionario_id Id del cuestionario.
     * @param string $resto           Lo que sigue de `/conversacion` (`/enviar`, `/audio`, `/sugerencia`…) o `''`.
     *
     * @return string
     */
    protected function ruta_conversacion(int $cuestionario_id, string $resto = ''): string
    {
        return '/api/admin/cuestionarios/' . $cuestionario_id . '/conversacion' . $resto;
    }

    /**
     * Un admin humano con el perfil «Sólo Leads».
     *
     * @return Admin
     */
    protected function crear_solo_leads(): Admin
    {
        return Admin::create([
            'name'       => 'Sólo Leads (prueba)',
            'email'      => 'solo-leads-' . strtolower(Str::random(10)) . '@test.local',
            'password'   => bcrypt('secret'),
            'solo_leads' => true,
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // Siembra del chat del número personal
    // ---------------------------------------------------------------------------------------------

    /**
     * Deja abierta la ventana de 24 h del teléfono (un entrante de hace 30 minutos).
     *
     * @param string $telefono Teléfono E.164 del chat.
     *
     * @return int Id del mensaje entrante.
     */
    protected function abrir_ventana(string $telefono = self::TEL_CLIENTE): int
    {
        return $this->sembrar_mensaje([
            'chat_telefono' => $telefono,
            'direccion'     => 'in',
            'origen'        => 'cloud_api',
            'cuerpo'        => 'Hola, vi el formulario',
            'sent_at'       => Carbon::now()->subMinutes(30),
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // Kapso y DeepSeek simulados
    // ---------------------------------------------------------------------------------------------

    /**
     * Los pedidos que salieron hacia Kapso (`api.kapso.ai`), en orden.
     *
     * @param string $terminado_en Si se pasa, sólo los POST cuya URL termina así (`/messages`, `/media`).
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    protected function pedidos_a_kapso(string $terminado_en = ''): array
    {
        $pedidos = [];
        foreach (Http::recorded() as $par) {
            $pedido = $par[0];
            if (strpos((string) $pedido->url(), 'api.kapso.ai') === false) {
                continue;
            }
            if ($terminado_en !== '' && substr((string) strtok((string) $pedido->url(), '?'), -strlen($terminado_en)) !== $terminado_en) {
                continue;
            }
            $pedidos[] = $pedido;
        }

        return $pedidos;
    }

    /**
     * Los POST que salieron hacia Kapso por el número PERSONAL (`phone_number_id` del personal), en orden. No incluye lo que sale por el
     * institucional (p. ej. un aviso a los admins por un fallo).
     *
     * @param string $terminado_en `/messages` (envíos) o `/media` (subidas de audio).
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    protected function pedidos_del_personal(string $terminado_en = '/messages'): array
    {
        $pedidos = [];
        foreach ($this->pedidos_a_kapso($terminado_en) as $pedido) {
            if (strpos((string) $pedido->url(), '/' . self::PNI_PERSONAL . '/') !== false) {
                $pedidos[] = $pedido;
            }
        }

        return $pedidos;
    }

    /**
     * Los pedidos que salieron hacia DeepSeek, en orden.
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    protected function pedidos_a_deepseek(): array
    {
        $pedidos = [];
        foreach (Http::recorded() as $par) {
            if (strpos((string) $par[0]->url(), 'api.deepseek.com') !== false) {
                $pedidos[] = $par[0];
            }
        }

        return $pedidos;
    }

    /**
     * Stub de Kapso para el envío de texto por el número personal: cada POST a `/messages` devuelve un wamid distinto.
     *
     * @param int $cantidad Cuántos wamid distintos preparar (después repite el último).
     *
     * @return array<string, mixed> Stub listo para `fakear_http()`.
     */
    protected function stub_de_kapso_ok(int $cantidad = 6): array
    {
        $secuencia = Http::sequence();
        for ($i = 1; $i <= $cantidad; $i++) {
            $secuencia->push(['messages' => [['id' => 'wamid.HUMANO.' . $i]]], 200);
        }

        return [$this->url_de_envio(self::PNI_PERSONAL) => $secuencia];
    }

    /**
     * Stub de DeepSeek que contesta con un texto (formato compatible con Anthropic que usa el admin).
     *
     * @param string|array<string, mixed> $contenido Texto, o array que se serializa a JSON (`{"burbujas": [...], "razonamiento": "..."}`).
     * @param int                         $estado    Estado HTTP.
     *
     * @return array<string, mixed> Stub listo para `fakear_http()`.
     */
    protected function stub_de_deepseek($contenido, int $estado = 200): array
    {
        config(['services.deepseek.api_key' => 'clave-de-prueba-del-diagnostico']);

        $texto = is_array($contenido) ? json_encode($contenido, JSON_UNESCAPED_UNICODE) : (string) $contenido;

        return ['api.deepseek.com/*' => Http::response([
            'stop_reason' => 'end_turn',
            'content'     => [['type' => 'text', 'text' => $texto]],
        ], $estado)];
    }

    /**
     * Todo el texto que viajó en un pedido a DeepSeek (system + mensajes), aplanado y sin escapes de unicode.
     *
     * @param \Illuminate\Http\Client\Request $pedido Pedido grabado por `Http::recorded()`.
     *
     * @return string
     */
    protected function texto_del_pedido($pedido): string
    {
        $datos = $pedido->data();
        $texto = '';

        foreach (['system', 'messages'] as $clave) {
            if (isset($datos[$clave])) {
                $texto .= $this->aplanar_texto($datos[$clave]);
            }
        }

        return $texto;
    }

    /**
     * Junta el texto de un nodo del pedido: un string tal cual, o, en un array, los valores de las claves `text` y `content` (recursivo).
     *
     * @param mixed $nodo String o array del pedido a DeepSeek.
     *
     * @return string
     */
    private function aplanar_texto($nodo): string
    {
        if (is_string($nodo)) {
            return $nodo . "\n";
        }

        $texto = '';
        if (is_array($nodo)) {
            foreach ($nodo as $clave => $valor) {
                if (is_string($valor)) {
                    if ($clave === 'text' || $clave === 'content') {
                        $texto .= $valor . "\n";
                    }
                } else {
                    $texto .= $this->aplanar_texto($valor);
                }
            }
        }

        return $texto;
    }

    // ---------------------------------------------------------------------------------------------
    // Push simulado
    // ---------------------------------------------------------------------------------------------

    /**
     * Sustituye el servicio de push por uno que no sale a la red y anota cada notificación en `$this->push_enviados`
     * (cada elemento es el payload decodificado: `title`, `body`, `url`, `tag`).
     *
     * 🔴 Contrato que fija este helper: la misión tiene que resolver el servicio con `app(AdminPushNotificationService::class)` (como ya hace
     * `SupportAttentionNotificationService`) y no con una llamada estática directa, porque el seam de prueba es `make_web_push()` de la
     * instancia registrada en el contenedor. Además deja un dispositivo suscripto para Lucas (sin dispositivo el servicio no hace nada).
     *
     * @return void
     */
    protected function espiar_push(): void
    {
        $this->push_enviados = [];

        $endpoint = 'https://web.push.apple.test/diagnostico/' . $this->lucas->id;
        AdminPushSubscription::create([
            'admin_id'      => $this->lucas->id,
            'endpoint'      => $endpoint,
            'endpoint_hash' => AdminPushSubscription::hash_endpoint($endpoint),
            'p256dh'        => 'clave-falsa',
            'auth'          => 'auth-falso',
        ]);

        $anotar = function ($payload) {
            $this->push_enviados[] = json_decode((string) $payload, true);
        };

        $web_push = \Mockery::mock(WebPush::class);
        $web_push->shouldReceive('queueNotification')->andReturnUsing(function ($suscripcion, $payload = null) use ($anotar) {
            $anotar($payload);

            return true;
        });
        $web_push->shouldReceive('flush')->andReturnUsing(function () use ($endpoint) {
            yield new MessageSentReport(new \GuzzleHttp\Psr7\Request('POST', $endpoint), new \GuzzleHttp\Psr7\Response(201), true, 'Prueba');
        });

        $espia = new class extends \App\Services\AdminPushNotificationService {
            /** @var WebPush Cliente de push simulado. */
            public static $cliente;

            /**
             * Devuelve el cliente simulado en lugar de armar uno real con las claves VAPID.
             *
             * @return WebPush
             */
            protected static function make_web_push(): WebPush
            {
                return static::$cliente;
            }
        };
        $espia::$cliente = $web_push;

        $this->app->instance(\App\Services\AdminPushNotificationService::class, $espia);
    }

    // ---------------------------------------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------------------------------------

    /**
     * Cuántos minutos hay entre dos momentos (con signo, `$hasta - $desde`).
     *
     * @param Carbon $desde Momento inicial.
     * @param Carbon $hasta Momento final.
     *
     * @return float
     */
    protected function minutos_entre(Carbon $desde, Carbon $hasta): float
    {
        return ($hasta->getTimestamp() - $desde->getTimestamp()) / 60;
    }

    /**
     * Interpreta una columna de fecha de la base (hora de Argentina) como Carbon.
     *
     * @param string|null $valor Valor de la columna.
     *
     * @return Carbon
     */
    protected function momento_de($valor): Carbon
    {
        return Carbon::parse((string) $valor, self::ZONA);
    }
}
