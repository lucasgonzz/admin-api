<?php

namespace Tests\Feature\PruebaYReunion;

use App\Jobs\SendLeadPresentationMessageJob;
use App\Models\Admin;
use App\Models\AdminCalendarConnection;
use App\Models\AdminSetting;
use App\Models\FollowupTemplate;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Models\LeadScheduledMessage;
use App\Models\TrialInstance;
use App\Services\LeadAiService;
use App\Services\LeadFlujoEntradaService;
use App\Services\PruebaPlantillasService;
use Carbon\Carbon;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\Feature\FlujoLead\ArmadoDelFlujoDeEntrada;

/**
 * Armado común de los tests de aceptación de la misión embudo-prueba-y-reunion-lucas (modo «prueba y reunión», PyR).
 *
 * No es un test (el nombre no termina en `Test`): lo usan por `use` los tests de esta carpeta. Es un trait, no una clase
 * base, porque algunos tests extienden la base de la prueba gratuita y otros `TestCase`.
 *
 * Qué deja resuelto, encima del armado del flujo de entrada (`ArmadoDelFlujoDeEntrada`):
 *  - El reloj fijo en un martes 11:00 de Argentina (2026-12-01), el flujo de entrada prendido y el modo PyR prendido
 *    o apagado, con los textos y claves de la misión en blanco (rigen los defaults).
 *  - La «charla antes de la demo» PRENDIDA por default (clave '1'): el diseño dice que el modo PyR la reemplaza aunque
 *    su clave siga en '1', y los tests de aceptación prueban justo eso.
 *  - Un Google Calendar simulado (token, freeBusy y alta de evento con Meet) con un único `Http::fake` propio, que además
 *    atiende a la IA simulada del trait de flujo (los stubs de Laravel se acumulan y gana el primero que responde).
 *  - Los helpers de pasos programados, espía de envíos y despacho del embudo.
 *
 * 🔴 Todas las claves de `admin_settings`, clases nuevas y textos de la misión van como LITERALES: las constantes de
 * producción todavía no existen y un test que muere por una constante faltante falla por el motivo equivocado (son las
 * del PLAN §2: si la implementación las nombra distinto, el test lo marca).
 */
trait BaseDePruebaYReunion
{
    use ArmadoDelFlujoDeEntrada;

    /** @var string Clave del interruptor del modo PyR (PLAN §2.0). */
    protected static $KEY_PYR = 'lead_whatsapp_prueba_y_reunion_activa';

    /** @var string Clave del interruptor de la charla (la de siempre). */
    protected static $KEY_CHARLA_PYR = 'lead_whatsapp_charla_antes_de_la_demo_activa';

    /** @var string Calendario de Google de la reunión (id con `@` y puntos, como los reales). */
    protected static $CALENDARIO_DE_LUCAS = 'agenda-lucas@group.calendar.google.com';

    /** @var string Link de Meet que devuelve el Google simulado. */
    protected static $MEET_DE_PRUEBA = 'https://meet.google.com/abc-defg-hij';

    /** @var array<int, array{0: string, 1: string}> Rangos ocupados (ISO 8601) que devuelve el freeBusy simulado. */
    protected $ocupados_de_google = [];

    /** @var int Estado HTTP del freeBusy simulado (200 = anda; 500 = Google caído). */
    protected $estado_del_freebusy = 200;

    // ------------------------------------------------------------------------------------------
    // Armado del entorno
    // ------------------------------------------------------------------------------------------

