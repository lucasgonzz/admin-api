<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Models\AdminSetting;
use App\Models\FollowupRule;
use App\Models\FollowupTemplate;
use App\Models\Lead;
use App\Models\LeadEventoMeta;
use App\Models\LeadMessage;
use App\Models\LeadScheduledMessage;
use App\Models\PipelineOpportunity;
use App\Services\LeadEmbudoSeguimientosService;
use App\Services\LeadFollowupService;
use App\Services\LeadWhatsappOnboardingService;
use Carbon\Carbon;

/**
 * U2 de la misión diagnostico-embudo-propio: el lead que crea el diagnóstico queda en el embudo propio (marcado `diagnostico_web`), no recibe tarjeta de
 * «Calificados» y no le corren las automatizaciones del WhatsApp. Criterios CA9 y CA11 del PLAN, y el comando interruptor.
 *
 * 🔴 Hoy están EN ROJO: el diagnóstico no marca al lead (`fuera_del_embudo_motivo` queda vacío), sigue creando la tarjeta, el comando
 * `diagnostico:embudo-propio` no existe y los frenos explícitos de seguimiento y bienvenida tampoco.
 */
class AutomatizacionesFueraDelDiagnosticoTest extends BaseDeLaSeparacionDeLeads
{
    /**
     * Las tarjetas abiertas de un lead en el pipeline «Leads».
     *
     * @param Lead $lead
     *
     * @return int
     */
    private function cantidad_de_tarjetas(Lead $lead): int
    {
        return $this->tarjetas_del_lead($lead)->count();
    }

    /**
     * CA9. Con el interruptor prendido, un diagnóstico calificado de un teléfono NUEVO deja el lead marcado `diagnostico_web`, con la auto-respuesta
     * de Martín apagada, estado `calificado`, el evento `Lead` web registrado y SIN ninguna tarjeta en el pipeline Leads.
     *
     * @return void
     */
    public function test_lead_nuevo_queda_en_el_embudo_propio_sin_tarjeta(): void
    {
        $this->fijar_embudo_propio(true);

        $enviado = $this->enviar_y_obtener('calificado');
        $lead    = $enviado['lead'];
        $this->assertNotNull($lead, 'Precondición: el calificado tiene lead.');

        $columnas = $this->columnas_del_lead((int) $lead->id);
        $this->assertSame(self::MOTIVO_DIAGNOSTICO, (string) $columnas->fuera_del_embudo_motivo, 'El lead creado por el diagnóstico queda en el embudo propio.');
        $this->assertFalse((bool) $columnas->claude_auto_reply, 'Martín no le contesta solo.');
        $this->assertSame('calificado', (string) $columnas->status, 'El estado sigue siendo calificado (Meta y el contrato dependen de eso).');
        $this->assertSame(
            1,
            LeadEventoMeta::query()->where('lead_id', $lead->id)->where('canal', 'web')->where('evento', 'Lead')->count(),
            'El evento Lead web se registra igual.'
        );
        $this->assertSame(0, $this->cantidad_de_tarjetas($lead), 'No se crea la tarjeta de «Calificados».');
        $this->assertSame(0, PipelineOpportunity::query()->where('lead_id', $lead->id)->count(), 'Ninguna tarjeta en ningún pipeline.');
    }

    /**
     * CA9. Un tibio de teléfono nuevo también queda marcado (el lead lo crea el diagnóstico igual que con el calificado).
     *
     * @return void
     */
    public function test_el_tibio_nuevo_tambien_queda_marcado(): void
    {
        $this->fijar_embudo_propio(true);

        $enviado = $this->enviar_y_obtener('tibio');

        $this->assertSame(self::MOTIVO_DIAGNOSTICO, (string) $this->columnas_del_lead((int) $enviado['lead']->id)->fuera_del_embudo_motivo);
    }

