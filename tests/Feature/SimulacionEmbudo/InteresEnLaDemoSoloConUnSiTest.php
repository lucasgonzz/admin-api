<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminTask;
use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, ronda 3 (hallazgo 1 de la revisión 2): la red de seguridad del sí (cuando el modelo olvida
 * `cita_del_si`) es una regla POSITIVA. El mensaje del lead posterior a la oferta sólo sirve de cita si trae una afirmación explícita, no
 * trae negación ni aplazamiento, no es pregunta ni muletilla. «no gracias», «lo pienso», «Ferreteria», «jaja» o «Te mando el Excel» no
 * son un sí: el lead no pasa a Juan y el mensaje no promete que Juan llama.
 */
class InteresEnLaDemoSoloConUnSiTest extends BaseDeLaSimulacionEmbudo
{
    /** La pregunta de confirmación que reemplaza a la promesa. */
    private const CONFIRMACION = '¿Querés que Juan se comunique con vos para prepararte la demo?';

    /**
     * La charla prendida.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Un lead con la oferta de Martín y la respuesta `$respuesta`; el modelo devuelve `acepto_probar` sin cita.
     *
     * @param string $respuesta
     *
     * @return array{0: Lead, 1: \App\Models\LeadMessage}
     */
    private function turno_con_respuesta(string $respuesta): array
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, $respuesta);

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Genial, Juan te llama mañana para mostrarte la plataforma.', 'acepto_probar'));

        return [$lead, $mensaje];
    }

    /**
     * Respuestas que NO son un sí: no pasa a Juan y el texto pregunta en vez de prometer.
     *
     * @return void
     */
    public function test_lo_que_no_es_un_si_no_pasa(): void
    {
        $frases = [
            'no gracias', 'lo pienso', 'todavía no, lo hablo con mi marido', 'Mañana lo veo con mi socio',
            'entré por las fotos nomás… lo pienso', 'Ferreteria', 'jaja', 'Te mando el Excel', 'sí pero más adelante', 'capaz, no sé',
        ];

        foreach ($frases as $frase) {
            list($lead, $mensaje) = $this->turno_con_respuesta($frase);

            $this->assertSame('contactado', (string) $lead->fresh()->status, 'No es un sí: «' . $frase . '».');
            $this->assertSame(0, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')->count());
            $this->assertStringContainsString(self::CONFIRMACION, (string) $mensaje->content, 'Pregunta en vez de prometer: «' . $frase . '».');
            $this->assertStringNotContainsString('Juan te llama', (string) $mensaje->content);
        }
    }

    /**
     * Afirmaciones explícitas: pasan a Interesados con su tarea y el aviso.
     *
     * @return void
     */
    public function test_un_si_explicito_pasa(): void
    {
        foreach (['sí, dale', 'de una', 'me interesa, sí', 'quiero verla', 'sí me sirve'] as $frase) {
            list($lead, $mensaje) = $this->turno_con_respuesta($frase);

            $this->assertSame('acepto_probar', (string) $lead->fresh()->status, 'Es un sí: «' . $frase . '».');
            $this->assertSame(1, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')->count());
            $this->assertStringContainsString('prepararte la demo de la plataforma', (string) $mensaje->content);
        }
    }
}
