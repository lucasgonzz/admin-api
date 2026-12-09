<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Models\Client;
use App\Models\FollowupTemplate;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Services\WhatsappSendService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\LeadsReferidosCompromisos\BaseDeReferidosYCompromisos;

/**
 * Base común de los tests de la misión entrega-real-compromisos (1/12/2026).
 *
 * El defecto que se corrige: el sistema daba por «entregado» (y por «ejecutado» el compromiso) todo lo que la API de
 * WhatsApp ACEPTABA, aunque Meta después lo rechazara (131042: problema de pago de la cuenta). Estos tests fijan:
 * aceptado != entregado, el webhook de estado idempotente y tardío, el motivo de Meta guardado, la alerta de fallos
 * seguidos, los interruptores que no se saltan, el reintento seguro y el carril auditable de corrección (etapa A), y el
 * igual criterio para el hilo de soporte y los hitos de la prueba (etapa B).
 *
 * Extiende `BaseDeReferidosYCompromisos` SIN modificarla (reloj, HTTP cerrado, tablero de Juan, comando del motor) y suma:
 *  - Un espía de `WhatsappSendService` que además puede RECHAZAR el envío (sin wamid y con `last_send_error`), para el
 *    caso «la API rechazó la plantilla».
 *  - El webhook de Kapso firmado, con la forma real del fallo (`message.kapso.statuses[0].errors[0]`) y la de la doc.
 *  - Armado de un compromiso `escribir` vencido, con ventana abierta o cerrada, y de un compromiso que quedó en `revisar`.
 *  - Mensajes con wamid de leads y de soporte, para los tests de alerta.
 *
 * 🔴 Datos sintéticos: ningún dato real. El lead es «Lead de prueba», los wamid son `wamid.PRUEBA…` y los
 * teléfonos `+54935111xxxxx`. NO se usa el helper de lead con nombre real de la base padre (CA17).
 *
 * 🔴 Las columnas y claves nuevas (`entrega`, `esperando_desde`, `escribe_lucas`, `intentos_de_envio`…) se leen con
 * `?? null` desde la fila de `DB::table`: así, mientras la migración no exista, el test falla por la ASERCIÓN de
 * comportamiento y no por una propiedad indefinida.
 *
 * No termina en `Test.php` a propósito, así PHPUnit no lo corre como suite.
 */
abstract class BaseDeEntregaReal extends BaseDeReferidosYCompromisos
{
    /** El viernes a las 10:00: la hora de los compromisos de estos tests. */
    const VIERNES = '2026-11-27 10:00';

    /** Treinta segundos después de las 10:00 del viernes: la hora ya llegó. */
    const VIERNES_YA = '2026-11-27 10:00:30';

    /** Código de Meta del problema de pago de la cuenta (el caso real). */
    const CODIGO_DE_CUENTA = 131042;

    /** Título del error de Meta de ese código, tal cual lo manda Kapso. */
    const TITULO_DE_CUENTA = 'Business eligibility payment issue';

    /** Cuerpo de un envío válido de los de Martín, sin cifras, links ni nombres propios. */
    const TEXTO_DE_MARTIN = 'Hola, te escribo como quedamos para retomar lo del local y la carga doble que te cansaba. ¿Pudiste mirar cómo lo vas a probar?';

