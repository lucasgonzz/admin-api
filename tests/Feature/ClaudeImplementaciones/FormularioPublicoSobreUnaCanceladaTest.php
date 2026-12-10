<?php

namespace Tests\Feature\ClaudeImplementaciones;

use App\Jobs\ProcessImplementationFormSubmit;
use App\Models\Implementation;
use App\Models\ImplementationMessage;
use App\Models\ImplementationStage;
use App\Services\ImplementationConversationService;
use Illuminate\Support\Facades\Queue;

/**
 * El formulario público NO puede mover una implementación cancelada (misión `cancelar-implementacion-auditable`,
 * ronda 2 tras el rechazo del revisor).
 *
 * Hallazgo: `POST api/form/implementation/{token}/submit` buscaba por token y no miraba el estado; el job que
 * encola (`ProcessImplementationFormSubmit` -> `handle_form_submitted`) marcaba la etapa 1 `completed` y, en modo
 * automático, mandaba WhatsApp y avanzaba a la etapa 2. Cancelar es pausar, no completar ni avanzar.
 *
 * Qué fija:
 *  - el submit sobre una cancelada responde sin escribir nada ni encolar el job (404 «Formulario no encontrado»,
 *    igual que un token inexistente: no revela el motivo interno);
 *  - el job y `handle_form_submitted` directo sobre una cancelada salen sin efectos (por si se encoló antes de cancelar);
 *  - una implementación abierta sigue andando igual (submit 200 + job encolado; el handle completa la etapa 1).
 */
class FormularioPublicoSobreUnaCanceladaTest extends BaseDeImplementaciones
{
    /**
     * Una implementación en la etapa 1 con cliente con teléfono, en el modo pedido.
     *
     * @param string $modo   `auto` o `manual`.
     * @param string $estado Estado de la implementación (`in_progress` o `cancelled`).
     *
     * @return Implementation
     */
    private function escenario(string $modo, string $estado): Implementation
    {
        $cliente = $this->crear_cliente('Formulario Gómez', ['phone' => '+5493415559999']);
        $cliente = $this->crear_las_dos_apis($cliente, 'formgomez');

        $implementacion = $this->crear_implementacion($cliente, ['automation_mode' => $modo]);

        if ($estado === 'cancelled') {
            $implementacion->status = Implementation::STATUS_CANCELADA;
            $implementacion->save();
        }

        return $implementacion->refresh();
    }

    /**
     * Foto de lo que el formulario podría mover: estado de las etapas, etapa actual, mensajes y envío del formulario.
     *
     * @param Implementation $implementacion La implementación.
     *
     * @return array<string, mixed>
     */
    private function foto(Implementation $implementacion): array
    {
        $fila = Implementation::find($implementacion->id);

        return [
            'status'            => (string) $fila->status,
            'current_stage'     => (int) $fila->current_stage,
            'form_submitted_at' => $fila->form_submitted_at,
            'etapas'            => ImplementationStage::where('implementation_id', $fila->id)->orderBy('stage_number')->pluck('status')->all(),
            'mensajes'          => ImplementationMessage::where('implementation_id', $fila->id)->count(),
        ];
    }

    /**
     * Envía el formulario público con una respuesta mínima.
     *
     * @param Implementation $implementacion La implementación.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function enviar_formulario(Implementation $implementacion)
    {
        return $this->postJson('/api/form/implementation/' . $implementacion->form_token . '/submit', [
            'fields' => ['business_name' => 'Kiosco de prueba'],
        ]);
    }

    /**
     * El submit sobre una cancelada no escribe ni encola, y no revela el motivo.
     *
     * @return void
     */
    public function test_el_submit_sobre_una_cancelada_no_escribe_ni_encola(): void
    {
        Queue::fake();
        $implementacion = $this->escenario('auto', 'cancelled');
        $antes          = $this->foto($implementacion);

        $respuesta = $this->enviar_formulario($implementacion);

        $respuesta->assertStatus(404);
        $respuesta->assertJson(['message' => 'Formulario no encontrado.']);
        $this->assertStringNotContainsString('cancel', strtolower($this->cuerpo($respuesta)), 'No se revela el motivo interno.');
        Queue::assertNotPushed(ProcessImplementationFormSubmit::class);
        $this->assertEquals($antes, $this->foto($implementacion), 'Nada cambia en la cancelada.');
        $this->assertNull(Implementation::find($implementacion->id)->form_submitted_at);
    }

    /**
     * El job que ya estaba encolado antes de cancelar no completa etapas ni manda nada (modo automático).
     *
     * @return void
     */
    public function test_el_job_sobre_una_cancelada_sale_sin_efectos(): void
    {
        $implementacion = $this->escenario('auto', 'cancelled');
        $antes          = $this->foto($implementacion);

        (new ProcessImplementationFormSubmit($implementacion->id))->handle();

        $this->assertEquals($antes, $this->foto($implementacion), 'El job no completa la etapa 1, no avanza ni manda mensajes.');
    }

    /**
     * `handle_form_submitted` directo sobre una cancelada tampoco hace nada, en ningún modo.
     *
     * @return void
     */
    public function test_handle_form_submitted_sobre_una_cancelada_no_hace_nada(): void
    {
        foreach (['auto', 'manual'] as $modo) {
            $implementacion = $this->escenario($modo, 'cancelled');
            $antes          = $this->foto($implementacion);

            (new ImplementationConversationService())->handle_form_submitted($implementacion);

            $this->assertEquals($antes, $this->foto($implementacion), 'Modo ' . $modo . ': sin efectos.');
        }
    }

    /**
     * Una implementación abierta sigue igual: el submit responde 200, marca el envío y encola el job.
     *
     * @return void
     */
    public function test_el_submit_sobre_una_abierta_sigue_andando(): void
    {
        Queue::fake();
        $implementacion = $this->escenario('manual', 'in_progress');

        $respuesta = $this->enviar_formulario($implementacion);

        $respuesta->assertStatus(200);
        $respuesta->assertJson(['success' => true]);
        Queue::assertPushed(ProcessImplementationFormSubmit::class);
        $this->assertNotNull(Implementation::find($implementacion->id)->form_submitted_at);
    }

    /**
     * El handle sobre una abierta (modo manual) sigue completando la etapa 1 sin avanzar.
     *
     * @return void
     */
    public function test_handle_form_submitted_sobre_una_abierta_completa_la_etapa_uno(): void
    {
        $implementacion = $this->escenario('manual', 'in_progress');

        (new ImplementationConversationService())->handle_form_submitted($implementacion);

        $foto = $this->foto($implementacion);
        $this->assertSame('completed', $foto['etapas'][0]);
        $this->assertSame(1, $foto['current_stage']);
        $this->assertSame('in_progress', $foto['status']);
    }
}
