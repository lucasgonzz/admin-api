<?php

namespace Tests\Feature\SoporteMartin2511;

use App\Models\SupportCodexCase;
use App\Models\SupportCodexMission;
use App\Models\SupportTicket;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * CA1–CA6 de la misión `martin-vacios-verificacion` (ticket 165, Masquito).
 *
 * Un turno de Martín que termina con «sin respuesta» sobre un motivo que NO es un entrante del cliente (verificar
 * una entrega, avisar un avance…) tiene que dejar el ticket quieto —sin rojo— hasta que haya algo nuevo (mensaje,
 * cambio de la misión, otra misión) o pasen 12 horas. Antes, el atajo de repetición de `no_reply` devolvía 200
 * sin soltar la reserva (caso A) o el pedido caía en 409 `not_pending` (caso B) y Martín se despertaba cada 15 min.
 */
class SilencioSinEntranteTest extends TestCase
{
    use DatabaseTransactions;
    use SoporteMartinHelpers;

    /** Flags que el monitor real anuncia siempre en `claim` y en `pending`. */
    private $flags = ['supports_delivery_verification' => true, 'supports_mission_progress' => true];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparar_puente();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * Pide el no-respuesta con la reserva del claim.
     *
     * @param  SupportTicket        $ticket
     * @param  array<string, mixed> $claim
     * @param  array<string, mixed> $extra
     * @return \Illuminate\Testing\TestResponse
     */
    private function no_reply(SupportTicket $ticket, array $claim, array $extra = [])
    {
        return $this->postJson($this->base . '/tickets/' . $ticket->id . '/no-reply', array_merge([
            'lease_token' => $claim['lease_token'],
            'expected_message_id' => $claim['ticket']['expected_message_id'],
            'reason' => 'No hay nada nuevo que verificar todavía',
            'execution_id' => 'ejecucion-vacia',
            'thread_id' => 'thread-ticket-' . $ticket->id,
        ], $extra), $this->headers);
    }

    /**
     * Lista los ids de los tickets que `pending` ofrece al monitor real (con sus flags).
     *
     * @return array<int, int>
     */
    private function pending_ids(): array
    {
        $respuesta = $this->getJson($this->base . '/pending?supports_delivery_verification=1&supports_mission_progress=1', $this->headers)->assertOk();
        return array_map('intval', array_column($respuesta->json('tickets'), 'id'));
    }

    /**
     * Arma el caso B: misión instalada por la actualización nocturna sin verificar y último mensaje real = la
     * respuesta de Martín (no hay entrante sin atender).
     *
     * @param  SupportTicket $ticket
     * @return SupportCodexMission
     */
    private function mision_instalada_sin_verificar(SupportTicket $ticket): SupportCodexMission
    {
        $mission = $this->mision_con_evidencia($ticket);
        $mission->update(['installed_at' => now(), 'installed_schedule_id' => null]);
        return $mission;
    }

    public function test_reserva_vigente_no_es_repeticion_y_silencia_la_verificacion(): void
    {
        $ticket = $this->ticket();
        $mission = $this->mision_instalada_sin_verificar($ticket);
        // Antes, Martín dio por atendido sin respuesta un entrante del cliente (queda no_reply_message_id).
        $ack = $this->inbound($ticket, 'Dale, gracias');
        $this->no_reply($ticket, $this->claim($ticket))->assertOk()->assertJsonPath('replayed', false);
        $case_antes = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame($ack->id, (int) $case_antes->no_reply_message_id);

        // Ahora el motivo es la verificación de la entrega sobre el MISMO último mensaje (reserva nueva y vigente).
        $claim = $this->claim($ticket, $this->flags);

        $this->no_reply($ticket, $claim)->assertOk()
            ->assertJsonPath('registered', true)->assertJsonPath('replayed', false);

        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertNull($case->lease_hash);
        $this->assertNull($case->lease_expires_at);
        $this->assertSame($ack->id, (int) $case->handled_message_id);
        $this->assertSame($ack->id, (int) $case->no_reply_message_id);
        $this->assertSame($case_antes->no_reply_reason, $case->no_reply_reason);
        $this->assertSame('mission_delivery_verification', $case->quiet_reason);

        // Quieto ahora y también cuando vence la reserva vieja (a los +16 min).
        $this->assertNotContains($ticket->id, $this->pending_ids());
        Carbon::setTestNow(now()->addMinutes(16));
        $this->assertNotContains($ticket->id, $this->pending_ids());
    }

