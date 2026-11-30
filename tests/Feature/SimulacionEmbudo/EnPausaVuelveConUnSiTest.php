<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminTask;

/**
 * Misión simulacion-embudo-perfiles, ronda 6, punto 2: el lead que pasó a `en_pausa` por aplazar y vuelve con un sí explícito pasa a
 * Juan igual que desde `contactado` (antes: «el lead no está en la charla»).
 */
class EnPausaVuelveConUnSiTest extends BaseDeLaSimulacionEmbudo
{
    /**
     * La charla prendida y el espía de WhatsApp.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Desde `en_pausa`, «Dale, quiero ver la demo» con su cita: pasa a `acepto_probar`, con el aviso de Juan, la tarea y Interesados.
     *
     * @return void
     */
    public function test_desde_en_pausa_un_si_explicito_pasa_a_juan(): void
    {
        $lead = $this->lead_en_charla('en_pausa', 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'Dale, quiero ver la demo');

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Genial, anotado.', 'acepto_probar', 'conversacional', [], ['cita_del_si' => 'Dale, quiero ver la demo']));

        $this->assertSame('acepto_probar', (string) $lead->fresh()->status);
        $this->assertSame(1, AdminTask::query()->where('lead_id', (int) $lead->id)->where('created_via', 'like', 'embudo\\_%')->count(), 'Una tarea para Juan.');
        $this->assertCount(1, $this->tarjetas_del_lead($lead), 'Una tarjeta.');
        $this->assertStringContainsString('prepararte la demo', (string) $mensaje->content, 'Con el aviso de Juan.');
    }
}