    /**
     * Martes 24/11 a las 12:00, motor prendido y los interruptores que pueden interferir EXPLÍCITOS (la base de testing
     * puede traer otros valores): sin aprobación apagado y política de agenda apagada. Cada test prende lo que necesita.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::set('lead_mensajes_sin_aprobacion', '0');
        AdminSetting::set('lead_agenda_demo_automatica_condicional', '0');
        AdminSetting::set('lead_compromisos_envio_automatico', '0');

        $this->ir_a('2026-11-24 12:00:00');
        $this->prender_el_motor();
    }

    // ------------------------------------------------------------------------------------------
    // Espía de WhatsApp que puede rechazar
    // ------------------------------------------------------------------------------------------

    /**
     * Igual que el de la base padre (anota cada plantilla y cada texto y no sale nada de la máquina), pero con
     * `rechazar_con`: si tiene un texto, el envío «falla» (devuelve null y deja ese texto en `last_send_error`), como
     * cuando la API de Meta contesta HTTP 422.
     *
     * @return object El espía (`plantillas`, `textos` y `rechazar_con`).
     */
    protected function espiar_envios_de_whatsapp()
    {
        $espia = new class extends WhatsappSendService {
            /** @var array<int, array<string, mixed>> Plantillas pedidas, en orden. */
            public $plantillas = [];

            /** @var array<int, array<string, string>> Textos pedidos, en orden. */
            public $textos = [];

            /** @var string|null Si tiene texto, el envío se rechaza con ese motivo (sin wamid). */
            public $rechazar_con = null;

            public function send_template(string $to, string $template_name, array $variables = [], string $language_code = 'es_AR', ?string $context = null): ?string
            {
                $this->plantillas[] = ['to' => $to, 'template' => $template_name, 'variables' => $variables, 'language' => $language_code];
                if ($this->rechazar_con !== null) {
                    $this->last_send_error = $this->rechazar_con;

                    return null;
                }
                $this->last_send_error = null;

                return 'wamid.PRUEBA.plantilla.' . bin2hex(random_bytes(6));
            }

            public function send_text(string $to, string $body, ?string $context = null, bool $skip_failure_notification = false): ?string
            {
                $this->textos[] = ['to' => $to, 'body' => $body];
                if ($this->rechazar_con !== null) {
                    $this->last_send_error = $this->rechazar_con;

                    return null;
                }
                $this->last_send_error = null;

                return 'wamid.PRUEBA.texto.' . bin2hex(random_bytes(6));
            }

            public function last_send_was_transient(): bool
            {
                return false;
            }
        };

        $this->app->instance(WhatsappSendService::class, $espia);

        return $espia;
    }

    /**
     * Cuántas cosas salieron por WhatsApp (plantillas + textos) según el espía.
     *
     * @return int
     */
    protected function total_de_envios(): int
    {
        return count($this->envios->plantillas) + count($this->envios->textos);
    }

    // ------------------------------------------------------------------------------------------
    // El webhook de estados de Kapso
    // ------------------------------------------------------------------------------------------