    /**
     * Deja el entorno de un test de PyR: martes 11:00 ART, flujo prendido, pool con una instancia libre, WhatsApp en modo
     * prueba y los textos de la misión sin pisar.
     *
     * @param bool   $pyr true = modo PyR prendido ('1'); false = apagado ('0').
     * @param string $charla Valor de la clave de la charla ('1' por default: PyR tiene que reemplazarla igual).
     *
     * @return void
     */
    protected function preparar_pyr(bool $pyr = true, string $charla = '1'): void
    {
        /* Martes 11:00 de Argentina: dentro de la franja 09–21 y en día hábil (la propiedad estática es de la clase que usa el trait). */
        self::$AHORA_DEL_FLUJO = '2026-12-01 11:00:00';

        $this->preparar_flujo_de_entrada(true, true, false);

        AdminSetting::set(self::$KEY_CHARLA_PYR, $charla);
        AdminSetting::set(self::$KEY_PYR, $pyr ? '1' : '0');

        /* Sin aprobación de Lucas: el modo con aprobación es el que prueban los tests de la charla; acá se mira la sugerencia. */
        AdminSetting::set('lead_mensajes_sin_aprobacion', '0');

        /* Textos de la misión sin pisar: rigen los defaults del PLAN §2.1. */
        foreach (['lead_whatsapp_pyr_llegada_1', 'lead_whatsapp_pyr_llegada_2', 'lead_whatsapp_pyr_llegada_3', 'lead_whatsapp_pyr_llegada_4',
            'lead_embudo_paso_pyr_nuevo_30m', 'lead_embudo_paso_pyr_nuevo_22h', 'lead_embudo_paso_pyr_conversando_22h',
            'lead_embudo_paso_nuevo_3h', 'lead_embudo_paso_nuevo_22h', 'lead_embudo_paso_conversando_22h',
            'lead_embudo_plantilla_conversando_dia_3', 'lead_embudo_plantilla_link_dia_3',
            'lead_reunion_admin_id', 'lead_reunion_nombre', 'lead_reunion_horario_lun_vie', 'lead_reunion_duracion_minutos',
            'implementation_assigned_admin_id'] as $clave) {
            AdminSetting::set($clave, '');
        }
    }

    /**
     * Suelta el reloj fijo. Se llama desde el `tearDown` del test.
     *
     * @return void
     */
    protected function desarmar_pyr(): void
    {
        $this->desarmar_flujo_de_entrada();
    }

    // ------------------------------------------------------------------------------------------
    // Textos de la misión (PLAN §2.1)
    // ------------------------------------------------------------------------------------------

    /**
     * Los cinco textos por defecto del modo PyR, en orden: los cuatro de la bienvenida y el de la landing a los 30 minutos.
     *
     * @return array<int, string> Índices 1 a 5.
     */
    protected function textos_pyr(): array
    {
        return [
            1 => 'Hola, ¿cómo estás? Habla Martín.',
            2 => 'ComercioCity es una plataforma para ordenar y automatizar tu negocio, con sistema de gestión, tienda online y automatizaciones con IA (agentes).',
            3 => 'Trabajamos con distribuidoras, ferreterías y supermercados.',
            4 => 'Nos encargamos de ofrecerte una solución a tu medida y de migrar toda tu información para entregarte el sistema andando desde el día 1.',
            5 => 'Te comparto nuestra página comerciocity.com, donde vas a poder ver casos de éxito de nuestros clientes y más acerca de nuestro servicio.',
        ];
    }

    /**
     * Los `system_message_kind` de las cuatro burbujas, en orden (la primera es la de la bienvenida de siempre).
     *
     * @return array<int, string>
     */
    protected function kinds_pyr(): array
    {
        return ['whatsapp_welcome', 'whatsapp_pyr_que_es', 'whatsapp_pyr_rubros', 'whatsapp_pyr_migracion'];
    }

    /**
     * Deja en el hilo las cuatro burbujas de la bienvenida como si ya hubieran salido (con su `system_message_kind`).
     *
     * @param Lead $lead
     *
     * @return void
     */
    protected function dejar_entregados_los_cuatro(Lead $lead): void
    {
        $textos = $this->textos_pyr();
        foreach ($this->kinds_pyr() as $i => $kind) {
            $this->mensaje_de_sistema($lead, $textos[$i + 1], $kind);
        }
    }

    // ------------------------------------------------------------------------------------------
    // Leads y llegada por el webhook real
    // ------------------------------------------------------------------------------------------

    /**
     * Un lead que escribe por el webhook real: queda en `nuevo` con el job de la presentación encolado (todavía NO corrido).
     *
     * @param string $primer_mensaje Lo que escribe al llegar.
     *
     * @return array{0: Lead, 1: string} Lead y teléfono.
     */
    protected function escribir_el_primer_mensaje(string $primer_mensaje): array
    {
        $telefono = $this->telefono_al_azar();
        $this->postear_kapso($telefono, $primer_mensaje)->assertStatus(200);

        $lead = Lead::query()->where('phone', $telefono)->firstOrFail();
        $this->assertSame('nuevo', (string) $lead->status, 'Precondición: el lead llega en nuevo.');

        return [$lead, $telefono];
    }

