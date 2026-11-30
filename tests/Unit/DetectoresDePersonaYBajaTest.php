<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Misión simulacion-embudo-perfiles, unidades U3 y U7 (criterio CA16 del PLAN): los dos detectores deterministas de frases
 * del lead, que no dependen del modelo.
 *
 *  - `App\Services\LeadPidePersonaDetector::pide_persona(string): bool`: el lead pide hablar con una persona. Es un método
 *    ESTÁTICO (la firma del PLAN) y puro: sólo mira el texto.
 *  - `App\Services\LeadPideBajaDetector::pide_baja(string): bool`: el lead pide que no le escriban más (baja del embudo).
 *
 * Las listas son cortas y literales a propósito (riesgo R5 del PLAN: falsos positivos), y por eso los negativos pesan tanto
 * como los positivos: «¿sos un bot?» no es pedir una persona, «llamame mañana» tampoco, y «escribime más tarde» no es una baja.
 *
 * Tests de aceptación EN ROJO: hoy las dos clases no existen.
 */
class DetectoresDePersonaYBajaTest extends TestCase
{
    /** Clase del detector de pedido de persona. */
    private const PERSONA = 'App\\Services\\LeadPidePersonaDetector';

    /** Clase del detector de baja. */
    private const BAJA = 'App\\Services\\LeadPideBajaDetector';

    /**
     * Falla con un mensaje claro si la clase de producción todavía no existe.
     *
     * @param string $clase Nombre completo.
     *
     * @return void
     */
    private function exigir(string $clase): void
    {
        $this->assertTrue(class_exists($clase), 'Falta la clase ' . $clase . ' (CA16).');
    }

    /**
     * CA16. `pide_persona` es true para cinco maneras de pedir una persona.
     *
     * @return void
     */
    public function test_frases_de_persona(): void
    {
        $this->exigir(self::PERSONA);

        $frases = [
            'quiero hablar con una persona',
            'Necesito hablar con un humano, por favor',
            'pasame con alguien del equipo',
            'que me atienda una persona',
            'quiero hablar con alguien de verdad',
        ];

        foreach ($frases as $frase) {
            $this->assertTrue(call_user_func([self::PERSONA, 'pide_persona'], $frase), 'Tendría que detectar el pedido de una persona en: «' . $frase . '».');
        }
    }

    /**
     * CA16. `pide_persona` es false para «¿sos un bot?», «llamame mañana» y «que me llamen a la tarde».
     *
     * @return void
     */
    public function test_frases_que_no_son_persona(): void
    {
        $this->exigir(self::PERSONA);

        foreach (['¿sos un bot?', 'llamame mañana', 'que me llamen a la tarde'] as $frase) {
            $this->assertFalse(call_user_func([self::PERSONA, 'pide_persona'], $frase), 'No tendría que tomar como pedido de persona: «' . $frase . '».');
        }
    }

    /**
     * CA16. `pide_baja` es true para «no me escriban más» y «no me escribas mas» (con o sin tilde) y false para «escribime más
     * tarde».
     *
     * @return void
     */
    public function test_frases_de_baja(): void
    {
        $this->exigir(self::BAJA);

        foreach (['no me escriban más', 'no me escribas mas'] as $frase) {
            $this->assertTrue(call_user_func([self::BAJA, 'pide_baja'], $frase), 'Tendría que detectar la baja en: «' . $frase . '».');
        }

        $this->assertFalse(call_user_func([self::BAJA, 'pide_baja'], 'escribime más tarde'), '«escribime más tarde» no es una baja.');
    }
}
