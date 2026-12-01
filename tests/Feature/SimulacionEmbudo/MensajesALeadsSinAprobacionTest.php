<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Jobs\AutoSendLeadAiSuggestionJob;
use App\Models\AdminSetting;
use App\Models\FollowupRule;
use App\Models\FollowupTemplate;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\KnowledgeGroundingGate;
use App\Services\LeadAiService;
use App\Services\LeadAiSuggestionAutoSendScheduler;
use App\Services\LeadFollowupService;
use App\Services\LeadOfertaDePruebaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Misión simulacion-embudo-perfiles, unidad U2 (criterios CA6 a CA12 del PLAN): NINGÚN mensaje a un lead espera la
 * aprobación de Lucas (pedido literal de Lucas, 29/11/2026; hoy el 37 % quedaba retenido con `requiere_verificacion`).
 *
 * Con el interruptor nuevo `lead_mensajes_sin_aprobacion` (default '1') el mensaje del agente, el seguimiento por plantilla,
 * el mensaje de un compromiso y el del link de la prueba salen solos aunque el escudo del lead esté prendido; con el
 * interruptor en '0' todo vuelve a como era (camino de vuelta). Un mensaje que el gate de respaldo documental frena sale con
 * el texto de espera y escala; el seguimiento retenido a un cliente se descarta.
 *
 * Tests de aceptación EN ROJO: hoy el escudo retiene y no existe el interruptor.
 *
 * Los tests de este archivo que prueban «sale solo» afirman: el mensaje no queda con `requiere_verificacion`, no tiene
 * contador de envío futuro y el job de envío automático queda encolado sin demora (la cola está falseada).
 */
class MensajesALeadsSinAprobacionTest extends BaseDeLaSimulacionEmbudo
{
    /** El viernes a las 10:00, la hora de los compromisos de estos tests. */
    private const VIERNES_YA = '2026-11-27 10:00:30';

    /**
     * Compromisos prendidos con el envío automático global APAGADO (el default de hoy): lo que hace salir al mensaje tiene
     * que ser el interruptor nuevo y no esa perilla.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_el_motor(['envio_automatico' => false]);
    }

    /**
     * CA6. Lead con el escudo prendido (`requiere_verificacion_mensajes = 1`) y un paquete normal: el mensaje nace sin
     * `requiere_verificacion` y sale sin demora.
     *
     * @return void
     */
    public function test_con_el_escudo_prendido_el_mensaje_sale(): void
    {
        $lead = $this->prender_el_escudo($this->lead_en_charla('contactado'));
        $this->assertTrue((bool) $lead->requiere_verificacion_mensajes, 'Precondición: el escudo está prendido.');

        $mensaje = $this->turno($lead, $this->paquete_ia('Dale, contame cuántas personas son en el equipo.', 'contactado'));

        $this->afirmar_que_sale_solo($mensaje, 'Escudo prendido + paquete normal.');
    }

    /**
     * CA7. Un paquete que el gate de respaldo documental frena (afirma un precio citando `precios`, un recurso que no leyó):
     * sale el texto de espera, el lead queda `requiere_intervencion_humana = 1` y NO queda un mensaje retenido esperando
     * a Lucas.
     *
     * @return void
     */
    public function test_guarda_de_respaldo_sale_el_texto_de_espera_y_escala(): void
    {
        $lead = $this->lead_en_charla('contactado');

        $mensaje = $this->turno($lead, $this->paquete_ia(
            'El plan Inicial sale $55.900 por mes.',
            'contactado',
            KnowledgeGroundingGate::TIPO_AFIRMACION,
            ['precios']
        ));

        $this->assertSame(LeadAiService::MENSAJE_DE_ESPERA_SIN_RESPALDO, (string) $mensaje->content, 'Sale el texto de espera, no la afirmación sin respaldo.');
        $this->assertTrue((bool) $lead->fresh()->requiere_intervencion_humana, 'El lead queda escalado.');
        $this->afirmar_que_sale_solo($mensaje, 'El texto de espera no espera aprobación.');

        $retenidos = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('sender', 'sistema')
            ->where('status', 'sugerido')->where('requiere_verificacion', true)->count();
        $this->assertSame(0, $retenidos, 'No queda ningún mensaje sugerido retenido para aprobar.');
    }

