<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Jobs\AutoSendLeadAiSuggestionJob;
use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\CloserFollowupService;
use App\Services\LeadAiSuggestionAutoSendScheduler;
use Illuminate\Support\Facades\Queue;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 9: el seguimiento del closer (el que se genera con el resumen de la
 * llamada) quedaba `sugerido` y no salía nunca solo.
 *
 * Lucas: ningún mensaje a un lead espera su confirmación. Con el interruptor `mensajes_sin_aprobacion` prendido el seguimiento se programa
 * para salir solo por el MISMO camino que los demás seguimientos (`LeadAiSuggestionAutoSendScheduler`): sólo dentro de la franja de las
 * 9 a las 21 y con los frenos de baja y de cliente. Con el interruptor apagado queda sugerido para el closer, como antes.
 */
class SeguimientoDelCloserSaleSoloTest extends BaseDeLaSimulacionEmbudo
{
    /** Resumen de la llamada que recibe el servicio. */
    private const RESUMEN = ['escenario_cierre' => 'C', 'proximo_paso' => 'Pasarle el presupuesto', 'resumen_general' => 'Quedó en pensarlo con su socio.'];

    /**
     * Genera el seguimiento del closer de `$lead` con la IA simulada devolviendo un texto fijo.
     *
     * @param Lead $lead
     *
     * @return LeadMessage El seguimiento creado.
     */
    private function generar_seguimiento(Lead $lead): LeadMessage
    {
        $this->fakear_ia([]);
        $this->cola_ia[] = ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Hola, quedé atento a lo que charlaste con tu socio.']]];

        app(CloserFollowupService::class)->generate_followup_from_summary($lead->fresh(), self::RESUMEN);

        $mensaje = LeadMessage::query()->where('lead_id', (int) $lead->id)->where('system_message_kind', 'closer_followup_suggestion')->orderByDesc('id')->first();
        $this->assertNotNull($mensaje, 'Precondición: se generó el seguimiento del closer.');

        return $mensaje;
    }

    /**
     * El id del mensaje que enviará un job de envío automático (la propiedad es privada).
     *
     * @param AutoSendLeadAiSuggestionJob $job
     *
     * @return int
     */
    private function id_del_mensaje_del_job(AutoSendLeadAiSuggestionJob $job): int
    {
        $propiedad = new \ReflectionProperty(AutoSendLeadAiSuggestionJob::class, 'message_id');
        $propiedad->setAccessible(true);

        return (int) $propiedad->getValue($job);
    }

    /**
     * Con el interruptor prendido y dentro de la franja, el seguimiento se encola para salir en el acto.
     *
     * @return void
     */
    public function test_con_el_interruptor_prendido_sale_solo_en_la_franja(): void
    {
        $this->prender_la_charla();
        $this->ir_a('2026-11-24 12:00:00');
        $lead = $this->lead_en_charla('demo_realizada', 2);

        $mensaje = $this->generar_seguimiento($lead);

        Queue::assertPushed(AutoSendLeadAiSuggestionJob::class, function ($job) use ($mensaje) {
            return $this->id_del_mensaje_del_job($job) === (int) $mensaje->id && $job->delay === null;
        });
        $this->assertTrue((bool) $mensaje->fresh()->is_followup);
    }

    /**
     * De noche el mismo seguimiento se reprograma para la apertura de la franja (no sale de madrugada).
     *
     * @return void
     */
    public function test_de_noche_espera_a_la_franja(): void
    {
        $this->prender_la_charla();
        $this->ir_a('2026-11-24 23:30:00');
        $lead = $this->lead_en_charla('demo_realizada', 2);

        $mensaje = $this->generar_seguimiento($lead);

        Queue::assertPushed(AutoSendLeadAiSuggestionJob::class, function ($job) use ($mensaje) {
            return $this->id_del_mensaje_del_job($job) === (int) $mensaje->id && $job->delay !== null;
        });
        $this->assertNotNull($mensaje->fresh()->ai_auto_send_at, 'Queda la hora real a la que va a salir.');
    }

    /**
     * Un lead dado de baja se encola igual (el freno se mide al salir) pero el seguimiento no corresponde: el freno de baja lo detiene.
     *
     * @return void
     */
    public function test_el_freno_de_baja_lo_detiene(): void
    {
        $this->prender_la_charla();
        $this->ir_a('2026-11-24 12:00:00');
        $lead = $this->lead_en_charla('demo_realizada', 2);
        Lead::query()->whereKey($lead->id)->update(['no_recibe_mensajes_at' => now(), 'no_recibe_mensajes_motivo' => 'pidio_baja']);

        $mensaje = $this->generar_seguimiento($lead);

        $motivo = app(LeadAiSuggestionAutoSendScheduler::class)->motivo_para_no_auto_enviar_seguimiento($mensaje, $lead->fresh());
        $this->assertSame('no_recibe_mensajes', $motivo, 'El seguimiento del closer pasa por los mismos frenos que los demás.');
    }

    /**
     * Con el interruptor apagado el seguimiento queda sugerido para el closer, sin envío programado (como antes).
     *
     * @return void
     */
    public function test_con_el_interruptor_apagado_queda_para_el_closer(): void
    {
        $this->prender_la_charla();
        AdminSetting::set(self::KEY_SIN_APROBACION, '0');
        $this->ir_a('2026-11-24 12:00:00');
        $lead = $this->lead_en_charla('demo_realizada', 2);

        $mensaje = $this->generar_seguimiento($lead);

        Queue::assertNotPushed(AutoSendLeadAiSuggestionJob::class);
        $this->assertSame('sugerido', (string) $mensaje->fresh()->status);
    }
}
