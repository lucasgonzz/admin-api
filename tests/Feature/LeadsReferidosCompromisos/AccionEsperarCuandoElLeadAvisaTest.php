<?php

namespace Tests\Feature\LeadsReferidosCompromisos;

use App\Services\LeadCompromisoIaService;
use Tests\TestCase;

/**
 * Misión simulacion-embudo-perfiles, ronda 6, punto 3: `corregir_la_accion()` no pisa `esperar` con `llamar` cuando el lead dijo que ÉL
 * escribe o avisa, aunque además acepte probar («Dale, quiero probarlo, a fin de mes te hablo»). Sí corrige los casos de la ronda 5.
 */
class AccionEsperarCuandoElLeadAvisaTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public function frases_donde_el_lead_avisa(): array
    {
        return [
            'te hablo'                       => ['Dale, quiero probarlo, a fin de mes te hablo'],
            'te vuelvo a escribir'           => ['Quiero verlo con mi socio y después te vuelvo a escribir'],
            'vuelvo a escribirte'            => ['Me gustaría verla, el lunes lo charlo con mi señora y vuelvo a escribirte'],
            'te escribo'                     => ['Quiero probarlo, el martes te escribo'],
            'te mando un mensaje'            => ['Dale, quiero ver la demo, te mando un mensaje el viernes'],
            'te confirmo'                    => ['Quiero verlo, el lunes te confirmo'],
            'lo consulto con y te'           => ['Quiero probarlo, lo consulto con mi contador y te digo'],
        ];
    }

    /**
     * @dataProvider frases_donde_el_lead_avisa
     *
     * @param string $texto
     *
     * @return void
     */
    public function test_si_el_lead_dice_que_el_avisa_sigue_siendo_esperar(string $texto): void
    {
        $this->assertSame('esperar', app(LeadCompromisoIaService::class)->corregir_la_accion('esperar', $texto), $texto);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function frases_que_si_se_corrigen(): array
    {
        return [
            'seba'    => ['si quiero probarlo pero recien el viernes, despues de las 16'],
            'llamame' => ['Llamame el viernes a la mañana'],
        ];
    }

    /**
     * @dataProvider frases_que_si_se_corrigen
     *
     * @param string $texto
     *
     * @return void
     */
    public function test_los_casos_de_la_ronda_5_siguen_corrigiendose_a_llamar(string $texto): void
    {
        $this->assertSame('llamar', app(LeadCompromisoIaService::class)->corregir_la_accion('esperar', $texto), $texto);
    }
}