    /**
     * CA8. Seguimiento por plantilla (`LeadFollowupService`) de un lead con el escudo prendido: sale por la plantilla en el
     * acto y no queda un pendiente de verificación.
     *
     * @return void
     */
    public function test_seguimiento_con_escudo_sale(): void
    {
        $this->sembrar_regla_y_plantilla_de_seguimiento();
        $lead = $this->prender_el_escudo($this->lead_para_seguimiento());

        $resultado = app(LeadFollowupService::class)->force_followup_now($lead);

        $this->assertSame('template', $resultado['via'], 'Con el escudo prendido el seguimiento tiene que salir por la plantilla, no quedar para verificar.');
        $this->assertCount(1, $this->envios->plantillas, 'Salió la plantilla.');

        $seguimiento = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('is_followup', true)->first();
        $this->assertNotNull($seguimiento);
        $this->assertFalse((bool) $seguimiento->requiere_verificacion, 'No queda esperando a Lucas.');
        $this->assertNotEmpty((string) $seguimiento->whatsapp_message_id, 'El seguimiento salió.');
    }

    /**
     * CA9 (Graciela). Compromiso `escribir` vencido con la ventana de 24 h abierta y `compromisos_envio_automatico = '0'`:
     * el mensaje sale (`enviado`) y el compromiso queda `ejecutado`. Con `sin_envio_automatico = 1` en el compromiso (lo pidió
     * una persona), en cambio, queda sugerido y nada sale.
     *
     * Superado por entrega-real-compromisos (1/12/2026): el interruptor general `lead_compromisos_envio_automatico=0` no se salta aunque `lead_mensajes_sin_aprobacion` esté prendido; el mensaje queda sugerido, no sale nada y el compromiso espera (punto 3).
     *
     * @return void
     */
    public function test_compromiso_escribir_sale_solo_con_la_ventana_abierta(): void
    {
        list($lead, $fila) = $this->armar_un_escribir();
        $this->fakear_la_ia_de_compromisos([$this->texto_valido_de_martin()]);

        $this->llegar_la_hora();

        $mensajes = $this->mensajes_del_motor($lead);
        $this->assertCount(1, $mensajes, 'El compromiso dejó su mensaje.');
        $this->assertSame('sugerido', (string) $mensajes->first()->status, 'Con el interruptor general apagado el mensaje del compromiso queda para aprobar.');
        $this->assertCount(0, $this->envios->textos, 'No salió nada por WhatsApp.');
        $this->assertSame('esperando', $this->compromiso((int) $fila->id)->status);
    }

    /**
     * CA9. El compromiso que pidió una persona sin envío automático (`sin_envio_automatico = 1`) queda sugerido: lo marcó
     * alguien a propósito. (El control de arriba: el otro compromiso, igual, sale solo.)
     *
     * Superado por entrega-real-compromisos (1/12/2026): el control prende `lead_compromisos_envio_automatico='1'` antes de afirmar que el compromiso común sale solo (punto 3).
     *
     * @return void
     */
    public function test_compromiso_marcado_sin_envio_automatico_queda(): void
    {
        /* Control: un compromiso común sale solo (con el interruptor general de compromisos prendido). */
        AdminSetting::set('lead_compromisos_envio_automatico', '1');
        list($comun, $fila_comun) = $this->armar_un_escribir();
        $this->fakear_la_ia_de_compromisos([$this->texto_valido_de_martin()]);
        $this->llegar_la_hora();
        $this->assertSame('enviado', (string) $this->mensajes_del_motor($comun)->first()->status, 'Control: el compromiso común sale solo.');

        /* El marcado a mano queda sugerido. */
        list($marcado, $fila) = $this->armar_un_escribir();
        DB::table('lead_compromisos')->where('id', (int) $fila->id)->update(['sin_envio_automatico' => 1]);
        $textos_antes = count($this->envios->textos);
        $this->fakear_la_ia_de_compromisos([$this->texto_valido_de_martin()]);
        $this->llegar_la_hora('2026-11-27 10:01:30');

        $mensajes = $this->mensajes_del_motor($marcado);
        $this->assertCount(1, $mensajes, 'Dejó su sugerencia.');
        $this->assertSame('sugerido', (string) $mensajes->first()->status, 'Lo pidió una persona: queda para aprobar.');
        $this->assertCount($textos_antes, $this->envios->textos, 'No salió nada por WhatsApp.');
    }

