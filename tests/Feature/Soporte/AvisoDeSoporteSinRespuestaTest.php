<?php

namespace Tests\Feature\Soporte;

use App\Mail\ComercioCityMail;
use App\Models\Admin;
use App\Models\AdminSetting;
use App\Models\Client;
use App\Models\ClientEmployee;
use App\Models\SupportCodexCase;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\WhatsappConfig;
use App\Services\AdminPushNotificationService;
use App\Services\WhatsappSendService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Red de seguridad de soporte: aviso por WhatsApp cuando un mensaje de un usuario o empleado queda
 * sin respuesta (misión aviso-soporte-sin-respuesta).
 *
 * Los criterios son CA1 a CA18 del plan de la misión. El envío a Meta y el push se sustituyen por
 * espías; el correo por Mail::fake(). El reloj se maneja con Carbon::setTestNow().
 */
class AvisoDeSoporteSinRespuestaTest extends TestCase
{
    use DatabaseTransactions;

    /** Día base de todas las pruebas. */
    const DIA = '2026-11-03';

    /** Clave que guarda el último id de mensaje anterior a la activación. */
    const CLAVE_ACTIVACION = 'support_unanswered_alert_after_message_id';

    /** Interruptor del aviso. */
    const CLAVE_ENCENDIDO = 'support_unanswered_alert_enabled';

    /** Umbral en minutos. */
    const CLAVE_MINUTOS = 'support_unanswered_alert_minutes';

    /** Plantilla aprobada en Meta que usan los dos avisos. */
    const PLANTILLA = 'cc_notif_mensaje_lead_';

    /** Secreto con el que se firma el webhook. */
    const SECRETO = 'secreto-de-prueba-aviso-sin-respuesta';

    /** @var Admin Operador suscrito al aviso. */
    private $suscrito;

    /** @var WhatsappSendService Espía del envío. */
    private $sender;

    /** @var AdminPushNotificationService Espía del push. */
    private $push;

    /**
     * Deja la base sin destinatarios ajenos, la red de salida tapada y la activación en el último id.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::fake();
        $this->reloj('10:00');

        Admin::query()->update(['is_default_support_owner' => false, 'notify_support_escalation_whatsapp' => false]);
        AdminSetting::whereIn('key', [
            self::CLAVE_MINUTOS, 'support_escalation_template_name', 'support_escalation_template_language',
        ])->delete();
        AdminSetting::flush_memo();
        AdminSetting::set(self::CLAVE_ENCENDIDO, '1');
        AdminSetting::set(self::CLAVE_ACTIVACION, (string) (int) SupportMessage::max('id'));

        $this->suscrito = $this->crear_admin('suscrito', [
            'phone_number'                       => '+5493410000001',
            'notify_support_escalation_whatsapp' => true,
        ]);
        $this->sender = $this->espiar_sender();
        $this->push = $this->espiar_push();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ==================================================================================
     * Armado
     * ================================================================================== */

    /**
     * Mueve el reloj a una hora del día base (o de otro día).
     *
     * @param string      $hora Hora 'H:i'.
     * @param string|null $dia  Fecha 'Y-m-d'.
     *
     * @return void
     */
    private function reloj(string $hora, ?string $dia = null): void
    {
        Carbon::setTestNow(Carbon::parse(($dia ?? self::DIA) . ' ' . $hora . ':00'));
    }

    /**
     * Espía de WhatsappSendService. Con $rechazar en true devuelve null, como un envío rechazado.
     *
     * @return WhatsappSendService
     */
    private function espiar_sender(): WhatsappSendService
    {
        $espia = new class extends WhatsappSendService {
            /** @var array<int, array<string, mixed>> Plantillas intentadas. */
            public $plantillas = [];

            /** @var bool Si es true, Meta rechaza todo. */
            public $rechazar = false;

            /** @var string Prefijo único de los wamid devueltos. */
            public $prefijo = '';

            public function send_template(string $to, string $template_name, array $variables = [], string $language_code = 'es_AR', ?string $context = null): ?string
            {
                $this->plantillas[] = compact('to', 'template_name', 'variables', 'language_code');

                if ($this->rechazar) {
                    $this->last_send_error = 'plantilla rechazada de prueba';

                    return null;
                }

                return $this->prefijo . count($this->plantillas);
            }
        };

        $espia->prefijo = 'wamid.aviso/' . Str::random(10) . '=';
        $this->app->instance(WhatsappSendService::class, $espia);

        return $espia;
    }

