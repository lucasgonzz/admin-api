<?php

namespace Tests\Unit;

use App\Services\LeadPideBajaDetector;
use App\Services\LeadPidePersonaDetector;
use PHPUnit\Framework\TestCase;

/**
 * Misión simulacion-embudo-perfiles, ronda 3 (hallazgos 2 y 3 de la revisión 2).
 *
 *  - Baja: el detector sólo decide solo en mensajes CORTOS (hasta 8 palabras) que son en su totalidad un pedido de baja dirigido a
 *    nosotros, sin sujeto tercero, sin tiempo/día/canal/formato y sin pregunta. Todo lo demás lo decide el modelo con `pide_baja`.
 *  - Persona: «alguien» solo (al final de la frase) ya no escala; necesita un complemento que lo haga del equipo.
 */
class DetectoresDeBajaYPersonaRonda3Test extends TestCase
{
    /**
     * Frases sobre terceros, con día, canal o formato, o preguntas: no son una baja.
     *
     * @return void
     */
    public function test_baja_no_toma_terceros_dias_ni_formatos(): void
    {
        $frases = [
            'Quiero que mis clientes dejen de escribirme a cualquier hora',
            'Quiero que los viajantes dejen de mandarme los pedidos por wsp',
            'me gustaria que los clientes dejen de mandarme audios con los pedidos',
            'no me escriban más los clientes por Instagram',
            'No me escribas más los sábados',
            'no me escribas más hoy, mañana hablamos',
            'dejá de mandarme audios que no los puedo escuchar',
            'no me manden mas info por audio',
            'Dame de baja a un vendedor como se hace?',
            'no me escriban más a la noche',
        ];

        foreach ($frases as $frase) {
            $this->assertFalse(LeadPideBajaDetector::pide_baja($frase), 'No tendría que ser una baja: «' . $frase . '».');
        }
    }

    /**
     * Los pedidos cortos y completos de baja siguen detectándose.
     *
     * @return void
     */
    public function test_baja_sigue_tomando_los_pedidos_cortos(): void
    {
        foreach (['no me escriban más', 'dejen de escribirme', 'dame de baja', 'no me manden más mensajes', 'sacame de la lista', 'No me escribas mas, gracias', 'Por favor, denme de baja'] as $frase) {
            $this->assertTrue(LeadPideBajaDetector::pide_baja($frase), 'Tendría que ser una baja: «' . $frase . '».');
        }
    }

    /**
     * «Necesito hablar con alguien» solo no es pedir una persona del equipo (es consultar con un tercero).
     *
     * @return void
     */
    public function test_persona_no_toma_alguien_solo(): void
    {
        foreach (['lo tengo que pensar, necesito hablar con alguien', 'antes de decidir necesito hablar con alguien', 'Me interesa pero necesito hablar con alguien'] as $frase) {
            $this->assertFalse(LeadPidePersonaDetector::pide_persona($frase), 'No tendría que escalar: «' . $frase . '».');
        }
    }

    /**
     * «Alguien» con complemento del equipo, o «pasame con alguien», sigue escalando.
     *
     * @return void
     */
    public function test_persona_sigue_con_complemento_del_equipo(): void
    {
        foreach (['quiero hablar con alguien de ustedes', 'necesito hablar con alguien del equipo', 'quiero hablar con alguien de ComercioCity', 'quiero hablar con alguien de verdad', 'pasame con alguien', 'comunicame con alguien', 'quiero hablar con una persona', 'necesito hablar con un humano'] as $frase) {
            $this->assertTrue(LeadPidePersonaDetector::pide_persona($frase), 'Tendría que escalar: «' . $frase . '».');
        }
    }
}