    /**
     * Las entradas de `message.kapso.statuses` de un fallo, con la forma pedida.
     *
     * - `ro`: la forma REAL medida en el log de producción: `statuses[0]` ya es el `failed` y trae
     *   `errors[0] = {code, title, href, …}`. El `href` lleva el id del negocio de Meta: NO se tiene que guardar.
     * - `doc`: la forma de la documentación de Kapso: historial cronológico, `statuses[0]` = sent (sin errores) y
     *   `statuses[1]` = failed con el error. El motivo hay que tomarlo del ÚLTIMO status con errores.
     *
     * @param string $wamid  wamid del mensaje.
     * @param int    $codigo Código de Meta.
     * @param string $forma  `ro` o `doc`.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function statuses_de_fallo(string $wamid, int $codigo, string $forma = 'ro'): array
    {
        $titulo = $forma === 'doc' ? 'Re-engagement message' : self::TITULO_DE_CUENTA;
        $error  = [
            'code'       => $codigo,
            'title'      => $titulo,
            'href'       => 'https://business.facebook.com/billing_hub/payment_settings/?business_id=999&asset_id=888',
            'error_data' => ['details' => 'Detalle sintético del rechazo de la cuenta de prueba.'],
        ];

        $fallido = ['id' => $wamid, 'status' => 'failed', 'timestamp' => '1764590000', 'errors' => [$error]];

        if ($forma === 'doc') {
            return [
                ['id' => $wamid, 'status' => 'sent', 'timestamp' => '1764589990'],
                $fallido,
            ];
        }

        return [$fallido];
    }

    /**
     * Pega al webhook real de Kapso un evento de estado firmado.
     *
     * @param string                         $evento   `whatsapp.message.delivered`, `.read`, `.failed` o `.sent`.
     * @param string                         $wamid    wamid del mensaje saliente.
     * @param array<int, array<string, mixed>>|null $statuses `message.kapso.statuses` (null = el payload mínimo, sin errores).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function estado_de_entrega(string $evento, string $wamid, ?array $statuses = null)
    {
        $mensaje = ['id' => $wamid, 'type' => 'template'];
        if ($statuses !== null) {
            $mensaje['kapso'] = ['origin' => 'cloud_api', 'status' => 'failed', 'statuses' => $statuses];
        }

        $cuerpo = json_encode(['event' => $evento, 'message' => $mensaje]);

        return $this->call('POST', '/api/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_X_KAPSO_SIGNATURE' => hash_hmac('sha256', $cuerpo, self::$SECRETO_DEL_FLUJO),
        ], $cuerpo);
    }

    /**
     * Atajo: Meta dice que el mensaje se entregó.
     *
     * @param string $wamid
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function entregado(string $wamid)
    {
        return $this->estado_de_entrega('whatsapp.message.delivered', $wamid)->assertStatus(200);
    }

    /**
     * Atajo: Meta dice que el mensaje se leyó.
     *
     * @param string $wamid
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function leido(string $wamid)
    {
        return $this->estado_de_entrega('whatsapp.message.read', $wamid)->assertStatus(200);
    }

    /**
     * Atajo: Meta dice que el mensaje falló, con la forma real del payload y el código dado.
     *
     * @param string $wamid
     * @param int    $codigo
     * @param string $forma `ro` o `doc`.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    protected function fallido(string $wamid, int $codigo = self::CODIGO_DE_CUENTA, string $forma = 'ro')
    {
        return $this->estado_de_entrega('whatsapp.message.failed', $wamid, $this->statuses_de_fallo($wamid, $codigo, $forma))->assertStatus(200);
    }

    /**
     * Mueve el reloj a tantos minutos después de la hora en que salió el mensaje del compromiso (viernes 10:00:30).
     *
     * @param int $minutos
     *
     * @return void
     */
    protected function pasar_minutos_desde_el_envio(int $minutos): void
    {
        $this->ir_a(Carbon::parse(self::VIERNES_YA, self::$ZONA_DEL_TABLERO)->addMinutes($minutos)->format('Y-m-d H:i:s'));
    }

    // ------------------------------------------------------------------------------------------
    // Fixtures de compromisos
    // ------------------------------------------------------------------------------------------

    /**
     * Un lead conversando, sin ningún dato real: «Lead de prueba», teléfono sintético único.
     *
     * @param array<string, mixed> $atributos Pisan los defaults.
     *
     * @return Lead
     */
    protected function lead_de_prueba(array $atributos = []): Lead
    {
        return $this->crear_lead_del_tablero('contactado', array_merge([
            'contact_name' => 'Lead de prueba',
            'company_name' => 'Negocio de prueba',
            'phone'        => '+54935111' . random_int(10000, 99999),
        ], $atributos));
    }

    /**
     * Registra la plantilla de los compromisos (`cc_coord_dia_acordado`) aprobada por Meta.
     *
     * @return FollowupTemplate
     */
    protected function plantilla_de_compromiso(): FollowupTemplate
    {
        return FollowupTemplate::create([
            'template_name' => 'cc_coord_dia_acordado', 'estado' => 'manual_compromiso', 'dia_numero' => 1, 'language_code' => 'es_AR',
            'body_template' => 'Hola {{1}}! Quedamos en que hoy retomábamos lo que hablamos. ¿Te parece que lo vemos ahora?',
            'activa' => true, 'meta_status' => 'APPROVED',
        ]);
    }

