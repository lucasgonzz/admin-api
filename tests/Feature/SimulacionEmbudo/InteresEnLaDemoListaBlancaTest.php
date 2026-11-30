<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminTask;
use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, ronda 4: la red de seguridad del sí (cuando el modelo olvida `cita_del_si`) es una LISTA BLANCA CERRADA. El mensaje
 * ENTERO del lead posterior a la oferta, normalizado, sólo sirve de cita si está compuesto exclusivamente por palabras de la lista y
 * trae al menos una palabra núcleo de afirmación; cualquier otra palabra («gracias», «pero», «mañana», «aviso»…) lo descarta. «no gracias», «lo pienso», «Ferreteria», «jaja» o «Te mando el Excel» no
 * son un sí: el lead no pasa a Juan y el mensaje no promete que Juan llama.
 */
class InteresEnLaDemoListaBlancaTest extends BaseDeLaSimulacionEmbudo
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
            'ah mirá qué bueno, sí sí', 'sí, pero el mes que viene', 'Si tengo tiempo te aviso', 'si me interesa te aviso', 'si me sirve te confirmo',
            'Ok gracias', 'genial gracias', 'dale gracias igual', 'listo, te aviso', 'sí, el lunes te confirmo', 'claro, la semana que viene',
            'dale, en enero', 'ok mañana', 'sí, ahora estoy ocupado', 'bueno, veremos', 'sí, ya tengo sistema', 'ok, lo charlo con mi socio',
            'bueno, lo veo', 'ah mirá qué bueno',
            'no gracias', 'lo pienso', 'todavía no, lo hablo con mi marido', 'Ferreteria', 'jaja', 'Te mando el Excel', 'Mañana lo veo con mi socio',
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
        foreach (['sí, dale', 'de una', 'me interesa, sí', 'quiero verla', 'sí me sirve', 'dale, cuando quieras', 'Sí!', 'ok, dale', 'obvio que sí', 'sí, quiero que me llamen', 'dale, por favor'] as $frase) {
            list($lead, $mensaje) = $this->turno_con_respuesta($frase);

            $this->assertSame('acepto_probar', (string) $lead->fresh()->status, 'Es un sí: «' . $frase . '».');
            $this->assertSame(1, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')->count());
            $this->assertStringContainsString('prepararte la demo de la plataforma', (string) $mensaje->content);
        }
    }
}
