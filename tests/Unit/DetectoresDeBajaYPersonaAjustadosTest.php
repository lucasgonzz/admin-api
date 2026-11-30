<?php

namespace Tests\Unit;

use App\Services\LeadPideBajaDetector;
use App\Services\LeadPidePersonaDetector;
use PHPUnit\Framework\TestCase;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión (puntos 1 y 2): los dos detectores de frases eran demasiado amplios.
 *
 * Como ya no hay aprobación de Lucas, un falso positivo de baja le manda «no te escribimos más» a un lead interesado y lo marca
 * `no_recibe_mensajes`; y un falso positivo de persona escala a Lucas por algo que el agente contesta solo (P2/CA15: a «¿sos una
 * persona real?» se contesta con honestidad, sin escalar). Estos tests fijan los negativos que se colaban y los positivos que
 * tienen que seguir andando. Archivo aparte: el de aceptación (308de6eb) no se toca.
 */
class DetectoresDeBajaYPersonaAjustadosTest extends TestCase
{
    /**
     * Frases que NO son una baja de WhatsApp.
     *
     * @return void
     */
    public function test_baja_no_toma_frases_de_un_lead_interesado(): void
    {
        $frases = [
            'Quiero dejar de escribir todo a mano en el cuaderno',
            'Necesito dejar de escribir los pedidos en papel',
            'No me escribas más tarde de las 18',
            'No me escriban más temprano que las 9',
            'No me escriban más después de las 21',
            'No me llamen más, prefiero que me escriban por acá',
            'no me llamen mas',
            'Quiero dejar de mandar remitos en papel',
        ];

        foreach ($frases as $frase) {
            $this->assertFalse(LeadPideBajaDetector::pide_baja($frase), 'No tendría que ser una baja: «' . $frase . '».');
        }
    }

    /**
     * Frases literales de baja dirigidas a nosotros.
     *
     * @return void
     */
    public function test_baja_sigue_tomando_las_frases_literales(): void
    {
        $frases = [
            'No me escriban más',
            'no me escribas mas',
            'No me escriban más, gracias',
            'Por favor dejen de escribirme',
            'Dejá de mandarme mensajes',
            'dejen de molestarme',
            'No me manden más mensajes',
            'no me manden mas',
            'Dame de baja',
            'Denme de baja por favor',
            'sacame de la lista',
            'Borrenme de la lista',
            'no me molesten más',
        ];

        foreach ($frases as $frase) {
            $this->assertTrue(LeadPideBajaDetector::pide_baja($frase), 'Tendría que ser una baja: «' . $frase . '».');
        }
    }

    /**
     * Frases que NO piden una persona: se contestan solas o las cubre el modelo con `pide_persona`.
     *
     * @return void
     */
    public function test_persona_no_toma_preguntas_ni_consultas_con_terceros(): void
    {
        $frases = [
            '¿Sos una persona real?',
            '¿hablo con una persona o con un bot?',
            'Lo tengo que hablar con alguien y te aviso',
            'Lo hablo con alguien de confianza y te digo',
            'Lo hablo con alguien de mi familia y te digo',
            'tengo que hablar con alguien de mi equipo primero',
            'Es una persona de verdad la que escribe?',
        ];

        foreach ($frases as $frase) {
            $this->assertFalse(LeadPidePersonaDetector::pide_persona($frase), 'No tendría que escalar: «' . $frase . '».');
        }
    }

    /**
     * Pedidos explícitos de hablar con una persona del equipo.
     *
     * @return void
     */
    public function test_persona_sigue_tomando_el_pedido_explicito(): void
    {
        $frases = [
            'quiero hablar con una persona',
            'Quiero hablar con un humano',
            'pasame con alguien',
            'pasame con una persona',
            '¿Me puede atender alguien de verdad?',
            'prefiero hablar con alguien de ustedes',
            'quiero que me llame una persona',
            'Necesito hablar con un humano, por favor',
            'que me atienda una persona',
            'quiero hablar con alguien de verdad',
        ];

        foreach ($frases as $frase) {
            $this->assertTrue(LeadPidePersonaDetector::pide_persona($frase), 'Tendría que escalar: «' . $frase . '».');
        }
    }
}