    /**
     * Deja armado un compromiso `escribir` para el viernes 27/11 a las 10:00: el jueves 26/11 a las 12:00 el lead habló
     * (ventana abierta: a las 11:30 del mismo jueves; cerrada: el martes anterior). El reloj queda en el jueves.
     *
     * @param bool                 $ventana_abierta Si el último mensaje del lead es de menos de 24 h antes de la hora.
     * @param array<string, mixed> $cuerpo          Pisa el cuerpo del alta del compromiso por el panel.
     * @param array<string, mixed> $atributos_lead  Pisan los datos del lead.
     *
     * @return array{0: Lead, 1: object} El lead y la fila del compromiso.
     */
    protected function armar_un_escribir(bool $ventana_abierta = true, array $cuerpo = [], array $atributos_lead = []): array
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_prueba($atributos_lead);
        $this->entrante_a_las(
            $lead,
            'Mirá, lo hablo con mi socio y mañana te escribo yo.',
            $ventana_abierta ? '2026-11-26 11:30:00' : '2026-11-24 11:00:00'
        );

        $fila = $this->crear_compromiso_por_el_panel($lead, array_merge([
            'vence_at' => self::VIERNES, 'accion' => 'escribir', 'resumen' => 'Retomar lo del local y la carga doble.', 'cita_del_lead' => 'mañana te escribo yo',
        ], $cuerpo));

