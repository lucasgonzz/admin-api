<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\LeadCompromiso;

/**
 * Misión simulacion-embudo-perfiles, ronda 9, puntos 6 y 7 (pasada 5).
 *
 *  6. Omar #2614: escalado a una persona y sin pasar a Juan, el mensaje nombraba a Juan («¿Querés que Juan se comunique con vos…?»). Las
 *     oraciones que nombran a Juan se quitan.
 *  7. Hugo #2620: Martín prometió «Te escribo a la tarde» y no se creó compromiso: nada salió a la tarde. Una promesa del mensaje saliente
 *     de escribir en un momento concreto, sin compromiso vigente, crea un compromiso `escribir` (sin pausar al lead).
 */
class JuanAEscaladoYPromesaDeEscribirTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * La charla prendida y el motor de compromisos prendido.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
        $this->prender_el_motor(['deteccion' => false, 'envio_automatico' => false]);
    }

    /**
     * 6. Escalado con motivo y sin pasar a Juan: no se nombra a Juan y lo demás queda.
     *
     * @return void
     */
    public function test_a_un_escalado_no_se_le_nombra_a_juan(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $lead->requiere_intervencion_humana = true;
        $lead->intervencion_motivo          = 'Pidió hablar con una persona';
        $lead->save();
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y la demo cómo es?');

        $texto = (string) $this->turno($lead->fresh(), $this->paquete_ia("¿Querés que Juan se comunique con vos para prepararte la demo?\n---\n¿Querés que sigamos con lo de la demo?", 'contactado'))->content;

        $this->assertStringNotContainsString('Juan', $texto, $texto);
        $this->assertStringContainsString('¿Querés que sigamos con lo de la demo?', $texto);
    }

    /**
     * 6. CONTROL NEGATIVO: sin escalada, el mismo texto no se toca.
     *
     * @return void
     */
    public function test_sin_escalada_se_conserva_la_mencion_a_juan(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y la demo cómo es?');

        $texto = (string) $this->turno($lead->fresh(), $this->paquete_ia('Eso lo ve Juan, del equipo, con tu caso en la demo.', 'contactado'))->content;

        $this->assertStringContainsString('Juan', $texto);
    }

    /**
     * 7. El texto real de Hugo: «Te escribo a la tarde» crea un compromiso `escribir` para hoy a la tarde, sin pausar al lead.
     *
     * @return void
     */
    public function test_te_escribo_a_la_tarde_crea_el_compromiso(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'ahora no puedo, estoy manejando. escribime a la tarde');

        $this->turno($lead->fresh(), $this->paquete_ia('Manejá tranquilo, Hugo, no hay apuro. Te escribo a la tarde y lo seguimos.', 'contactado'));

        $compromisos = LeadCompromiso::query()->where('lead_id', (int) $lead->id)->where('status', LeadCompromiso::STATUS_VIGENTE)->get();
        $this->assertCount(1, $compromisos, 'Se creó el compromiso de escribir.');
        $this->assertSame('escribir', (string) $compromisos->first()->accion);
        $this->assertSame('2026-11-23', $compromisos->first()->vence_at->setTimezone('America/Argentina/Buenos_Aires')->format('Y-m-d'), 'Hoy, a la tarde.');
        $this->assertGreaterThanOrEqual(13, (int) $compromisos->first()->vence_at->setTimezone('America/Argentina/Buenos_Aires')->format('H'));
        $this->assertSame('contactado', (string) $lead->fresh()->status, 'Y no se pausa al lead.');
    }

    /**
     * 7. CONTROLES NEGATIVOS: sin promesa, con una pregunta («¿Te escribo el lunes?») o con un compromiso ya vigente, no se crea nada nuevo.
     *
     * @return void
     */
    public function test_sin_promesa_o_con_compromiso_vigente_no_se_crea_otro(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'dale');
        $this->turno($lead->fresh(), $this->paquete_ia('Dale, contame cuántos son en el equipo.', 'contactado'));
        $this->turno($lead->fresh(), $this->paquete_ia('Cuando lo charlen, ¿te escribo el lunes?', 'contactado'));
        $this->assertSame(0, LeadCompromiso::query()->where('lead_id', (int) $lead->id)->count(), 'Sin promesa y con pregunta no hay compromiso.');

        $this->turno($lead->fresh(), $this->paquete_ia('Te escribo mañana a la mañana.', 'contactado'));
        $this->turno($lead->fresh(), $this->paquete_ia('Y te escribo el lunes también.', 'contactado'));
        $this->assertSame(1, LeadCompromiso::query()->where('lead_id', (int) $lead->id)->whereIn('status', LeadCompromiso::STATUSES_ABIERTOS)->count(), 'Con uno vigente no se crea otro.');
    }
}