    /**
     * Un lead que escribe y recibe lo que le toca por los jobs reales (corre el job de la presentación encolado).
     *
     * @param string $primer_mensaje Lo que escribe al llegar.
     *
     * @return array{0: Lead, 1: string} Lead (fresco) y teléfono.
     */
    protected function llegar_y_recibir_la_bienvenida(string $primer_mensaje = 'Hola, quiero info'): array
    {
        list($lead, $telefono) = $this->escribir_el_primer_mensaje($primer_mensaje);

        $jobs = $this->jobs_encolados(SendLeadPresentationMessageJob::class);
        $this->assertGreaterThanOrEqual(1, $jobs->count(), 'Precondición: queda encolado el job de la llegada.');

        $this->espiar_whatsapp();
        $this->correr_job($jobs->last());

        return [$lead->fresh(), $telefono];
    }

    /**
     * Lead mínimo en el estado pedido, con el primer mensaje del lead y las cuatro burbujas ya entregadas.
     *
     * @param string $estado Estado del lead.
     *
     * @return Lead
     */
    protected function lead_con_la_bienvenida(string $estado): Lead
    {
        $lead = $this->crear_lead_de_flujo($estado);
        $this->mensaje_del_lead($lead, 'Hola, quiero info');
        $this->avanzar(30);
        $this->dejar_entregados_los_cuatro($lead);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Soy una ferretería, tengo 3 empleados y no controlo el stock');

        return $lead->fresh();
    }

    // ------------------------------------------------------------------------------------------
    // Pasos programados del embudo
    // ------------------------------------------------------------------------------------------

    /**
     * Todos los pasos del embudo del lead (cualquier estado), en orden de creación.
     *
     * @param Lead $lead
     *
     * @return \Illuminate\Support\Collection
     */
    protected function pasos_de(Lead $lead)
    {
        return LeadScheduledMessage::query()->where('lead_id', $lead->id)->whereNotNull('paso_embudo')->orderBy('id')->get();
    }

    /**
     * Las claves de los pasos PENDIENTES del lead, ordenadas (con repetidos: un paso duplicado se nota).
     *
     * @param Lead $lead
     *
     * @return array<int, string>
     */
    protected function claves_pendientes(Lead $lead): array
    {
        $claves = $this->pasos_de($lead)->where('status', LeadScheduledMessage::STATUS_PENDIENTE)->pluck('paso_embudo')->all();
        sort($claves);

        return $claves;
    }

    /**
     * El paso de esa clave en cualquier estado, exigiendo que haya exactamente uno.
     *
     * @param Lead   $lead
     * @param string $clave
     *
     * @return LeadScheduledMessage
     */
    protected function unico_paso(Lead $lead, string $clave): LeadScheduledMessage
    {
        $pasos = $this->pasos_de($lead)->where('paso_embudo', $clave);
        $this->assertCount(1, $pasos, "Tiene que haber exactamente un paso {$clave}.");

        return $pasos->first();
    }

    /**
     * Espía de `WhatsappSendService` que guarda textos y plantillas pedidos, registrado en el contenedor.
     *
     * @return \App\Services\WhatsappSendService
     */
    protected function espiar_envios()
    {
        $espia = new class extends \App\Services\WhatsappSendService {
            /** @var array<int, array<string, mixed>> Plantillas pedidas. */
            public $plantillas = [];

            /** @var array<int, array<string, string>> Textos pedidos. */
            public $textos = [];

            public function send_template(string $to, string $template_name, array $variables = [], string $language_code = 'es_AR', ?string $context = null): ?string
            {
                $this->plantillas[] = ['to' => $to, 'template_name' => $template_name];

                return 'wamid.ESPIA.' . uniqid('', true);
            }

            public function send_text(string $to, string $body, ?string $context = null, bool $skip_failure_notification = false): ?string
            {
                $this->textos[] = ['to' => $to, 'body' => $body];

                return 'wamid.ESPIA.' . uniqid('', true);
            }

            public function last_send_was_transient(): bool
            {
                return false;
            }
        };
        $this->app->instance(\App\Services\WhatsappSendService::class, $espia);

        return $espia;
    }