    /**
     * CA10. En la charla, un mensaje de Martín que lleva el link de la prueba sale solo (hoy la guarda 5 lo retenía).
     *
     * @return void
     */
    public function test_link_de_la_prueba_sale(): void
    {
        $this->prender_la_charla();
        $lead = $this->lead_en_charla('contactado');

        $mensaje = $this->turno($lead, $this->paquete_ia('Dale, acá tenés el link para crear tu prueba: ' . LeadOfertaDePruebaService::link(), 'contactado'));

        $this->assertStringContainsString(LeadOfertaDePruebaService::link(), (string) $mensaje->content, 'Precondición: el mensaje lleva el link.');
        $this->afirmar_que_sale_solo($mensaje, 'El link de la prueba no espera aprobación.');
    }

    /**
     * CA11. Con `lead_mensajes_sin_aprobacion = '0'` todo vuelve a como era: el caso del escudo (CA6) queda retenido. Y el
     * control: con '1' el mismo caso sale solo.
     *
     * @return void
     */
    public function test_interruptor_en_cero_vuelve_a_retener(): void
    {
        /* Con el interruptor prendido (default) sale. */
        $con = $this->prender_el_escudo($this->lead_en_charla('contactado'));
        $saliente = $this->turno($con, $this->paquete_ia('Dale, contame cuántas personas son en el equipo.', 'contactado'));
        $this->assertFalse((bool) $saliente->fresh()->requiere_verificacion, 'Control: con el interruptor prendido el mensaje sale.');

        /* Apagado, vuelve la aprobación de siempre. */
        AdminSetting::set(self::KEY_SIN_APROBACION, '0');
        $sin = $this->prender_el_escudo($this->lead_en_charla('contactado'));
        $retenido = $this->turno($sin, $this->paquete_ia('Dale, contame cuántas personas son en el equipo.', 'contactado'));
        $this->assertTrue((bool) $retenido->fresh()->requiere_verificacion, 'Con el interruptor en 0 el escudo vuelve a retener.');
    }

    /**
     * CA11. `GET settings/lead-whatsapp-onboarding` trae `mensajes_sin_aprobacion: true` por defecto y el `PUT` lo guarda; un
     * `PUT` que no manda la clave (un SPA viejo) no la cambia.
     *
     * @return void
     */
    public function test_settings_expone_y_guarda_el_interruptor(): void
    {
        AdminSetting::query()->where('key', self::KEY_SIN_APROBACION)->delete();
        $this->loguear_a($this->admin);

        $get = $this->getJson('/api/admin/settings/lead-whatsapp-onboarding');
        $get->assertStatus(200);
        $this->assertTrue($get->json('mensajes_sin_aprobacion'), 'Por defecto el interruptor está prendido.');

        $payload = [
            'auto_message_with_name'       => 'Hola {nombre}!',
            'auto_message_without_name'    => 'Hola!',
            'welcome_message_with_name'    => 'Bienvenido {nombre}!',
            'welcome_message_without_name' => 'Bienvenido!',
            'welcome_delay_seconds'        => 60,
            'ai_suggestion_delay_seconds'  => 60,
            'verificacion_agendamiento_auto_send_delay_minutes' => 30,
            'auto_activar_verificacion_al_solicitar_disponibilidad' => true,
        ];

        $apagar = $this->putJson('/api/admin/settings/lead-whatsapp-onboarding', array_merge($payload, ['mensajes_sin_aprobacion' => false]));
        $apagar->assertStatus(200);
        $this->assertFalse($apagar->json('mensajes_sin_aprobacion'));
        $this->assertSame('0', AdminSetting::get(self::KEY_SIN_APROBACION), 'El PUT guardó el interruptor apagado.');

        $viejo = $this->putJson('/api/admin/settings/lead-whatsapp-onboarding', $payload);
        $viejo->assertStatus(200);
        $this->assertSame('0', AdminSetting::get(self::KEY_SIN_APROBACION), 'Un PUT sin la clave no la cambia.');

        $prender = $this->putJson('/api/admin/settings/lead-whatsapp-onboarding', array_merge($payload, ['mensajes_sin_aprobacion' => true]));
        $prender->assertStatus(200);
        $this->assertSame('1', AdminSetting::get(self::KEY_SIN_APROBACION));
    }

