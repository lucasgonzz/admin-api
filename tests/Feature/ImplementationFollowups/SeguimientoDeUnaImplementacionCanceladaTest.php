<?php

namespace Tests\Feature\ImplementationFollowups;

use App\Models\Implementation;
use App\Models\ImplementationFollowup;
use App\Models\ImplementationFollowupEvent;
use Carbon\Carbon;

/**
 * Qué pasa con el seguimiento proactivo (`implementation_followups`) cuando se cancela o se reabre una
 * implementación de sistema (misión `cancelar-implementacion-auditable`, criterios CA10 y la parte del seguimiento
 * de CA11).
 *
 * La regla: cancelar PAUSA el seguimiento (no lo da por terminado ni como perdido) para que Martín no le siga
 * escribiendo a un cliente que no está en implementación; reabrir lo reanuda. El reloj de las corridas
 * (`implementaciones:seguimientos`) respeta la pausa mientras la implementación siga cancelada.
 *
 * Reloj fijo el miércoles 11/11/2026 a las 11:00 de Argentina (el de `BaseDeSeguimientos`).
 *
 * Hoy fallan: la ruta `claude/implementations/{id}/cancel` no existe (404) y `cancelled` no es un estado válido.
 */
class SeguimientoDeUnaImplementacionCanceladaTest extends BaseDeSeguimientos
{
    const BASE = '/api/claude/support-codex/implementation-followups/';
    const ZONA = 'America/Argentina/Buenos_Aires';

    /** Motivo que deja la pausa por cancelación en el seguimiento. */
    const MOTIVO_DE_LA_PAUSA = 'implementación cancelada en el admin';

    /**
     * Cancela por la ruta real (de verdad: `dry_run=false`).
     *
     * @param Implementation       $implementacion La implementación.
     * @param array<string, mixed> $cuerpo         Lo que se pisa sobre el cuerpo válido.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function cancelar(Implementation $implementacion, array $cuerpo = [])
    {
        return $this->postJson('/api/claude/implementations/' . $implementacion->id . '/cancel', array_merge([
            'reason'  => 'Creada por error: el cliente sólo compró agentes',
            'author'  => 'lucas',
            'origin'  => 'claude',
            'dry_run' => false,
        ], $cuerpo), $this->headers());
    }

    /**
     * Reabre por la ruta real (de verdad: `dry_run=false`).
     *
     * @param Implementation $implementacion La implementación.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function reabrir(Implementation $implementacion)
    {
        return $this->postJson('/api/claude/implementations/' . $implementacion->id . '/reopen', [
            'reason'  => 'Era otra implementación',
            'author'  => 'lucas',
            'dry_run' => false,
        ], $this->headers());
    }

    /**
     * Mueve el reloj.
     *
     * @param string $cuando Fecha y hora en Argentina.
     *
     * @return void
     */
    private function reloj(string $cuando): void
    {
        Carbon::setTestNow(Carbon::parse($cuando, self::ZONA));
    }

    /**
     * Cuándo vence el seguimiento, en hora de Argentina.
     *
     * @param ImplementationFollowup $followup El seguimiento.
     *
     * @return string
     */
    private function proximo(ImplementationFollowup $followup): string
    {
        return $followup->refresh()->next_due_at->setTimezone(self::ZONA)->format('Y-m-d H:i');
    }

    /**
     * Los ids de los seguimientos que se ofrecen a Martín.
     *
     * @return array<int, int>
     */
    private function ofrecidos(): array
    {
        return array_map('intval', array_column($this->getJson(self::BASE . 'pending', $this->headers())->assertOk()->json('followups'), 'id'));
    }