    public function test_turno_vacio_sobre_verificacion_de_entrega_deja_el_ticket_quieto_sin_rojo(): void
    {
        $ticket = $this->ticket();
        $this->mision_instalada_sin_verificar($ticket);
        $atencion_antes = $ticket->fresh()->support_attention_enabled;
        $this->assertContains($ticket->id, $this->pending_ids());
        $claim = $this->claim($ticket, $this->flags);

        $this->no_reply($ticket, $claim)->assertOk()
            ->assertJsonPath('registered', true)->assertJsonPath('replayed', false);

        $case = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame('mission_pending', $case->state);
        $this->assertSame($atencion_antes, $ticket->fresh()->support_attention_enabled);
        $this->assertNull($case->no_reply_message_id);
        $this->assertNull($case->lease_hash);
        $this->assertSame('mission_delivery_verification', $case->quiet_reason);
        $this->assertNotNull($case->quiet_until);
        $this->assertTrue($case->quiet_until->between(now()->addMinutes(11 * 60 + 59), now()->addMinutes(12 * 60 + 1)));
        $this->assertNotContains($ticket->id, $this->pending_ids());
        // Un claim directo tampoco lo toma.
        $ultimo = $claim['ticket']['expected_message_id'];
        $this->postJson($this->base . '/tickets/' . $ticket->id . '/claim', $this->flags + ['worker_id' => 'pc-lucas', 'expected_message_id' => $ultimo], $this->headers)
            ->assertStatus(409);
    }

    public function test_un_entrante_nuevo_reabre_el_ticket_silenciado(): void
    {
        $ticket = $this->ticket();
        $this->mision_instalada_sin_verificar($ticket);
        $this->no_reply($ticket, $this->claim($ticket, $this->flags))->assertOk()->assertJsonPath('replayed', false);
        $this->assertNotContains($ticket->id, $this->pending_ids());

        $this->inbound($ticket, 'Che, ¿lo pudieron mirar?');

        $respuesta = $this->getJson($this->base . '/pending?supports_delivery_verification=1&supports_mission_progress=1', $this->headers)->assertOk();
        $this->assertSame('inbound', collect($respuesta->json('tickets'))->firstWhere('id', $ticket->id)['reason']);
        $this->claim($ticket, $this->flags);
    }

    public function test_reinstalar_la_mision_reabre_y_verificarla_saca_el_motivo(): void
    {
        $ticket = $this->ticket();
        $mission = $this->mision_instalada_sin_verificar($ticket);
        $this->no_reply($ticket, $this->claim($ticket, $this->flags))->assertOk()->assertJsonPath('replayed', false);
        $this->assertNotContains($ticket->id, $this->pending_ids());

        // Reinstalación: cambia installed_at y la huella reabre el motivo.
        $mission->update(['installed_at' => now()->addMinutes(30)]);
        $respuesta = $this->getJson($this->base . '/pending?supports_delivery_verification=1&supports_mission_progress=1', $this->headers)->assertOk();
        $this->assertSame('mission_delivery_verification', collect($respuesta->json('tickets'))->firstWhere('id', $ticket->id)['reason']);

        // Verificada: el motivo desaparece como siempre.
        $mission->update(['delivery_verified_at' => now()]);
        $this->assertNotContains($ticket->id, $this->pending_ids());
    }

    public function test_el_silencio_vence_a_las_doce_horas(): void
    {
        $ticket = $this->ticket();
        $this->mision_instalada_sin_verificar($ticket);
        $this->no_reply($ticket, $this->claim($ticket, $this->flags))->assertOk()->assertJsonPath('replayed', false);
        $inicio = now()->copy();

        Carbon::setTestNow($inicio->copy()->addMinutes(11 * 60 + 59));
        $this->assertNotContains($ticket->id, $this->pending_ids());

        Carbon::setTestNow($inicio->copy()->addMinutes(12 * 60 + 1));
        $respuesta = $this->getJson($this->base . '/pending?supports_delivery_verification=1&supports_mission_progress=1', $this->headers)->assertOk();
        $this->assertSame('mission_delivery_verification', collect($respuesta->json('tickets'))->firstWhere('id', $ticket->id)['reason']);
    }

    public function test_repetir_el_silencio_es_idempotente(): void
    {
        $ticket = $this->ticket();
        $this->mision_instalada_sin_verificar($ticket);
        $claim = $this->claim($ticket, $this->flags);
        $this->no_reply($ticket, $claim)->assertOk()->assertJsonPath('replayed', false);
        $hasta = SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail()->quiet_until;
        $this->assertNotNull($hasta);

        // El monitor reintenta tras un corte con la misma reserva (ya soltada): no cambia nada.
        Carbon::setTestNow(now()->addMinutes(3));
        $this->no_reply($ticket, $claim)->assertOk()
            ->assertJsonPath('registered', true)->assertJsonPath('replayed', true);
        $this->assertTrue($hasta->equalTo(SupportCodexCase::where('support_ticket_id', $ticket->id)->firstOrFail()->quiet_until));
    }
}