    /**
     * Corre el reloj un minuto pasada la hora de la fila y despacha lo vencido, como el comando de cada minuto.
     *
     * @param LeadScheduledMessage $paso
     *
     * @return void
     */
    protected function despachar_cuando_vence(LeadScheduledMessage $paso): void
    {
        Carbon::setTestNow(Carbon::instance($paso->scheduled_send_at)->addMinute());
        Artisan::call('leads:send-scheduled-messages');
    }

    // ------------------------------------------------------------------------------------------
    // Turno del agente (IA simulada)
    // ------------------------------------------------------------------------------------------

    /**
     * Un turno del agente: la IA simulada devuelve `$paquete` y se genera la sugerencia real (con las guardas de
     * `completar_paquete`).
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $paquete Paquete del agente.
     *
     * @return LeadMessage La sugerencia creada.
     */
    protected function turno(Lead $lead, array $paquete): LeadMessage
    {
        /* Los estados que piden una cita textual del lead (U4): se les suma lo último que el lead escribió. */
        if (in_array((string) ($paquete['estado_sugerido'] ?? ''), ['acepto_probar', 'implementacion_pedida', 'solicita_disponibilidad', 'demo_agendada'], true) && ! isset($paquete['cita_del_si'])) {
            $ultimo_del_lead = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'lead')->orderByDesc('id')->first();
            $paquete['cita_del_si'] = $ultimo_del_lead !== null ? (string) $ultimo_del_lead->content : '';
        }
        $this->fakear_ia([$paquete]);