    /**
     * CA10. Cancelar pausa el seguimiento `activo` SIN terminarlo: el simulacro no lo toca; el real lo deja
     * `pausado`, sin fecha de fin de pausa, con el motivo de la cancelación y un evento `pausado` con
     * `data.motivo = implementacion_cancelada`. No se ofrece a Martín ni siquiera después de correr el reloj, un día
     * hábil más tarde; y si alguien lo reactiva a mano con la implementación aún cancelada, la próxima corrida lo
     * vuelve a pausar.
     *
     * @return void
     */
    public function test_cancelar_pausa_el_seguimiento_activo_sin_terminarlo(): void
    {
        [$client, $implementation] = $this->escenario();
        $followup = $this->seguimiento($client, $implementation);
        $this->assertSame([(int) $followup->id], $this->ofrecidos(), 'Punto de partida: vencido y ofrecido.');

        /* Simulacro (sin dry_run): no cambia nada. */
        $this->postJson('/api/claude/implementations/' . $implementation->id . '/cancel', [
            'reason' => 'Creada por error: el cliente sólo compró agentes', 'author' => 'lucas',
        ], $this->headers())->assertStatus(200)->assertJsonPath('dry_run', true);
        $this->assertSame('activo', $followup->refresh()->status);

        /* Real. */
        $this->cancelar($implementation)->assertStatus(200);

        $followup->refresh();
        $this->assertSame('pausado', $followup->status);
        $this->assertNotSame('terminado', $followup->status);
        $this->assertNull($followup->paused_until);
        $this->assertSame(self::MOTIVO_DE_LA_PAUSA, $followup->pause_reason);

        $eventos = $this->eventos($followup, ImplementationFollowupEvent::KIND_PAUSADO);
        $this->assertCount(1, $eventos);
        $this->assertSame('implementacion_cancelada', $eventos[0]->data['motivo']);
        $this->assertSame([], $this->ofrecidos(), 'Un seguimiento pausado por cancelación no se le ofrece a Martín.');

        /* La corrida del reloj, hoy y un día hábil después, no lo reactiva ni lo termina. */
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertSame('pausado', $followup->refresh()->status);
        $this->reloj('2026-11-12 11:00:00');
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertSame('pausado', $followup->refresh()->status);
        $this->assertSame([], $this->ofrecidos());
        $this->assertCount(1, $this->eventos($followup, ImplementationFollowupEvent::KIND_PAUSADO), 'No se repite el evento.');

        /* Alguien lo reactiva a mano con la implementación todavía cancelada: la próxima corrida lo vuelve a pausar. */
        $followup->status       = ImplementationFollowup::STATUS_ACTIVO;
        $followup->pause_reason = null;
        $followup->save();
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertSame('pausado', $followup->refresh()->status);
        $this->assertSame(self::MOTIVO_DE_LA_PAUSA, $followup->pause_reason);
    }

    /**
     * CA10. Uno `frenado` también pasa a `pausado` (sale de la lista de los que se atienden); uno `terminado` no
     * cambia: la cancelación jamás toca un seguimiento ya cerrado.
     *
     * @return void
     */
    public function test_cancelar_pausa_uno_frenado_y_no_toca_uno_terminado(): void
    {
        [$client, $implementation] = $this->escenario();
        $frenado = $this->seguimiento($client, $implementation, ['status' => ImplementationFollowup::STATUS_FRENADO]);

        $this->cancelar($implementation)->assertStatus(200);

        $this->assertSame('pausado', $frenado->refresh()->status);
        $this->assertSame(self::MOTIVO_DE_LA_PAUSA, $frenado->pause_reason);

        [$otro_cliente, $otra_implementacion] = $this->escenario();
        $terminado = $this->seguimiento($otro_cliente, $otra_implementacion, ['status' => ImplementationFollowup::STATUS_TERMINADO]);

        $this->cancelar($otra_implementacion)->assertStatus(200);

        $terminado->refresh();
        $this->assertSame('terminado', $terminado->status);
        $this->assertNull($terminado->pause_reason);
        $this->assertCount(0, $this->eventos($terminado, ImplementationFollowupEvent::KIND_PAUSADO));
    }