    /**
     * CA9. Un lead que YA existía (contactado) y completa el diagnóstico NO se marca (el endpoint es público: con un teléfono ajeno nadie puede sacar a un
     * lead del módulo Leads) y sí recibe la tarjeta de «Calificados», como hoy.
     *
     * @return void
     */
    public function test_lead_existente_como_hoy(): void
    {
        $this->fijar_embudo_propio(true);
        $telefono = $this->telefono_nuevo();
        $existente = $this->crear_lead_del_tablero('contactado', ['phone' => $telefono['normalizado'], 'contact_name' => 'Ya estaba']);

        $enviado = $this->enviar_y_obtener('calificado', ['whatsapp' => $telefono['entrada']]);

        $this->assertSame((int) $existente->id, (int) $enviado['lead']->id, 'Precondición: es el mismo lead.');
        $columnas = $this->columnas_del_lead((int) $existente->id);
        $this->assertSame('', trim((string) $columnas->fuera_del_embudo_motivo), 'Un lead existente nunca se marca.');
        $this->assertSame(1, $this->cantidad_de_tarjetas($existente), 'Recibe la tarjeta de «Calificados» como hoy.');
    }

    /**
     * CA9. Con el interruptor APAGADO todo es igual que antes: el lead nuevo no se marca y la tarjeta de «Calificados» nace.
     *
     * @return void
     */
    public function test_interruptor_apagado_como_hoy(): void
    {
        $this->fijar_embudo_propio(false);

        $enviado = $this->enviar_y_obtener('calificado');
        $lead    = $enviado['lead'];

        $this->assertSame('', trim((string) $this->columnas_del_lead((int) $lead->id)->fuera_del_embudo_motivo), 'Apagado: el lead no se marca.');
        $this->assertSame(1, $this->cantidad_de_tarjetas($lead), 'Apagado: la tarjeta de «Calificados» nace como hoy.');
    }

    /**
     * CA9. `diagnostico:embudo-propio estado|apagar|activar` imprime el estado y cambia la clave `diagnostico_embudo_propio_activo`; una acción desconocida
     * devuelve 1.
     *
     * @return void
     */
    public function test_interruptor_comando(): void
    {
        $apagar = $this->correr_comando('diagnostico:embudo-propio', ['accion' => 'apagar']);
        $this->assertSame(0, $apagar['codigo']);
        $this->assertStringContainsString('apagado', strtolower($apagar['salida']));
        AdminSetting::flush_memo();
        $this->assertSame('0', (string) AdminSetting::get(self::CLAVE_INTERRUPTOR, null));

        $estado = $this->correr_comando('diagnostico:embudo-propio', ['accion' => 'estado']);
        $this->assertSame(0, $estado['codigo']);
        $this->assertStringContainsString('apagado', strtolower($estado['salida']));

        $activar = $this->correr_comando('diagnostico:embudo-propio', ['accion' => 'activar']);
        $this->assertSame(0, $activar['codigo']);
        $this->assertStringContainsString('activo', strtolower($activar['salida']));
        AdminSetting::flush_memo();
        $this->assertSame('1', (string) AdminSetting::get(self::CLAVE_INTERRUPTOR, null));

        $estado = $this->correr_comando('diagnostico:embudo-propio', ['accion' => 'estado']);
        $this->assertSame(0, $estado['codigo']);
        $this->assertStringNotContainsString('apagado', strtolower($estado['salida']));

        $this->assertSame(1, $this->correr_comando('diagnostico:embudo-propio', ['accion' => 'cualquiera'])['codigo']);
    }