    /**
     * Espía del push: registra a quién se le habría mandado.
     *
     * @return AdminPushNotificationService
     */
    private function espiar_push(): AdminPushNotificationService
    {
        $espia = new class extends AdminPushNotificationService {
            /** @var array<int, array<string, mixed>> Push que habrían salido. */
            public static $sent = [];

            public static function send_to_admin_with_result(int $admin_id, string $title, string $body, array $data = [], array $accepted_hashes = []): array
            {
                static::$sent[] = compact('admin_id', 'title', 'body', 'data');

                return ['accepted_endpoint_hashes' => [], 'failed_endpoint_hashes' => [], 'complete' => true];
            }
        };
        $espia::$sent = [];
        $this->app->instance(AdminPushNotificationService::class, $espia);

        return $espia;
    }

    /**
     * @param string               $nombre
     * @param array<string, mixed> $campos
     *
     * @return Admin
     */
    private function crear_admin(string $nombre, array $campos = []): Admin
    {
        return Admin::create(array_merge([
            'name' => $nombre, 'email' => uniqid($nombre) . '@test.local', 'password' => bcrypt('prueba'),
        ], $campos));
    }

    /**
     * @param bool $es_ensayo
     *
     * @return Client
     */
    private function crear_cliente(bool $es_ensayo = false): Client
    {
        $client            = new Client();
        $client->name      = 'Ferretería de prueba';
        $client->phone     = '+549341' . random_int(1000000, 9999999);
        $client->is_active = true;
        $client->es_ensayo = $es_ensayo;
        $client->save();

        return $client;
    }

    /**
     * Ticket abierto de un cliente nuevo (o del dado).
     *
     * @param array<string, mixed> $campos
     *
     * @return SupportTicket
     */
    private function crear_ticket(array $campos = []): SupportTicket
    {
        $client_id = isset($campos['client_id']) ? $campos['client_id'] : $this->crear_cliente()->id;

        return SupportTicket::create(array_merge([
            'client_id'        => $client_id,
            'client_user_id'   => 7,
            'client_user_name' => 'Juan',
            'status'           => 'open',
            'source'           => 'erp',
            'opened_at'        => now(),
        ], $campos));
    }

    /**
     * Mensaje del usuario (o empleado) en el hilo, con la hora actual del reloj de prueba.
     *
     * @param SupportTicket        $ticket
     * @param string|null          $body
     * @param array<string, mixed> $campos
     *
     * @return SupportMessage
     */
    private function del_usuario(SupportTicket $ticket, ?string $body = 'No puedo facturar', array $campos = []): SupportMessage
    {
        return SupportMessage::create(array_merge([
            'support_ticket_id' => $ticket->id,
            'sender_type'       => 'user',
            'kind'              => 'text',
            'body'              => $body,
        ], $campos));
    }

    /**
     * Respuesta del lado de ComercioCity.
     *
     * @param SupportTicket        $ticket
     * @param string               $body
     * @param array<string, mixed> $campos
     *
     * @return SupportMessage
     */
    private function de_soporte(SupportTicket $ticket, string $body = 'Ya lo revisamos.', array $campos = []): SupportMessage
    {
        return SupportMessage::create(array_merge([
            'support_ticket_id' => $ticket->id,
            'sender_type'       => 'admin',
            'sender_admin_id'   => $this->suscrito->id,
            'kind'              => 'text',
            'body'              => $body,
        ], $campos));
    }

    /**
     * Corre el comando en una hora dada.
     *
     * @param string|null          $hora   Hora 'H:i'; null deja el reloj como está.
     * @param array<string, mixed> $opciones
     *
     * @return string Salida del comando.
     */
    private function correr(?string $hora = null, array $opciones = []): string
    {
        if ($hora !== null) {
            $this->reloj($hora);
        }
        $codigo = Artisan::call('support:notify-unanswered', $opciones);
        $salida = Artisan::output();
        $this->assertSame(0, $codigo, $salida);

        return $salida;
    }

