<?php

namespace Tests\Feature\LeadsReferidosCompromisos;

use App\Jobs\DetectarCompromisoEnMensajeJob;
use App\Models\Lead;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 8: la anticipación de la franja sólo vale para `llamar`.
 *
 * Restar una hora al tope («hasta la 1» → 12:00) es para que la TAREA de llamar llegue a tiempo. Un compromiso `esperar` («te aviso
 * antes de la 1», el lead avisa) o `escribir` vence en el plazo del lead: restarle una hora lo vencía antes de tiempo y se reevaluaba
 * un compromiso que todavía no tocaba. Y «después de las 16» no puede vencer antes de las 16: para esperar y escribir se deja un margen
 * de 30 minutos después (16:30); para `llamar` sigue siendo las 16:00 (la tarea nace una hora antes de todos modos).
 */
class FranjaEnEsperarYEscribirTest extends BaseDeReferidosYCompromisos
{
    /** Teléfono del lead de los casos de detección (formato de Kapso). */
    private const TELEFONO_DEL_LEAD = '+5493511230099';

    /**
     * Motor y detección con IA prendidos; el envío automático, apagado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_el_motor(['deteccion' => true, 'envio_automatico' => false]);
    }

    /**
     * El lead escribe `$texto` por el webhook real y corre la detección con la IA simulada devolviendo `$respuesta`.
     *
     * @param string               $texto
     * @param array<string, mixed> $respuesta
     *
     * @return Lead
     */
    private function lead_que_escribe_y_se_detecta(string $texto, array $respuesta): Lead
    {
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DEL_LEAD]);
        $this->saliente_a_las($lead, 'Hola, ¿pudiste ver cómo funciona?', \Carbon\Carbon::now()->subHours(3)->format('Y-m-d H:i:s'));
        $this->fakear_la_ia_de_compromisos([$respuesta]);

        $this->postear_kapso(self::TELEFONO_DEL_LEAD, $texto)->assertStatus(200);

        $jobs = $this->jobs_encolados(DetectarCompromisoEnMensajeJob::class);
        $this->assertCount(1, $jobs, 'Precondición: el webhook despachó la detección.');
        $this->correr_job($jobs->last());

        return $lead;
    }

    /**
     * «Te aviso antes de la 1» (`esperar`, `hasta` 13:00): vence a las 13:00, no a las 12:00.
     *
     * @return void
     */
    public function test_esperar_hasta_la_una_vence_a_la_una(): void
    {
        $this->ir_a('2026-11-23 10:01:00');

        $lead = $this->lead_que_escribe_y_se_detecta('te aviso antes de la 1', [
            'hay_compromiso' => true, 'fecha' => '2026-11-23', 'accion' => 'esperar', 'hasta' => '13:00', 'cita' => 'te aviso antes de la 1',
        ]);

        $compromisos = $this->compromisos_de($lead, 'vigente');
        $this->assertCount(1, $compromisos);
        $this->assertSame('2026-11-23 13:00:00', $this->fecha_ar($compromisos->first()->vence_at), 'Esperar no se anticipa: vence en el plazo del lead.');
        $this->assertSame('13:00', $compromisos->first()->hora_hasta ?? null);
    }

    /**
     * «Escribime hasta la 1» (`escribir`): tampoco se anticipa.
     *
     * @return void
     */
    public function test_escribir_hasta_la_una_vence_a_la_una(): void
    {
        $this->ir_a('2026-11-23 10:01:00');

        $lead = $this->lead_que_escribe_y_se_detecta('escribime hoy hasta la 1', [
            'hay_compromiso' => true, 'fecha' => '2026-11-23', 'accion' => 'escribir', 'hasta' => '13:00', 'cita' => 'escribime hoy hasta la 1',
        ]);

        $this->assertSame('2026-11-23 13:00:00', $this->fecha_ar($this->compromisos_de($lead, 'vigente')->first()->vence_at));
    }

    /**
     * «Te escribo después de las 16» (`esperar`, `desde` 16:00): nunca antes de las 16; con el margen documentado vence a las 16:30.
     *
     * @return void
     */
    public function test_esperar_despues_de_las_16_no_vence_antes(): void
    {
        $this->ir_a('2026-11-26 12:00:00');

        $lead = $this->lead_que_escribe_y_se_detecta('el viernes te escribo después de las 16', [
            'hay_compromiso' => true, 'fecha' => '2026-11-27', 'accion' => 'esperar', 'desde' => '16:00', 'cita' => 'el viernes te escribo después de las 16',
        ]);

        $vence = $this->fecha_ar($this->compromisos_de($lead, 'vigente')->first()->vence_at);
        $this->assertSame('2026-11-27 16:30:00', $vence, 'No antes de las 16: se deja un margen de 30 minutos después.');
    }
}