        return app(LeadAiService::class)->generate_suggestion($lead->fresh(), false);
    }

    // ------------------------------------------------------------------------------------------
    // Google Calendar simulado (reunión con Lucas)
    // ------------------------------------------------------------------------------------------

    /**
     * Reemplaza el `Http::fake` del flujo por uno propio que atiende, en este orden: la IA simulada (la cola del trait de flujo),
     * el token de Google, el freeBusy (con `$this->ocupados_de_google` y `$this->estado_del_freebusy`), el alta de evento con Meet
     * y cualquier otra URL (200 vacío).
     *
     * @return void
     */
    protected function fakear_google(): void
    {
        $this->ocupados_de_google  = [];
        $this->estado_del_freebusy = 200;

        Http::swap(new Factory());
        Http::fake(function ($request) {
            return $this->responder_como_google($request);
        });
    }

    /**
     * Respuesta del Google simulado (y de la IA simulada) a cada pedido.
     *
     * @param \Illuminate\Http\Client\Request $request
     *
     * @return mixed Una respuesta de `Http::response()`.
     */
    protected function responder_como_google($request)
    {
        $url    = $request->url();
        $metodo = $request->method();

        /* La IA simulada del trait de flujo: sale de `$this->cola_ia`, en orden. */
        if (strpos($url, 'api.anthropic.com') !== false) {
            $this->pedidos_a_la_ia[] = (string) $request->body();

            if (empty($this->cola_ia)) {
                return Http::response(['error' => 'La IA simulada no tiene más respuestas en la cola del test.'], 500);
            }

            return Http::response(array_shift($this->cola_ia), 200);
        }

        if (strpos($url, 'oauth2.googleapis.com/token') !== false) {
            return Http::response(['access_token' => 'tok-de-prueba', 'expires_in' => 3600, 'token_type' => 'Bearer'], 200);
        }

        if (strpos($url, 'calendar/v3/freeBusy') !== false) {
            if ($this->estado_del_freebusy >= 400) {
                return Http::response(['error' => ['code' => $this->estado_del_freebusy, 'message' => 'Falla simulada de Google']], $this->estado_del_freebusy);
            }

            $datos       = $request->data();
            $calendario  = isset($datos['items'][0]['id']) ? $datos['items'][0]['id'] : self::$CALENDARIO_DE_LUCAS;
            $ocupados    = [];
            foreach ($this->ocupados_de_google as $rango) {
                $ocupados[] = ['start' => $rango[0], 'end' => $rango[1]];
            }

            return Http::response(['calendars' => [$calendario => ['busy' => $ocupados]]], 200);
        }

        if (strpos($url, 'www.googleapis.com/calendar/v3/calendars/') !== false && $metodo === 'POST') {
            return Http::response([
                'id'             => 'evt-pyr-1',
                'hangoutLink'    => self::$MEET_DE_PRUEBA,
                'conferenceData' => ['entryPoints' => [['entryPointType' => 'video', 'uri' => self::$MEET_DE_PRUEBA]]],
            ], 200);
        }

        return Http::response(['ok' => true], 200);
    }

    /**
     * Conecta el calendario de un admin (la fila de `admin_calendar_connections`).
     *
     * @param Admin $admin
     * @param bool  $activa false = conexión desactivada (token revocado).
     * @param string $calendario Id del calendario ('' = todavía no eligió uno).
     *
     * @return AdminCalendarConnection
     */
    protected function conectar_calendario(Admin $admin, bool $activa = true, ?string $calendario = null): AdminCalendarConnection
    {
        return AdminCalendarConnection::create([
            'admin_id'                       => $admin->id,
            'google_refresh_token_encrypted' => Crypt::encryptString('refresh-token-de-prueba'),
            'google_calendar_id'             => $calendario !== null ? $calendario : self::$CALENDARIO_DE_LUCAS,
            'google_account_email'           => 'admin' . $admin->id . '@test.local',
            'connected_at'                   => now(),
            'is_active'                      => $activa,
        ]);
    }

    /**
     * Deja a «Lucas» como el admin de la reunión (`lead_reunion_admin_id`), con teléfono y, si se pide, su calendario conectado.
     *
     * @param bool $con_calendario true = conexión activa con calendario elegido.
     *
     * @return Admin
     */
    protected function crear_a_lucas_para_la_reunion(bool $con_calendario): Admin
    {
        $this->limpiar_roles_de_admins();
        $lucas               = $this->crear_admin_con_roles('Lucas', []);
        $lucas->phone_number = '+5493415550001';
        $lucas->save();

        AdminSetting::set('lead_reunion_admin_id', (string) $lucas->id);

        if ($con_calendario) {
            $this->conectar_calendario($lucas);
        }

        return $lucas;
    }

    /**
     * Los pedidos que salieron hacia Google (todo lo que va a `googleapis.com`), con un método opcional.
     *
     * @param string|null $metodo `GET`, `POST`… (null = todos).
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    protected function llamadas_a_google(?string $metodo = null): array
    {
        $llamadas = [];
        foreach (Http::recorded() as $par) {
            $pedido = $par[0];
            if (strpos((string) $pedido->url(), 'googleapis.com') === false) {
                continue;
            }
            if ($metodo !== null && $pedido->method() !== $metodo) {
                continue;
            }
            $llamadas[] = $pedido;
        }

        return $llamadas;
    }

    /**
     * Los pedidos que CREAN un evento con Meet (POST a `.../events?conferenceDataVersion=1`).
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    protected function eventos_creados_en_google(): array
    {
        $eventos = [];
        foreach ($this->llamadas_a_google('POST') as $pedido) {
            $url = (string) $pedido->url();
            if (strpos($url, '/events') !== false && strpos($url, 'conferenceDataVersion=1') !== false) {
                $eventos[] = $pedido;
            }
        }

        return $eventos;
    }

    /**
     * Los horarios que lista un bloque de la reunión: cada `AAAA-MM-DD HH:MM` que aparece en el texto, sin repetidos y en orden.
     *
     * @param string $bloque Texto del bloque del agente.
     *
     * @return array<int, string>
     */
    protected function horarios_del_bloque(string $bloque): array
    {
        preg_match_all('/\b(20\d\d-\d\d-\d\d \d\d:\d\d)\b/', $bloque, $coincidencias);

        return array_values(array_unique($coincidencias[1]));
    }

    // ------------------------------------------------------------------------------------------
    // Tareas
    // ------------------------------------------------------------------------------------------

    /**
     * Ids de los admins asignados a la tarea, ordenados.
     *
     * @param \App\Models\AdminTask $tarea
     *
     * @return array<int, int>
     */
    protected function asignados_de($tarea): array
    {
        $ids = $tarea->assigned_admins()->pluck('admins.id')->map(function ($id) {
            return (int) $id;
        })->all();
        sort($ids);

        return $ids;
    }

    /**
     * Quita del pool toda instancia libre o armándose: sin lugar para crear pruebas nuevas.
     *
     * @return void
     */
    protected function dejar_el_pool_sin_lugar(): void
    {
        TrialInstance::query()->delete();
    }

    /**
     * Registra una plantilla de seguimiento (de la prueba) en la tabla, aprobada o no.
     *
     * @param string $nombre
     * @param bool   $aprobada
     *
     * @return void
     */
    protected function registrar_plantilla_de_la_prueba(string $nombre, bool $aprobada): void
    {
        $cuerpo = PruebaPlantillasService::cuerpo_de($nombre);

        FollowupTemplate::query()->updateOrCreate(['template_name' => $nombre], [
            'estado' => PruebaPlantillasService::ESTADO, 'dia_numero' => 1,
            'body_template' => $cuerpo !== '' ? $cuerpo : 'Hola {{1}}, plantilla de prueba.', 'language_code' => 'es_AR',
            'activa' => $aprobada, 'meta_status' => $aprobada ? 'APPROVED' : 'PENDING', 'meta_category' => 'UTILITY',
            'uso' => 'Prueba gratuita: bienvenida (test).', 'solo_si_ingreso_confirmado' => false, 'no_marca_error_de_entrega' => false,
        ]);
    }

    /**
     * Exige que exista una clase nueva de la misión; si no, el test falla con un mensaje claro en vez de «Class not found».
     *
     * @param string $clase Nombre completo de la clase.
     * @param string $para Qué criterio la necesita.
     *
     * @return void
     */
    protected function exigir_la_clase(string $clase, string $para): void
    {
        $this->assertTrue(class_exists($clase), "Falta la clase {$clase} ({$para}).");
    }

    /**
     * ¿Está el modo PyR prendido para el código de producción? Lee `LeadPruebaYReunionService::activo()` si ya existe.
     *
     * @return bool
     */
    protected function pyr_activo_segun_el_codigo(): bool
    {
        return class_exists('App\\Services\\LeadPruebaYReunionService') && \App\Services\LeadPruebaYReunionService::activo();
    }

    /**
     * Garantiza que el flujo esté prendido y sellado un día atrás (el lead nace después del encendido).
     *
     * @return void
     */
    protected function sellar_el_flujo_un_dia_atras(): void
    {
        AdminSetting::set(LeadFlujoEntradaService::KEY_ACTIVADO_EN, Carbon::now()->subDay()->toIso8601String());
    }

    // ------------------------------------------------------------------------------------------
    // Aserciones sobre textos largos (los bloques y contextos del agente miden cientos de líneas)
    // ------------------------------------------------------------------------------------------

    /**
     * Afirma que un texto largo contiene la aguja, SIN volcar el texto entero en el mensaje de falla (a diferencia de
     * `assertStringContainsString`, que imprime todo el contexto del agente).
     *
     * @param string $aguja Lo que tiene que estar.
     * @param string $texto Texto largo (bloque o contexto del agente).
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    protected function assertTextoContiene(string $aguja, string $texto, string $mensaje = ''): void
    {
        $this->assertTrue(strpos($texto, $aguja) !== false, $mensaje . ' (falta «' . $aguja . '»)');
    }

    /**
     * Afirma que un texto largo NO contiene la aguja, sin volcar el texto en el mensaje de falla.
     *
     * @param string $aguja Lo que no tiene que estar.
     * @param string $texto Texto largo.
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    protected function assertTextoNoContiene(string $aguja, string $texto, string $mensaje = ''): void
    {
        $this->assertTrue(strpos($texto, $aguja) === false, $mensaje . ' (sobra «' . $aguja . '»)');
    }

    /**
     * Como {@see assertTextoContiene()} pero sin distinguir mayúsculas de minúsculas.
     *
     * @param string $aguja Lo que tiene que estar.
     * @param string $texto Texto largo.
     * @param string $mensaje Explicación de la falla.
     *
     * @return void
     */
    protected function assertTextoContieneSinMayusculas(string $aguja, string $texto, string $mensaje = ''): void
    {
        $this->assertTrue(mb_stripos($texto, $aguja) !== false, $mensaje . ' (falta «' . $aguja . '», sin mirar mayúsculas)');
    }
}