    /**
     * Ids de los tickets avisados, sacados del link de la tercera variable.
     *
     * @return array<int, int>
     */
    private function tickets_avisados(): array
    {
        $ids = [];
        foreach ($this->sender->plantillas as $plantilla) {
            preg_match('/ticket_id=(\d+)$/', $plantilla['variables'][2], $coincidencia);
            $ids[] = (int) $coincidencia[1];
        }

        return $ids;
    }

    /**
     * Fila del registro de avisos de un ticket.
     *
     * @param SupportTicket $ticket
     *
     * @return object|null
     */
    private function fila(SupportTicket $ticket)
    {
        return DB::table('support_unanswered_alerts')->where('support_ticket_id', $ticket->id)->orderByDesc('id')->first();
    }

    /* ==================================================================================
     * CA1 a CA5: cuándo avisa y cuántas veces
     * ================================================================================== */

    public function test_avisa_a_los_quince_minutos_en_erp()
    {
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);

        $this->correr('10:14');
        $this->assertCount(0, $this->sender->plantillas);

        $this->correr('10:15');
        $this->assertCount(1, $this->sender->plantillas);

        $aviso = $this->sender->plantillas[0];
        $this->assertSame('+5493410000001', $aviso['to']);
        $this->assertSame(self::PLANTILLA, $aviso['template_name']);
        $this->assertSame('es_AR', $aviso['language_code']);
        $this->assertCount(3, $aviso['variables']);
        foreach ($aviso['variables'] as $variable) {
            $this->assertNotSame('', trim($variable));
        }
        $this->assertStringContainsString('Juan', $aviso['variables'][0]);
        $this->assertStringContainsString('Ferretería de prueba', $aviso['variables'][0]);
        $this->assertStringContainsString('lleva 15 min sin respuesta', $aviso['variables'][1]);
        $this->assertStringContainsString('No puedo facturar', $aviso['variables'][1]);
        $this->assertStringEndsWith('/soporte?ticket_id=' . $ticket->id, $aviso['variables'][2]);

        $this->assertCount(1, $this->push::$sent);
        $this->assertSame('/soporte/ticket/' . $ticket->id, $this->push::$sent[0]['data']['url']);

