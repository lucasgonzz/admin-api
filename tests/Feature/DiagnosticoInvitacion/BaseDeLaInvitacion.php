<?php

namespace Tests\Feature\DiagnosticoInvitacion;

use App\Models\AdminSetting;
use App\Models\LeadCuestionario;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\Feature\DiagnosticoEmbudoPropio\BaseDelEmbudoPropio;

/**
 * Entorno común de los tests de aceptación de la misión invitacion-reunion-diagnostico (21/12/2026): los tres endpoints
 * `POST api/admin/cuestionarios/{id}/invitacion/{preparar|vista-previa|enviar}` y la clave `invitacion` de la conversación.
 *
 * Reloj fijo de la base: martes 1/12/2026 11:00 de Argentina. Lucas es el admin logueado y el único habilitado a ver la conversación.
 * DeepSeek, Google y Meta van simulados; cualquier otro host queda frenado (`HttpFactorySinSalida`) y el test falla.
 * Todos los nombres y mails son inventados. Las clases nuevas de la misión se usan como literales.
 */
abstract class BaseDeLaInvitacion extends BaseDelEmbudoPropio
{
    /** Número de línea personal inventado de los mensajes sembrados. */
    const LINEA = '3444622139001';

    /** Remitente de prueba (el `.env.testing` deja el from en null). */
    const REMITENTE = 'hola@ejemplo.test';

    /** @var array<string, mixed>|string|null Lo que contesta la IA simulada (array = se serializa a JSON; string = tal cual). */
    protected $ia_respuesta = [];

    /** @var int Estado HTTP de la IA simulada. */
    protected $ia_estado = 200;

    /** @var string `stop_reason` de la IA simulada. */
    protected $ia_motivo = 'end_turn';

    /** @var int Estado HTTP del alta de eventos en Google. */
    protected $google_post = 200;

    /** @var bool Si el evento que crea Google trae link de Meet. */
    protected $google_con_link = true;

    /** @var string Id del evento que crea Google (un test puede cambiarlo para distinguir un evento nuevo). */
    protected $google_evento_id = 'evt-inv-1';

    /** @var string|null Link de Meet del evento que crea Google (null = el de prueba de siempre). */
    protected $google_meet_url = null;

    /** @var callable|null Algo que pasa mientras Google crea el evento (p. ej. otro envío que da por cortado a este). */
    protected $al_crear_en_google = null;