        return [$lead->fresh(), $fila];
    }

    /**
     * Mueve el reloj a la hora del compromiso y corre una vez el comando del motor.
     *
     * @param string $momento Por defecto, el viernes a las 10:00:30.
     *
     * @return void
     */
    protected function llegar_la_hora(string $momento = self::VIERNES_YA): void
    {
        $this->ir_a($momento);
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());
    }

    /**
     * Arma un compromiso `escribir` y lo deja salir: envío automático prendido, la IA (o la plantilla) lista y la hora
     * llegada. Es el escenario base de los tests de entrega: la API ACEPTÓ el mensaje (hay wamid) y falta que Meta diga
     * si lo entregó.
     *
     * @param bool                 $ventana_abierta Ventana de 24 h abierta (sale texto) o cerrada (sale la plantilla).
     * @param array<string, mixed> $cuerpo          Pisa el cuerpo del compromiso.
     *
     * @return array{0: Lead, 1: object, 2: LeadMessage|null} Lead, fila del compromiso (releída) y el mensaje del motor.
     */
    protected function dejar_salir_el_compromiso(bool $ventana_abierta = true, array $cuerpo = []): array
    {
        $this->prender_el_motor(['envio_automatico' => true]);
        $this->plantilla_de_compromiso();
        list($lead, $fila) = $this->armar_un_escribir($ventana_abierta, $cuerpo);
        $this->fakear_la_ia_de_compromisos($ventana_abierta ? [self::TEXTO_DE_MARTIN] : []);

        $this->llegar_la_hora();

        return [$lead, $this->compromiso((int) $fila->id), $this->mensajes_del_motor($lead)->first()];
    }

    /**
     * Deja un compromiso en `revisar` por un fallo de Meta: sale por plantilla (ventana cerrada), Meta dice `failed` con el
     * código dado y se afirma la precondición (si no quedó en `revisar` el test falla ACÁ, por el comportamiento).
     *
     * @param int $codigo Código de Meta del fallo.
     *
     * @return array{0: Lead, 1: int, 2: LeadMessage} Lead, id del compromiso y el mensaje que falló.
     */
    protected function compromiso_en_revisar_por(int $codigo = self::CODIGO_DE_CUENTA): array
    {
        list($lead, $fila, $mensaje) = $this->dejar_salir_el_compromiso(false);
        $this->assertNotNull($mensaje, 'Precondición: el compromiso dejó su mensaje.');

        $this->fallido((string) $mensaje->whatsapp_message_id, $codigo);

        $this->assertSame('revisar', $this->compromiso((int) $fila->id)->status, 'Precondición: un fallo de Meta deja el compromiso para revisar, no ejecutado.');

        return [$lead, (int) $fila->id, $mensaje->fresh()];
    }

    // ------------------------------------------------------------------------------------------
    // Fixtures de mensajes con wamid (para la alerta y para soporte)
    // ------------------------------------------------------------------------------------------

    /**
     * Un mensaje saliente de un lead, ya enviado y con wamid, sin compromiso (para los tests de alerta).
     *
     * @return LeadMessage
     */
    protected function mensaje_de_lead_con_wamid(): LeadMessage
    {
        $lead = $this->lead_de_prueba();

        return LeadMessage::query()->find($this->mensaje_de_sistema($lead, 'Mensaje de prueba para la alerta.')->id);
    }

    /**
     * Un mensaje saliente del hilo de soporte, ya enviado y con wamid.
     *
     * @return SupportMessage
     */
    protected function mensaje_de_soporte_con_wamid(): SupportMessage
    {
        $client            = new Client();
        $client->name      = 'Distribuidora de prueba';
        $client->phone     = '+54935111' . random_int(10000, 99999);
        $client->is_active = true;
        $client->save();

        $ticket = SupportTicket::create([
            'client_id'      => $client->id,
            'client_user_id' => 0,
            'status'         => 'open',
            'source'         => 'whatsapp',
            'whatsapp_phone' => $client->phone,
            'opened_at'      => now(),
        ]);

        return SupportMessage::create([
            'support_ticket_id'   => $ticket->id,
            'sender_type'         => 'admin',
            'kind'                => 'text',
            'body'                => 'Hola, ya lo revisamos',
            'whatsapp_message_id' => 'wamid.PRUEBA.soporte.' . random_int(100000, 999999),
        ]);
    }

    // ------------------------------------------------------------------------------------------
    // Lecturas
    // ------------------------------------------------------------------------------------------

    /**
     * Las tareas de alerta de Meta de un código (`created_via = alerta_meta_<codigo>`).
     *
     * @param int $codigo
     *
     * @return \Illuminate\Support\Collection
     */
    protected function alertas_de_meta(int $codigo = self::CODIGO_DE_CUENTA)
    {
        return AdminTask::query()->where('created_via', 'alerta_meta_' . $codigo)->orderBy('id')->get();
    }

    /**
     * Cuántos fallos de entrega quedaron registrados (tabla `whatsapp_fallos_de_entrega`). Falla con un mensaje claro si
     * la tabla todavía no existe.
     *
     * @param array<string, mixed> $filtros Columna => valor.
     *
     * @return int
     */
    protected function fallos_registrados(array $filtros = []): int
    {
        $this->assertTrue(Schema::hasTable('whatsapp_fallos_de_entrega'), 'Falta la tabla whatsapp_fallos_de_entrega (registro de fallos de entrega).');

        return DB::table('whatsapp_fallos_de_entrega')->where($filtros)->count();
    }

    /**
     * Las filas de `correcciones_auditadas`, en orden. Falla con un mensaje claro si la tabla todavía no existe.
     *
     * @param string|null $objeto `lead_compromiso` o `prueba_envio` (null = todas).
     *
     * @return \Illuminate\Support\Collection
     */
    protected function correcciones_auditadas(?string $objeto = null)
    {
        $this->assertTrue(Schema::hasTable('correcciones_auditadas'), 'Falta la tabla correcciones_auditadas (carril auditable de corrección).');

        $consulta = DB::table('correcciones_auditadas')->orderBy('id');
        if ($objeto !== null) {
            $consulta->where('objeto', $objeto);
        }

        return $consulta->get();
    }

    /**
     * Cabeceras de las rutas `claude/*`.
     *
     * @return array<string, string>
     */
    protected function cabeceras_de_claude(): array
    {
        return ['X-Claude-Task-Key' => self::CLAVE_DE_CLAUDE, 'Accept' => 'application/json'];
    }

    /**
     * Un valor de la fila de un compromiso que puede no existir todavía (columna de la migración nueva): null si falta.
     *
     * @param object $fila
     * @param string $columna
     *
     * @return mixed
     */
    protected function columna($fila, string $columna)
    {
        return isset($fila->{$columna}) ? $fila->{$columna} : null;
    }
}