    /**
     * CA10. El seguimiento sin implementación asignada (`implementation_id` null) se resuelve contra la última del
     * cliente: al cancelarla, también se pausa.
     *
     * @return void
     */
    public function test_un_seguimiento_sin_implementacion_asignada_tambien_se_pausa(): void
    {
        [$client, $implementation] = $this->escenario();
        $followup = $this->seguimiento($client, null);

        $this->cancelar($implementation)->assertStatus(200);

        $this->assertSame('pausado', $followup->refresh()->status);
        $this->assertSame(self::MOTIVO_DE_LA_PAUSA, $followup->pause_reason);
    }

    /**
     * CA10. El reloj no lo reactiva mientras siga cancelada: aun si el seguimiento ya pausado tuviera la fecha de
     * pausa vencida, la corrida del reloj no lo pasa a `activo` ni a `terminado` y no lo ofrece.
     *
     * @return void
     */
    public function test_el_reloj_no_lo_reactiva_mientras_siga_cancelada(): void
    {
        [$client, $implementation] = $this->escenario();
        $followup = $this->seguimiento($client, $implementation);
        $this->cancelar($implementation)->assertStatus(200);

        /* Pasan varios días hábiles con la implementación cancelada. */
        foreach (['2026-11-13 11:00:00', '2026-11-16 11:00:00', '2026-11-20 11:00:00'] as $cuando) {
            $this->reloj($cuando);
            $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
            $followup->refresh();
            $this->assertSame('pausado', $followup->status, 'El ' . $cuando . ' sigue pausado.');
            $this->assertNull($followup->paused_until);
        }

        $this->assertSame([], $this->ofrecidos());
        $this->assertCount(0, $this->eventos($followup, ImplementationFollowupEvent::KIND_REANUDADO));
    }

    /**
     * CA11. Reabrir reanuda el seguimiento que pausó la cancelación: vuelve a `activo` sin motivo de pausa, con el
     * próximo aviso a dos días hábiles a las 10:00, y deja un evento `reanudado`. Si la implementación estaba
     * pausada antes de cancelarla, al reabrir vuelve a `paused` y el seguimiento sigue `pausado`.
     *
     * @return void
     */
    public function test_reabrir_reanuda_el_seguimiento(): void
    {
        [$client, $implementation] = $this->escenario();
        $followup = $this->seguimiento($client, $implementation);
        $this->cancelar($implementation)->assertStatus(200);
        $this->assertSame('pausado', $followup->refresh()->status);

        $this->reabrir($implementation)->assertStatus(200);

        $followup->refresh();
        $this->assertSame('in_progress', Implementation::find($implementation->id)->status);
        $this->assertSame('activo', $followup->status);
        $this->assertNull($followup->pause_reason);
        $this->assertNull($followup->paused_until);
        /* Miércoles 11/11 11:00 + 2 días hábiles = viernes 13/11 a las 10:00. */
        $this->assertSame('2026-11-13 10:00', $this->proximo($followup));
        $this->assertCount(1, $this->eventos($followup, ImplementationFollowupEvent::KIND_REANUDADO));

        /* Cancelada desde una implementación pausada: al reabrir sigue pausada y el seguimiento también. */
        [$otro_cliente, $pausada] = $this->escenario();
        $pausada->status = 'paused';
        $pausada->save();
        $otro_seguimiento = $this->seguimiento($otro_cliente, $pausada);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertSame('pausado', $otro_seguimiento->refresh()->status);

        $this->cancelar($pausada)->assertStatus(200);
        $this->reabrir($pausada)->assertStatus(200);

        $this->assertSame('paused', Implementation::find($pausada->id)->status);
        $this->assertSame('pausado', $otro_seguimiento->refresh()->status);
        $this->assertCount(0, $this->eventos($otro_seguimiento, ImplementationFollowupEvent::KIND_REANUDADO));
    }
}
