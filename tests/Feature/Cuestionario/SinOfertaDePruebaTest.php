<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Lead;

/**
 * Misión diagnostico-sin-oferta-de-prueba (Lucas, 11/12/2026): a quien completa el diagnóstico no se le ofrece la prueba gratuita, lo
 * contacta Lucas por WhatsApp. Del lado del admin: a un lead NUEVO (tibio o calificado) Martín no le contesta solo, y el contexto que
 * lee Martín le prohíbe ofrecer la prueba (también para un lead que ya existía y sigue con la auto-respuesta prendida).
 */
class SinOfertaDePruebaTest extends BaseDelCuestionario
{
    /** La indicación que tiene que leer Martín, textual. */
    const INDICACION = 'No le ofrezcas la prueba gratuita ni le prometas acceso: Lucas lo contacta personalmente por WhatsApp.';

    /**
     * Los dos resultados que dejan un lead.
     *
     * @return array<string, array<int, string>>
     */
    public function resultados_con_lead(): array
    {
        return [
            'tibio'      => ['tibio'],
            'calificado' => ['calificado'],
        ];
    }

    /**
     * Lead nuevo: sin auto-respuesta de Martín y con la indicación en el contexto.
     *
     * @dataProvider resultados_con_lead
     *
     * @param string $resultado
     *
     * @return void
     */
    public function test_lead_nuevo_queda_sin_auto_respuesta_y_con_la_indicacion(string $resultado): void
    {
        $lead = $this->enviar_y_obtener($resultado)['lead'];

        $this->assertFalse((bool) $lead->claude_auto_reply, 'Lo contacta Lucas: Martín no contesta solo.');
        $this->assertStringContainsString(self::INDICACION, (string) $lead->contexto_previo);
    }

    /**
     * Lead que ya existía: el endpoint es público, así que no se le apaga Martín, pero recibe la indicación.
     *
     * @dataProvider resultados_con_lead
     *
     * @param string $resultado
     *
     * @return void
     */
    public function test_lead_existente_conserva_la_auto_respuesta_y_recibe_la_indicacion(string $resultado): void
    {
        $telefono = $this->telefono_nuevo();
        $lead     = Lead::create([
            'phone'             => $telefono['normalizado'],
            'contact_name'      => 'Raúl Benítez',
            'status'            => 'nuevo',
            'claude_auto_reply' => true,
        ]);

        $this->enviar_y_obtener($resultado, ['whatsapp' => $telefono['entrada']]);

        $lead = $lead->fresh();
        $this->assertTrue((bool) $lead->claude_auto_reply, 'Un formulario público no le apaga la auto-respuesta a un lead existente.');
        $this->assertStringContainsString(self::INDICACION, (string) $lead->contexto_previo);
    }
}