    /**
     * Prende la conversación para Lucas, configura DeepSeek y el remitente, y simula los servicios externos.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cuestionario.conversacion_admin_ids' => [(int) $this->lucas->id],
            'services.deepseek.api_key'           => 'sk-deepseek-de-prueba',
            'services.deepseek.base_url'          => 'https://api.deepseek.com/anthropic',
            'mail.from.address'                   => self::REMITENTE,
        ]);
        AdminSetting::set('lead_reunion_admin_id', '0');
        AdminSetting::flush_memo();

        $this->simular_servicios_de_la_invitacion();

        /* El flujo de entrada heredado (`ArmadoDelFlujoDeEntrada`) deja `Mail::fake()` puesto: con ese falso no se puede renderizar la vista previa ni
           hablarle a un SMTP de prueba. Se vuelve al mailer real; el test que quiera el falso lo pide él. */
        Mail::swap(new MailManager($this->app));
    }

    /**
     * Cliente HTTP con freno: sólo DeepSeek, Google y Meta contestan.
     *
     * @return void
     */
    protected function simular_servicios_de_la_invitacion(): void
    {
        Http::swap(new HttpFactorySinSalida());
        Http::fake(function (Request $request) {
            $url    = (string) $request->url();
            $metodo = $request->method();

            if (strpos($url, 'api.deepseek.com') !== false) {
                if ($this->ia_estado >= 400) {
                    return Http::response(['error' => 'falla simulada'], $this->ia_estado);
                }
                $texto = is_array($this->ia_respuesta) ? json_encode((object) $this->ia_respuesta, JSON_UNESCAPED_UNICODE) : (string) $this->ia_respuesta;

                return Http::response(['stop_reason' => $this->ia_motivo, 'content' => [['type' => 'text', 'text' => $texto]]], 200);
            }
            if (strpos($url, 'oauth2.googleapis.com/token') !== false) {
                return Http::response(['access_token' => 'tok-de-prueba', 'expires_in' => 3600, 'token_type' => 'Bearer'], 200);
            }
            if (strpos($url, 'www.googleapis.com/calendar/v3/calendars/') !== false) {
                if ($metodo === 'POST') {
                    if ($this->google_post >= 400) {
                        return Http::response(['error' => ['message' => 'falla simulada']], $this->google_post);
                    }
                    if ($this->al_crear_en_google !== null) {
                        call_user_func($this->al_crear_en_google);
                    }
                    $evento = ['id' => $this->google_evento_id];
                    if ($this->google_con_link) {
                        $evento['conferenceData'] = ['entryPoints' => [['entryPointType' => 'video', 'uri' => $this->google_meet_url !== null ? $this->google_meet_url : self::$MEET_DE_PRUEBA]]];
                    }

                    return Http::response($evento, 200);
                }

                return Http::response(['id' => 'evt-inv-1'], 200);
            }
            if (strpos($url, 'graph.facebook.com') !== false) {
                return Http::response(['events_received' => 1], 200);
            }

            return null;
        });
    }

    // ------------------------------------------------------------------------------------------
    // Armado
    // ------------------------------------------------------------------------------------------

    /**
     * Un diagnóstico sin lead, con nombre y negocio inventados.
     *
     * @param array<string, mixed> $columnas Columnas que pisan.
     *
     * @return LeadCuestionario
     */
    protected function diagnostico_para_invitar(array $columnas = []): LeadCuestionario
    {
        return $this->crear_diagnostico_directo('calificado', '2026-11-30 10:00:00', array_merge([
            'nombre'  => 'Carolina Ejemplo',
            'negocio' => 'Pinturería Sol',
            'email'   => 'formulario@ejemplo.test',
        ], $columnas));
    }

    /**
     * Siembra un mensaje del chat personal con el teléfono del diagnóstico.
     *
     * @param LeadCuestionario $cuestionario Diagnóstico.
     * @param string           $direccion    `in` (el lead) u `out` (nosotros).
     * @param string           $texto        Texto.
     * @param string           $momento      `AAAA-MM-DD HH:MM:SS` en hora de Argentina.
     *
     * @return void
     */
    protected function mensaje(LeadCuestionario $cuestionario, string $direccion, string $texto, string $momento = '2026-12-01 09:00:00'): void
    {
        static $secuencia = 0;
        $secuencia++;

        $enviado = \Illuminate\Support\Carbon::parse($momento, 'America/Argentina/Buenos_Aires')->setTimezone(config('app.timezone'))->toDateTimeString();
        $telefono = (string) $cuestionario->telefono;

        DB::table('whatsapp_personal_messages')->insert([
            'phone_number_id'     => self::LINEA,
            'chat_telefono'       => $telefono,
            'direccion'           => $direccion,
            'origen'              => 'cloud_api',
            'whatsapp_message_id' => 'wamid.invitacion.' . $secuencia . '.' . uniqid(),
            'tipo'                => 'text',
            'cuerpo'              => $texto,
            'estado'              => $direccion === 'in' ? 'recibido' : 'enviado',
            'sent_at'             => $enviado,
            'created_at'          => $enviado,
            'updated_at'          => $enviado,
        ]);

        if (! DB::table('whatsapp_personal_chats')->where('chat_telefono', $telefono)->exists()) {
            DB::table('whatsapp_personal_chats')->insert([
                'chat_telefono'   => $telefono,
                'contact_name'    => null,
                'last_message_at' => $enviado,
                'last_inbound_at' => $enviado,
                'created_at'      => $enviado,
                'updated_at'      => $enviado,
            ]);
        }
    }

    /**
     * Deja el calendario de Lucas como el de las reuniones y conectado.
     *
     * @return void
     */
    protected function calendario_de_la_reunion(): void
    {
        AdminSetting::set('lead_reunion_admin_id', (string) $this->lucas->id);
        AdminSetting::flush_memo();
        $this->conectar_calendario($this->lucas);
    }

    // ------------------------------------------------------------------------------------------
    // Pedidos
    // ------------------------------------------------------------------------------------------

    /**
     * `POST cuestionarios/{id}/invitacion/preparar`.
     *
     * @param int $id Id del diagnóstico.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function preparar(int $id)
    {
        return $this->postJson('/api/admin/cuestionarios/' . $id . '/invitacion/preparar');
    }

    /**
     * `POST cuestionarios/{id}/invitacion/vista-previa`.
     *
     * @param int                  $id     Id del diagnóstico.
     * @param array<string, mixed> $cuerpo Cuerpo.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function vista_previa(int $id, array $cuerpo)
    {
        return $this->postJson('/api/admin/cuestionarios/' . $id . '/invitacion/vista-previa', $cuerpo);
    }

    /**
     * `POST cuestionarios/{id}/invitacion/enviar`.
     *
     * @param int                  $id     Id del diagnóstico.
     * @param array<string, mixed> $cuerpo Cuerpo.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function invitar(int $id, array $cuerpo)
    {
        return $this->postJson('/api/admin/cuestionarios/' . $id . '/invitacion/enviar', $cuerpo);
    }

    /**
     * Cuerpo válido de `enviar`: miércoles 23/12/2026 a las 11:30, una hora.
     *
     * @param array<string, mixed> $cambios Claves que pisan.
     *
     * @return array<string, mixed>
     */
    protected function cuerpo_de_la_invitacion(array $cambios = []): array
    {
        return array_merge([
            'op'               => 'op-inv-' . uniqid(),
            'email'            => 'caro@ejemplo.test',
            'nombre'           => 'Caro',
            'negocio'          => 'Pinturería Sol',
            'fecha'            => '2026-12-23',
            'hora'             => '11:30',
            'duracion_minutos' => 60,
        ], $cambios);
    }

    // ------------------------------------------------------------------------------------------
    // Lo que quedó escrito
    // ------------------------------------------------------------------------------------------

    /**
     * Las filas de invitaciones de un diagnóstico (falla con un mensaje claro si la tabla no existe).
     *
     * @param int $id Id del diagnóstico.
     *
     * @return \Illuminate\Support\Collection
     */
    protected function invitaciones(int $id)
    {
        $this->assertTrue(Schema::hasTable('diagnostico_invitaciones'), 'Falta la tabla diagnostico_invitaciones.');

        return DB::table('diagnostico_invitaciones')->where('lead_cuestionario_id', $id)->orderBy('id')->get();
    }

    /**
     * Inserta una invitación a mano.
     *
     * @param int                  $id       Id del diagnóstico.
     * @param array<string, mixed> $columnas Columnas que pisan.
     *
     * @return int
     */
    protected function sembrar_invitacion(int $id, array $columnas = []): int
    {
        $this->assertTrue(Schema::hasTable('diagnostico_invitaciones'), 'Falta la tabla diagnostico_invitaciones.');

        return (int) DB::table('diagnostico_invitaciones')->insertGetId(array_merge([
            'lead_cuestionario_id' => $id,
            'op'                   => 'op-sembrada-' . uniqid(),
            'estado'               => 'enviando',
            'email'                => 'caro@ejemplo.test',
            'reunion_inicio'       => '2026-12-23 11:30:00',
            'duracion_minutos'     => 60,
            'created_at'           => now()->toDateTimeString(),
            'updated_at'           => now()->toDateTimeString(),
        ], $columnas));
    }

    /**
     * La fila del diagnóstico tal como está en la base.
     *
     * @param int $id Id.
     *
     * @return array<string, mixed>
     */
    protected function fila(int $id): array
    {
        return (array) DB::table('lead_cuestionarios')->where('id', $id)->first();
    }

    /**
     * Los pedidos a la IA.
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    protected function pedidos_a_la_ia_grabados(): array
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
     * Cambia el mailer por defecto por el de memoria y devuelve los mensajes que salieron.
     *
     * @return array<int, \Swift_Mime_SimpleMessage>
     */
    protected function mails_salidos(): array
    {
        return app('mail.manager')->mailer()->getSwiftMailer()->getTransport()->messages()->all();
    }

    /**
     * El mailer por defecto de los tests, en memoria.
     *
     * @return void
     */
    protected function usar_mail_en_memoria(): void
    {
        config(['mail.default' => 'array', 'mail.mailers.array' => ['transport' => 'array']]);
    }
}