    /**
     * CA12. Un seguimiento retenido (de antes del despliegue) de un lead cuyo teléfono es de un cliente queda DESCARTADO
     * (`rechazado`, como el botón Descartar) y no se programa ningún envío ni queda esperando.
     *
     * @return void
     */
    public function test_seguimiento_retenido_a_un_cliente_se_descarta(): void
    {
        $this->crear_cliente_del_tablero(['phone' => '+5493444622139']);
        $lead = $this->crear_lead_del_tablero('contactado', ['phone' => '+5493444622139']);

        $seguimiento = LeadMessage::create([
            'lead_id' => (int) $lead->id, 'sender' => 'sistema', 'content' => 'Hace un par de días te escribimos, ¿seguimos?', 'status' => 'sugerido',
            'is_followup' => true, 'requiere_verificacion' => true, 'is_status_event' => false,
        ]);

        app(LeadAiSuggestionAutoSendScheduler::class)->schedule_for_suggested_message($seguimiento);

        $this->assertSame('rechazado', (string) $seguimiento->fresh()->status, 'El seguimiento a un cliente se descarta, no queda esperando.');
        Queue::assertNotPushed(AutoSendLeadAiSuggestionJob::class);
        $this->assertSame([], $this->envios->textos);
    }

    // ------------------------------------------------------------------------------------------
    // Armado
    // ------------------------------------------------------------------------------------------

    /**
     * Mueve el reloj al momento y corre una vez el comando del motor de compromisos.
     *
     * @param string $momento Por defecto, el viernes a las 10:00:30.
     *
     * @return void
     */
    private function llegar_la_hora(string $momento = self::VIERNES_YA): void
    {
        $this->ir_a($momento);
        $this->assertSame(0, $this->correr_el_comando_de_compromisos());
    }

    /**
     * Deja un compromiso `escribir` para el viernes 27/11 a las 10:00: el jueves 26/11 el lead habló (a las 11:30, con la
     * ventana de 24 h abierta) y se crea el compromiso. El reloj queda en el jueves.
     *
     * @return array{0: Lead, 1: object} Lead y la fila del compromiso.
     */
    private function armar_un_escribir(): array
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999)]);
        $this->entrante_a_las($lead, 'Mirá, lo hablo con mi socio y mañana te escribo yo.', '2026-11-26 11:30:00');

        $fila = $this->crear_compromiso_por_el_panel($lead, [
            'vence_at' => '2026-11-27 10:00', 'accion' => 'escribir', 'resumen' => 'Retomar lo del local y la carga doble.', 'cita_del_lead' => 'mañana te escribo yo',
        ]);

        return [$lead->fresh(), $fila];
    }

    /**
     * Regla de seguimiento y plantilla para `demo_agendada`, día 1 (se llama una sola vez por test: `estado` es único).
     *
     * @return void
     */
    private function sembrar_regla_y_plantilla_de_seguimiento(): void
    {
        FollowupTemplate::query()->where('estado', 'demo_agendada')->delete();
        FollowupRule::query()->where('estado', 'demo_agendada')->delete();

        $regla = new FollowupRule();
        $regla->estado        = 'demo_agendada';
        $regla->horas_espera  = 0;
        $regla->max_followups = 5;
        $regla->activa        = true;
        $regla->save();

        $plantilla = new FollowupTemplate();
        $plantilla->estado                     = 'demo_agendada';
        $plantilla->dia_numero                 = 1;
        $plantilla->template_name              = 'cc_seg_demo_agendada_d1';
        $plantilla->language_code              = 'es_AR';
        $plantilla->body_template              = 'Hola, ¿seguimos con la demo?';
        $plantilla->solo_si_ingreso_confirmado = false;
        $plantilla->activa                     = true;
        $plantilla->save();
    }

    /**
     * Lead en `demo_agendada` (tiene regla y plantilla de seguimiento), creado con el latch del tramo apagado para que el
     * escudo lo prenda cada test a propósito.
     *
     * @return Lead
     */
    private function lead_para_seguimiento(): Lead
    {
        AdminSetting::set(\App\Services\LeadWhatsappOnboardingSettings::KEY_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD, '0');

        return $this->crear_lead_del_tablero('demo_agendada', ['contact_name' => 'Juana Pérez']);
    }
}