    /**
     * CA11. Un lead marcado no recibe nada del WhatsApp automático: el cron de seguimientos no genera sugerencia ni pausa (`process_single_lead` devuelve null),
     * no corre la bienvenida (`should_run_onboarding` = false) y los pasos del embudo no se programan (y los pendientes se cancelan). Un lead gemelo SIN marca
     * sigue recibiendo todo (control: el freno es por la marca y no por otra cosa).
     *
     * @return void
     */
    public function test_sin_seguimientos_ni_bienvenida(): void
    {
        $this->fijar_embudo_propio(true);
        FollowupRule::query()->updateOrCreate(['estado' => 'nuevo'], ['horas_espera' => 48, 'max_followups' => 1, 'activa' => true]);
        FollowupTemplate::query()->where('estado', 'nuevo')->update(['activa' => false]);
        $plantilla                = new FollowupTemplate();
        $plantilla->estado        = 'nuevo';
        $plantilla->dia_numero    = 1;
        $plantilla->template_name = 'cc_seg_prueba_nuevo_d1';
        $plantilla->language_code = 'es_AR';
        $plantilla->body_template = 'Hola {{1}}! Te escribo de ComercioCity.';
        $plantilla->activa        = true;
        $plantilla->save();

        $creado = Carbon::now()->subHours(72)->toDateTimeString();
        $gemelo = $this->crear_lead_del_tablero('nuevo', ['contact_name' => 'Gemelo', 'created_at' => $creado]);
        $marcado = $this->crear_lead_del_tablero('nuevo', ['contact_name' => 'Marcado', 'created_at' => $creado, 'fuera_del_embudo_motivo' => self::MOTIVO_DIAGNOSTICO]);
        foreach ([$gemelo, $marcado] as $lead) {
            LeadMessage::create([
                'lead_id' => $lead->id, 'sender' => 'sistema', 'content' => 'Hola! Bienvenida a ComercioCity.', 'status' => 'enviado',
                'kind' => 'text', 'is_status_event' => false, 'is_error' => false, 'created_at' => $creado, 'sent_at' => $creado,
            ]);
        }

        $servicio = app(LeadFollowupService::class);
        $this->assertSame('suggestion', $servicio->process_single_lead($gemelo->fresh()), 'Control: el lead sin marca sí recibe el seguimiento.');
        $this->assertNull($servicio->process_single_lead($marcado->fresh()), 'El lead del diagnóstico no recibe seguimiento ni pausa.');
        $this->assertSame(0, LeadMessage::query()->where('lead_id', $marcado->id)->where('is_followup', true)->count());

        $onboarding = app(LeadWhatsappOnboardingService::class);
        $sin_historial_marcado = $this->crear_lead_del_tablero('nuevo', ['fuera_del_embudo_motivo' => self::MOTIVO_DIAGNOSTICO]);
        $sin_historial_gemelo  = $this->crear_lead_del_tablero('nuevo');
        $this->assertTrue($onboarding->should_run_onboarding($sin_historial_gemelo->fresh()), 'Control: el lead nuevo sin marca recibe la bienvenida.');
        $this->assertFalse($onboarding->should_run_onboarding($sin_historial_marcado->fresh()), 'El lead del diagnóstico no recibe la bienvenida.');
    }

    /**
     * CA11. Un diagnóstico tibio nuevo (lead en `nuevo`, dentro del flujo de entrada) no tiene pasos de seguimiento del embudo programados y, si había pendientes,
     * se cancelan con `fuera_del_embudo`; un `LeadScheduledMessage` pendiente se cancela al procesarse.
     *
     * @return void
     */
    public function test_los_pasos_del_embudo_no_se_programan_y_los_pendientes_se_cancelan(): void
    {
        $this->fijar_embudo_propio(true);
        $enviado = $this->enviar_y_obtener('tibio');
        $lead    = $enviado['lead']->fresh();
        $this->assertSame(self::MOTIVO_DIAGNOSTICO, (string) $lead->fuera_del_embudo_motivo, 'Precondición: el lead del diagnóstico está marcado.');

        LeadEmbudoSeguimientosService::programar_para_estado($lead);
        $this->assertSame(
            0,
            LeadScheduledMessage::query()->where('lead_id', $lead->id)->whereNotNull('paso_embudo')->where('status', LeadScheduledMessage::STATUS_PENDIENTE)->count(),
            'No se programa ningún paso del embudo.'
        );

        /* Un paso pendiente que hubiera quedado de antes (por ejemplo, programado antes de marcar al lead) se cancela. */
        $paso = LeadScheduledMessage::create([
            'lead_id'                  => $lead->id,
            'status'                   => LeadScheduledMessage::STATUS_PENDIENTE,
            'mode'                     => LeadScheduledMessage::MODE_TEXTO_LIBRE,
            'paso_embudo'              => 'nuevo_3h',
            'estado_lead_al_programar' => 'nuevo',
            'cancel_if_lead_replies'   => false,
            'scheduled_send_at'        => Carbon::now()->addHours(3),
            'content'                  => 'Hola, ¿pudiste verlo?',
        ]);
        LeadEmbudoSeguimientosService::programar_para_estado($lead);
        $this->assertSame(LeadScheduledMessage::STATUS_CANCELADO, (string) $paso->fresh()->status, 'El pendiente se cancela.');
        $this->assertSame('fuera_del_embudo', (string) $paso->fresh()->canceled_reason);
    }
}
