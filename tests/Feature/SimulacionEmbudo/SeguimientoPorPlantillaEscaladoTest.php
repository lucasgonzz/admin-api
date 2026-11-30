<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminSetting;
use App\Models\FollowupRule;
use App\Models\FollowupTemplate;
use App\Models\Lead;
use App\Services\LeadFollowupService;
use App\Services\LeadWhatsappOnboardingSettings;

/**
 * Misión simulacion-embudo-perfiles, ronda 7 (último ajuste): el cron de seguimientos por plantilla de estado (`LeadFollowupService`)
 * tampoco le escribe a un lead escalado a una persona con motivo (igual que los seguimientos del embudo).
 */
class SeguimientoPorPlantillaEscaladoTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * Regla y plantilla de seguimiento de `demo_agendada`, día 1, sin espera.
     *
     * @return void
     */
    private function sembrar_regla_y_plantilla(): void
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
     * Un lead de la demo sin respuestas, listo para su seguimiento; escalado con motivo si `$escalado`.
     *
     * @param bool $escalado
     *
     * @return Lead
     */
    private function lead_listo(bool $escalado): Lead
    {
        AdminSetting::set(LeadWhatsappOnboardingSettings::KEY_AUTO_ACTIVAR_VERIFICACION_AL_SOLICITAR_DISPONIBILIDAD, '0');
        $this->envios = $this->espiar_envios_de_whatsapp();
        $this->sembrar_regla_y_plantilla();
        $lead = $this->crear_lead_del_tablero('demo_agendada', ['contact_name' => 'Omar Prueba']);
        if ($escalado) {
            $lead->requiere_intervencion_humana = true;
            $lead->intervencion_motivo          = 'Pidió hablar con una persona';
            $lead->save();
        }
        $this->avanzar(3600 * 5);

        return $lead->fresh();
    }

    /**
     * El control: sin escalada, el cron manda la plantilla.
     *
     * @return void
     */
    public function test_el_control_sin_escalada_recibe_la_plantilla(): void
    {
        $this->lead_listo(false);

        app(LeadFollowupService::class)->process_all_active_leads();

        $this->assertCount(1, $this->envios->plantillas, 'Precondición: sin escalar, el cron manda el seguimiento.');
    }

    /**
     * Escalado con motivo: el cron no manda nada.
     *
     * @return void
     */
    public function test_escalado_con_motivo_no_recibe_la_plantilla(): void
    {
        $this->lead_listo(true);

        app(LeadFollowupService::class)->process_all_active_leads();

        $this->assertCount(0, $this->envios->plantillas, 'Un lead escalado no recibe el seguimiento por plantilla.');
        $this->assertSame([], $this->envios->textos);
    }

    /**
     * Ronda 8: la cancelación por escalado alcanza sólo a los pasos del embudo; un mensaje que programó una persona (sin `paso_embudo`)
     * no se cancela.
     *
     * @return void
     */
    public function test_un_mensaje_programado_por_una_persona_no_se_cancela(): void
    {
        $lead = $this->lead_listo(true);
        $manual = \App\Models\LeadScheduledMessage::create([
            'lead_id' => (int) $lead->id, 'scheduled_send_at' => \Carbon\Carbon::now()->addDays(2),
            'mode' => \App\Models\LeadScheduledMessage::MODE_TEXTO_LIBRE, 'content' => 'Te escribo como quedamos.', 'cancel_if_lead_replies' => false,
            'status' => \App\Models\LeadScheduledMessage::STATUS_PENDIENTE, 'created_by_admin_id' => (int) $this->admin->id,
        ]);

        app(LeadFollowupService::class)->process_all_active_leads();

        $this->assertSame(\App\Models\LeadScheduledMessage::STATUS_PENDIENTE, (string) $manual->fresh()->status, 'Lo programó una persona: sigue pendiente.');
    }
}