        $fila = $this->fila($ticket);
        $this->assertSame('whatsapp', $fila->channel);
        $this->assertNotNull($fila->notified_at);
        Mail::assertNothingSent();
    }

    public function test_avisa_por_un_empleado_en_whatsapp()
    {
        $client   = $this->crear_cliente();
        $empleado = ClientEmployee::create(['client_id' => $client->id, 'name' => 'Marcela Empleada', 'phone' => '+5493415550001']);
        $ticket   = $this->crear_ticket([
            'client_id' => $client->id, 'client_employee_id' => $empleado->id, 'client_user_id' => 0,
            'client_user_name' => null, 'source' => 'whatsapp', 'whatsapp_phone' => '+5493415550001',
        ]);
        $this->del_usuario($ticket);

        $this->correr('10:15');

        $this->assertSame([$ticket->id], $this->tickets_avisados());
        $this->assertStringContainsString('Marcela Empleada', $this->sender->plantillas[0]['variables'][0]);
    }

    public function test_avisa_por_un_ticket_cerrado_sin_contestar()
    {
        $ticket = $this->crear_ticket(['status' => 'closed', 'closed_at' => now()]);
        $this->del_usuario($ticket);

        $this->correr('10:15');

        $this->assertSame([$ticket->id], $this->tickets_avisados());
    }

    public function test_no_avisa_si_se_le_contesto_en_otro_ticket()
    {
        $client  = $this->crear_cliente();
        $cerrado = $this->crear_ticket(['client_id' => $client->id, 'status' => 'closed', 'closed_at' => now()]);
        $this->del_usuario($cerrado);

        $this->reloj('10:05');
        $otro = $this->crear_ticket(['client_id' => $client->id]);
        $this->de_soporte($otro);

        $this->correr('10:15');

        $this->assertCount(0, $this->sender->plantillas);
    }

    public function test_un_solo_aviso_por_tanda()
    {
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);
        $this->reloj('10:08');
        $this->del_usuario($ticket, 'Sigo sin poder');
        $this->reloj('10:14');
        $this->del_usuario($ticket, 'Hola?');

        $this->correr('10:14');
        $this->assertCount(0, $this->sender->plantillas);
        $this->correr('10:15');
        $this->assertCount(1, $this->sender->plantillas);

        $this->correr('10:16');
        $this->reloj('10:20');
        $this->del_usuario($ticket, 'Alguien?');
        $this->correr('10:40');

        $this->assertCount(1, $this->sender->plantillas);
        $this->assertCount(1, $this->push::$sent);
    }

    public function test_vuelve_a_avisar_en_una_tanda_nueva()
    {
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);
        $this->correr('10:15');

        $this->reloj('10:30');
        $this->de_soporte($ticket);
        $this->reloj('10:40');
        $this->del_usuario($ticket, 'Volvió a fallar');

        $this->correr('10:54');
        $this->assertCount(1, $this->sender->plantillas);
        $this->correr('10:55');
        $this->assertCount(2, $this->sender->plantillas);

        /* Segundo escenario: se le contesta antes de cumplirse el umbral. */
        $otro = $this->crear_ticket();
        $this->reloj('10:40');
        $this->del_usuario($otro);
        $this->reloj('10:50');
        $this->de_soporte($otro);
        $this->correr('11:00');

        $this->assertCount(2, $this->sender->plantillas);
    }

    /* ==================================================================================
     * CA6 y CA7: qué cuenta como respuesta
     * ================================================================================== */

    public function test_que_cuenta_como_respuesta()
    {
        $casos = [
            'borrador'       => [['is_ai_suggestion_draft' => true], true],
            'aviso_prueba'   => [['is_trial_import_notice' => true], true],
            'not_received'   => [['remote_delivery_status' => 'not_received'], true],
            'fallido'        => [['whatsapp_delivery_status' => 'fallido'], true],
            'martin'         => [['ai_generated_at' => now(), 'sender_admin_id' => null], false],
            'operador'       => [['whatsapp_delivery_status' => 'entregado'], false],
            'sin_marcas'     => [[], false],
        ];
        $esperados = [];
        foreach ($casos as $nombre => $caso) {
            $this->reloj('10:00');
            $ticket = $this->crear_ticket();
            $this->del_usuario($ticket);
            $this->reloj('10:02');
            $this->de_soporte($ticket, 'Respuesta ' . $nombre, $caso[0]);
            if ($caso[1]) {
                $esperados[] = $ticket->id;
            }
        }

        $this->correr('10:15');

        $avisados = $this->tickets_avisados();
        sort($avisados);
        $this->assertSame($esperados, $avisados);
    }

    public function test_el_no_reply_de_martin_no_silencia()
    {
        $ticket = $this->crear_ticket();
        $mensaje = $this->del_usuario($ticket);
        SupportCodexCase::create([
            'support_ticket_id' => $ticket->id, 'state' => 'ready',
            'no_reply_message_id' => $mensaje->id, 'handled_message_id' => $mensaje->id,
            'no_reply_reason' => 'No necesita respuesta',
        ]);

        $this->correr('10:15');

        $this->assertSame([$ticket->id], $this->tickets_avisados());
    }

    /**
     * Una respuesta que se cae DESPUÉS del aviso deja al usuario sin contestar: avisa de nuevo, una sola
     * vez por respuesta caída.
     */
    public function test_una_respuesta_que_falla_despues_habilita_un_aviso_nuevo()
    {
        $fallas = [
            '10' => ['whatsapp_delivery_status' => 'fallido'],
            '12' => ['remote_delivery_status' => 'not_received'],
        ];
        foreach ($fallas as $hora => $falla) {
            $this->reloj($hora . ':00');
            $ticket = $this->crear_ticket();
            $this->del_usuario($ticket);
            $antes = count($this->sender->plantillas);
            $this->correr($hora . ':15');
            $this->assertCount($antes + 1, $this->sender->plantillas);

            $this->reloj($hora . ':20');
            $respuesta = $this->de_soporte($ticket);
            $this->correr($hora . ':25');
            $this->assertCount($antes + 1, $this->sender->plantillas);

            $this->reloj($hora . ':30');
            $respuesta->update($falla);
            $this->correr($hora . ':31');
            $this->assertCount($antes + 2, $this->sender->plantillas, json_encode($falla));
            $this->correr($hora . ':32');
            $this->correr($hora . ':45');
            $this->assertCount($antes + 2, $this->sender->plantillas, 'ráfaga: ' . json_encode($falla));

            /* Otra respuesta que también se cae vuelve a avisar, una vez. */
            $this->reloj($hora . ':46');
            $this->de_soporte($ticket, 'Reintento.')->update($falla);
            /* Más de 10 minutos después: un `not_received` más nuevo que eso todavía se está entregando. */
            $this->correr($hora . ':57');
            $this->correr($hora . ':58');
            $this->assertCount($antes + 3, $this->sender->plantillas, json_encode($falla));
        }
    }

    /**
     * `not_received` es también el estado inicial de toda respuesta del panel: en curso no es caída.
     */
    public function test_una_respuesta_en_curso_que_despues_se_entrega_no_avisa_de_nuevo()
    {
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);
        $this->correr('10:15');

        $this->reloj('10:20');
        $respuesta = $this->de_soporte($ticket, 'Ya lo revisamos.', ['remote_delivery_status' => 'not_received']);
        $this->correr('10:21');
        $this->reloj('10:22');
        $respuesta->update(['remote_delivery_status' => null]);
        $this->correr('10:23');
        $this->correr('10:45');

        $this->assertCount(1, $this->sender->plantillas);

        /* Si además Meta la rechaza más tarde, ahí sí: un aviso. */
        $this->reloj('10:50');
        $respuesta->update(['whatsapp_delivery_status' => 'fallido']);
        $this->correr('10:51');
        $this->correr('10:52');
        $this->correr('11:20');

        $this->assertCount(2, $this->sender->plantillas);
    }

    public function test_una_respuesta_caida_en_otro_ticket_reabre_el_cerrado()
    {
        $client  = $this->crear_cliente();
        $cerrado = $this->crear_ticket(['client_id' => $client->id, 'status' => 'closed', 'closed_at' => now()]);
        $this->del_usuario($cerrado);
        $this->correr('10:15');
        $this->assertCount(1, $this->sender->plantillas);

        $this->reloj('10:20');
        $respuesta = $this->de_soporte($this->crear_ticket(['client_id' => $client->id]));
        $this->correr('10:25');
        $this->assertCount(1, $this->sender->plantillas);

        $this->reloj('10:30');
        $respuesta->update(['whatsapp_delivery_status' => 'fallido']);
        $this->correr('10:31');
        $this->correr('10:32');
        $this->correr('11:00');

        $this->assertSame([$cerrado->id, $cerrado->id], $this->tickets_avisados());
    }

    public function test_la_pregunta_previa_mira_todas_las_respuestas_desde_el_mensaje_anterior()
    {
        /* Martín parte la respuesta: la pregunta no está en la última fila. */
        $partida = $this->crear_ticket();
        $this->del_usuario($partida, 'Consulta');
        $this->de_soporte($partida, '¿Lo actualizo hoy?');
        $this->de_soporte($partida, 'Avisame y lo hago.');
        $this->del_usuario($partida, 'dale');

        /* La pregunta es anterior al mensaje previo del usuario: ya fue contestada. */
        $contestada = $this->crear_ticket();
        $this->de_soporte($contestada, '¿Lo actualizo hoy?');
        $this->del_usuario($contestada, 'sí, por favor');
        $this->de_soporte($contestada, 'Listo, actualizado.');
        $this->del_usuario($contestada, 'dale');

        $this->correr('10:15');

        $this->assertSame([$partida->id], $this->tickets_avisados());
    }

    public function test_una_respuesta_sin_texto_cuenta_como_pregunta()
    {
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket, 'Consulta');
        $this->de_soporte($ticket, 'Te cuento.');
        $this->de_soporte($ticket, '', ['body' => null, 'kind' => 'audio']);
        $this->del_usuario($ticket, 'dale');

        $this->correr('10:15');

        $this->assertSame([$ticket->id], $this->tickets_avisados());
    }

    /* ==================================================================================
     * CA8 a CA11: horario, activación, exclusiones y cortesías
     * ================================================================================== */

    public function test_de_noche_espera_hasta_las_siete()
    {
        $this->reloj('00:15');
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);

        $this->correr('00:30');
        $this->correr('06:59');
        $this->assertCount(0, $this->sender->plantillas);
        $this->assertCount(0, $this->push::$sent);
        Mail::assertNothingSent();

        $this->correr('07:00');
        $this->assertCount(1, $this->sender->plantillas);
        $this->assertStringContainsString('lleva 6 h 45 min sin respuesta', $this->sender->plantillas[0]['variables'][1]);

        /* Antes de la medianoche sale normal. */
        $this->reloj('23:44');
        $otro = $this->crear_ticket();
        $this->del_usuario($otro);
        $this->correr('23:59');
        $this->assertCount(2, $this->sender->plantillas);
    }

    public function test_sin_avisos_retroactivos()
    {
        $viejo = $this->crear_ticket();
        $mensaje = $this->del_usuario($viejo);
        AdminSetting::where('key', self::CLAVE_ACTIVACION)->delete();

        $this->correr('10:30');
        $this->assertCount(0, $this->sender->plantillas);
        $this->assertSame((int) $mensaje->id, (int) AdminSetting::get(self::CLAVE_ACTIVACION));

        $nuevo = $this->crear_ticket();
        $this->del_usuario($nuevo);
        $this->correr('10:45');

        $this->assertSame([$nuevo->id], $this->tickets_avisados());
    }

    public function test_apagado_no_avisa()
    {
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);
        AdminSetting::set(self::CLAVE_ENCENDIDO, '0');

        $this->correr('10:30');

        $this->assertCount(0, $this->sender->plantillas);
        $this->assertNull(AdminSetting::get(self::CLAVE_ACTIVACION));

        /* Al reencender arranca de cero: lo viejo no se avisa. */
        AdminSetting::set(self::CLAVE_ENCENDIDO, '1');
        $this->correr('10:31');
        $this->correr('10:50');
        $this->assertCount(0, $this->sender->plantillas);
    }

    public function test_excluye_clientes_de_ensayo()
    {
        $ensayo = $this->crear_ticket(['client_id' => $this->crear_cliente(true)->id]);
        $comun = $this->crear_ticket();
        $this->del_usuario($ensayo);
        $this->del_usuario($comun);

        $this->correr('10:15');

        $this->assertSame([$comun->id], $this->tickets_avisados());
    }

    public function test_cortesia_con_y_sin_pregunta_previa()
    {
        /* [respuesta previa o null, mensaje del usuario, extra del mensaje, debe avisar] */
        $casos = [
            ['Ya quedó.', 'gracias', [], false],
            ['Ya quedó.', 'Ok, muchas gracias Lucas!', [], false],
            ['Ya quedó.', 'listo', [], false],
            ['Ya quedó.', '👍🏽', [], false],
            ['¿Lo actualizo hoy?', 'dale', [], true],
            ['¿Lo actualizo hoy?', '👍', [], true],
            ['Ya quedó.', 'Gracias, pero sigue igual', [], true],
            ['Ya quedó.', 'sí', [], true],
            ['Ya quedó.', 'ok?', [], true],
            ['Ya quedó.', 'gracias', ['kind' => 'sticker'], true],
            [null, 'ok', [], true],
        ];
        $esperados = [];
        foreach ($casos as $caso) {
            $this->reloj('10:00');
            $ticket = $this->crear_ticket();
            if ($caso[0] !== null) {
                $this->del_usuario($ticket, 'Consulta');
                $this->reloj('10:02');
                $this->de_soporte($ticket, $caso[0]);
            }
            $this->reloj('10:05');
            $this->del_usuario($ticket, $caso[1], $caso[2]);
            if ($caso[3]) {
                $esperados[] = $ticket->id;
            }
        }

        /* «Gracias» en un ticket nuevo, después de una respuesta en el ticket ya cerrado. */
        $this->reloj('10:00');
        $client = $this->crear_cliente();
        $cerrado = $this->crear_ticket(['client_id' => $client->id, 'status' => 'closed', 'closed_at' => now()]);
        $this->de_soporte($cerrado, 'Ya quedó.');
        $this->reloj('10:05');
        $this->del_usuario($this->crear_ticket(['client_id' => $client->id]), 'Gracias');

        $this->correr('10:25');

        $avisados = $this->tickets_avisados();
        sort($avisados);
        $this->assertSame($esperados, $avisados);
    }

    public function test_la_espera_arranca_en_el_primer_mensaje_que_no_es_cortesia()
    {
        $ticket = $this->crear_ticket();
        $this->de_soporte($ticket, 'Ya quedó.');
        $this->del_usuario($ticket, 'gracias');
        $this->reloj('10:20');
        $this->del_usuario($ticket, 'no me anda');

        $this->correr('10:34');
        $this->assertCount(0, $this->sender->plantillas);
        $this->correr('10:35');
        $this->assertCount(1, $this->sender->plantillas);
    }

    /* ==================================================================================
     * CA12 y CA13: el WhatsApp no sale
     * ================================================================================== */

    public function test_whatsapp_rechazado_manda_correo_y_reintenta()
    {
        $this->sender->rechazar = true;
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);

        $this->correr('10:15');
        $this->assertCount(1, $this->sender->plantillas);
        Mail::assertSent(ComercioCityMail::class, 1);
        $this->assertNull($this->fila($ticket)->notified_at);
        $this->assertSame(self::DIA . ' 10:20:00', $this->fila($ticket)->next_attempt_at);

        $this->correr('10:19');
        $this->assertCount(1, $this->sender->plantillas);
        $this->correr('10:20');
        $this->assertCount(2, $this->sender->plantillas);
        $this->assertSame(self::DIA . ' 10:30:00', $this->fila($ticket)->next_attempt_at);

        $this->sender->rechazar = false;
        $this->correr('10:30');
        $this->correr('10:45');
        $this->assertCount(3, $this->sender->plantillas);
        $this->assertNotNull($this->fila($ticket)->notified_at);
        $this->assertSame('whatsapp', $this->fila($ticket)->channel);
        Mail::assertSent(ComercioCityMail::class, 1);
        $this->assertCount(1, $this->push::$sent);

        /* Si responden entre medio, no reintenta. */
        $this->sender->rechazar = true;
        $this->reloj('11:00');
        $otro = $this->crear_ticket();
        $this->del_usuario($otro);
        $this->correr('11:15');
        $this->reloj('11:17');
        $this->de_soporte($otro);
        $this->correr('11:20');
        $this->assertCount(4, $this->sender->plantillas);
    }

    public function test_sin_suscritos_manda_correo()
    {
        $this->suscrito->notify_support_escalation_whatsapp = false;
        $this->suscrito->save();
        $this->crear_admin('responsable', ['is_default_support_owner' => true]);
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);

        $this->correr('10:15');
        $this->correr('10:16');

        $this->assertCount(0, $this->sender->plantillas);
        Mail::assertSent(ComercioCityMail::class, 1);
    }

    public function test_rechazo_posterior_de_meta_manda_correo()
    {
        WhatsappConfig::query()->update(['is_active' => false]);
        $config                  = new WhatsappConfig();
        $config->kapso_api_key   = 'clave-de-prueba';
        $config->phone_number_id = '1234567890';
        $config->webhook_secret  = self::SECRETO;
        $config->is_active       = true;
        $config->test_mode       = false;
        $config->save();

        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);
        $this->correr('10:15');
        Mail::assertNothingSent();

        $this->estado_fallido($this->sender->prefijo . '1')->assertStatus(200);
        $this->assertNull($this->fila($ticket)->notified_at);
        $this->assertNotNull($this->fila($ticket)->whatsapp_failed_at);

        $this->correr('10:16');
        $this->correr('10:40');

        Mail::assertSent(ComercioCityMail::class, 1);
        $this->assertSame('email', $this->fila($ticket)->channel);
        $this->assertNotNull($this->fila($ticket)->notified_at);
        $this->assertCount(1, $this->sender->plantillas);

        /* Un wamid que no es de nadie se sigue ignorando. */
        $this->estado_fallido('wamid.desconocido.' . Str::random(8))->assertStatus(200);
    }

    /**
     * Pega al webhook real de Kapso con un estado «fallido» firmado.
     *
     * @param string $wamid
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function estado_fallido(string $wamid)
    {
        $body = json_encode(['event' => 'whatsapp.message.failed', 'message' => ['id' => $wamid]]);

        return $this->call('POST', '/api/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_X_KAPSO_SIGNATURE' => hash_hmac('sha256', $body, self::SECRETO),
        ], $body);
    }

    /* ==================================================================================
     * CA14, CA16, CA17 y CA18
     * ================================================================================== */

    public function test_umbral_y_plantilla_configurables()
    {
        AdminSetting::set(self::CLAVE_MINUTOS, '30');
        AdminSetting::set('support_escalation_template_name', 'plantilla_propia');
        $ticket = $this->crear_ticket();
        $this->del_usuario($ticket);

        $this->correr('10:15');
        $this->assertCount(0, $this->sender->plantillas);
        $this->correr('10:30');
        $this->assertSame('plantilla_propia', $this->sender->plantillas[0]['template_name']);

        foreach (['0', 'texto'] as $valor) {
            AdminSetting::set(self::CLAVE_MINUTOS, $valor);
            $this->reloj('11:00');
            $otro = $this->crear_ticket();
            $this->del_usuario($otro);
            $antes = count($this->sender->plantillas);
            $this->correr('11:14');
            $this->assertCount($antes, $this->sender->plantillas);
            $this->correr('11:15');
            $this->assertCount($antes + 1, $this->sender->plantillas);
        }
    }

    public function test_texto_del_aviso()
    {
        $con_clave = $this->crear_ticket();
        $this->del_usuario($con_clave, "Mi contraseña es hunter2.\nNo puedo entrar al sistema.");
        $audio = $this->crear_ticket();
        $this->del_usuario($audio, null, ['kind' => 'audio']);

        $this->correr('10:15');

        $textos = [];
        foreach ($this->sender->plantillas as $plantilla) {
            preg_match('/ticket_id=(\d+)$/', $plantilla['variables'][2], $coincidencia);
            $textos[(int) $coincidencia[1]] = $plantilla['variables'][1];
        }
        $this->assertStringNotContainsString('hunter2', $textos[$con_clave->id]);
        $this->assertStringContainsString('No puedo entrar al sistema', $textos[$con_clave->id]);
        $this->assertStringNotContainsString("\n", $textos[$con_clave->id]);
        $this->assertStringContainsString('mandó un archivo o un audio', $textos[$audio->id]);
        foreach ($this->push::$sent as $push) {
            $this->assertStringNotContainsString('hunter2', $push['body']);
        }
    }

    public function test_probar_el_canal()
    {
        $this->crear_admin('segundo', ['phone_number' => '+5493410000002', 'notify_support_escalation_whatsapp' => true]);
        $filas = DB::table('support_unanswered_alerts')->count();

        $salida = $this->correr('03:00', ['--probar' => true]);
        $this->assertCount(2, $this->sender->plantillas);
        $this->assertStringContainsString('aceptado', $salida);

        $this->sender->rechazar = true;
        $salida = $this->correr(null, ['--probar' => true]);
        $this->assertStringContainsString('rechazado', $salida);
        $this->assertStringContainsString('plantilla rechazada de prueba', $salida);

        $this->assertSame($filas, DB::table('support_unanswered_alerts')->count());
    }

    public function test_programacion_del_comando()
    {
        $eventos = array_values(array_filter($this->app->make(Schedule::class)->events(), function ($evento) {
            return strpos((string) $evento->command, 'support:notify-unanswered') !== false;
        }));

        $this->assertCount(1, $eventos);
        $this->assertSame('* * * * *', $eventos[0]->expression);
        $this->assertTrue($eventos[0]->runInBackground);
        $this->assertTrue($eventos[0]->withoutOverlapping);
        $this->assertStringStartsWith('exec 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&-; ', $eventos[0]->command);
    }
}
