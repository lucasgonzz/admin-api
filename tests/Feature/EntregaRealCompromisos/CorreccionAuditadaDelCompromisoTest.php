<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminTask;
use App\Models\LeadMessage;
use App\Services\ClaudeCatalogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * CA15 y CA16 de la misión entrega-real-compromisos: el carril AUDITABLE para corregir un compromiso (la corrección del
 * compromiso #2 de producción NO va por SQL ni por tinker).
 *
 * `POST claude/lead-compromisos/{id}/corregir` con `status` (sólo revisar, cumplido o cancelado: nunca `ejecutado`, que lo da
 * una entrega real, ni los estados que re-arman el motor), `motivo` y `solicitante` obligatorios, `dry_run` por defecto TRUE,
 * idempotente, con una fila de `correcciones_auditadas` y SIN enviar nada, sin crear mensajes ni tareas. El compromiso del
 * fixture es sintético: la forma del caso real (`ejecutado` con su mensaje `fallido`), sin ningún dato real.
 *
 * Hoy están EN ROJO: la ruta no existe (404 donde se espera 401/200/409/422).
 */
class CorreccionAuditadaDelCompromisoTest extends BaseDeEntregaReal
{
    /**
     * Compromiso sintético con la forma del caso real: `ejecutado`, con un mensaje saliente cuya entrega FALLÓ y sin motivo
     * guardado.
     *
     * @return array{0: \App\Models\Lead, 1: int, 2: LeadMessage} Lead, id del compromiso y el mensaje fallido.
     */
    private function compromiso_ejecutado_con_mensaje_fallido(): array
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_prueba();
        $fila = $this->crear_compromiso_por_el_panel($lead, [
            'vence_at' => self::VIERNES, 'accion' => 'escribir', 'resumen' => 'Retomar lo del local y la carga doble.',
        ]);
        $mensaje = $this->mensaje_de_sistema($lead, 'Mensaje de prueba del compromiso.', 'lead_compromiso');
        DB::table('lead_messages')->where('id', (int) $mensaje->id)->update(['whatsapp_delivery_status' => 'fallido', 'whatsapp_send_error' => null]);
        DB::table('lead_compromisos')->where('id', (int) $fila->id)->update([
            'status' => 'ejecutado', 'lead_message_id' => (int) $mensaje->id, 'ejecutado_at' => now(), 'resultado' => 'Mensaje enviado.',
        ]);

        return [$lead, (int) $fila->id, LeadMessage::query()->find((int) $mensaje->id)];
    }

    /**
     * Pide la corrección por la ruta de Claude.
     *
     * @param int                  $id
     * @param array<string, mixed> $cuerpo   Pisa el cuerpo válido por defecto (sin `dry_run`: el default es true).
     * @param bool                 $con_clave Si manda la clave de Claude.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function corregir(int $id, array $cuerpo = [], bool $con_clave = true)
    {
        $cuerpo = array_merge([
            'status'        => 'cumplido',
            'motivo'        => 'Envío por plantilla fallido (error de la cuenta de WhatsApp). Contacto retomado por Lucas por su WhatsApp personal.',
            'solicitante'   => 'operador',
            'entrega_error' => 'Código 131042 — Business eligibility payment issue',
        ], $cuerpo);

        if (! $con_clave) {
            return $this->postJson('/api/claude/lead-compromisos/' . $id . '/corregir', $cuerpo);
        }

        return $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/lead-compromisos/' . $id . '/corregir', $cuerpo);
    }

    /**
     * CA15. Sin la clave de Claude (o con una equivocada): 401.
     *
     * @return void
     */
    public function test_sin_clave_401(): void
    {
        list($lead, $id) = $this->compromiso_ejecutado_con_mensaje_fallido();

        $this->corregir($id, [], false)->assertStatus(401);
        $this->withHeaders(['X-Claude-Task-Key' => 'clave-equivocada', 'Accept' => 'application/json'])
            ->postJson('/api/claude/lead-compromisos/' . $id . '/corregir', ['status' => 'cumplido', 'motivo' => 'x', 'solicitante' => 'y'])
            ->assertStatus(401);
    }

    /**
     * CA15. Sin `motivo` o sin `solicitante`: 422 con el error en ese campo.
     *
     * @return void
     */
    public function test_valida_motivo_y_solicitante(): void
    {
        list($lead, $id) = $this->compromiso_ejecutado_con_mensaje_fallido();

        $sin_motivo = $this->corregir($id, ['motivo' => '', 'dry_run' => false]);
        $sin_motivo->assertStatus(422);
        $sin_motivo->assertJsonValidationErrors('motivo');

        $sin_solicitante = $this->corregir($id, ['solicitante' => '', 'dry_run' => false]);
        $sin_solicitante->assertStatus(422);
        $sin_solicitante->assertJsonValidationErrors('solicitante');

        $this->assertSame('ejecutado', $this->compromiso($id)->status, 'Nada cambió.');
    }

    /**
     * CA15. Sin `dry_run` el pedido es una SIMULACIÓN: 200 con `dry_run: true`, lo que haría, y nada cambió.
     *
     * @return void
     */
    public function test_dry_run_por_defecto(): void
    {
        list($lead, $id) = $this->compromiso_ejecutado_con_mensaje_fallido();

        $respuesta = $this->corregir($id);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('dry_run', true);
        $respuesta->assertJsonPath('que_haria.status_actual', 'ejecutado');
        $respuesta->assertJsonPath('que_haria.pasaria_a', 'cumplido');
        $this->assertSame('ejecutado', $this->compromiso($id)->status, 'El dry_run no escribe.');
        $this->assertCount(0, $this->correcciones_auditadas(), 'Ni deja auditoría.');
    }

    /**
     * CA15. `ejecutado` (sólo lo da una entrega real) y `vigente` (re-armaría el motor) no son destinos válidos: 422 en `status`.
     *
     * @return void
     */
    public function test_destinos_prohibidos(): void
    {
        list($lead, $id) = $this->compromiso_ejecutado_con_mensaje_fallido();

        foreach (['ejecutado', 'vigente', 'procesando', 'esperando'] as $prohibido) {
            $respuesta = $this->corregir($id, ['status' => $prohibido, 'dry_run' => false]);
            $respuesta->assertStatus(422);
            $respuesta->assertJsonValidationErrors('status');
        }

        $this->assertSame('ejecutado', $this->compromiso($id)->status);
    }

    /**
     * CA15. `dry_run=false` y `status=cumplido`: el compromiso queda `cumplido` con la entrega `fallido`; el motivo de Meta
     * queda en el compromiso y en el mensaje; UNA fila de auditoría con el antes/después, el motivo y el solicitante; y NO se
     * envió nada, no hay mensajes ni tareas nuevas ni pedidos HTTP.
     *
     * @return void
     */
    public function test_corrige_a_cumplido_con_auditoria_sin_enviar_nada(): void
    {
        list($lead, $id, $mensaje) = $this->compromiso_ejecutado_con_mensaje_fallido();
        $mensajes_antes = LeadMessage::query()->count();
        $tareas_antes   = AdminTask::query()->count();
        $envios_antes   = $this->total_de_envios();
        $pedidos_antes  = count(Http::recorded());

        $respuesta = $this->corregir($id, ['dry_run' => false]);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('dry_run', false);

        $compromiso = $this->compromiso($id);
        $this->assertSame('cumplido', $compromiso->status);
        $this->assertSame('fallido', $this->columna($compromiso, 'entrega'), 'La verdad del envío: falló.');
        $this->assertSame('Código 131042 — Business eligibility payment issue', (string) $this->columna($compromiso, 'entrega_error'));
        $this->assertSame('Código 131042 — Business eligibility payment issue', (string) $mensaje->fresh()->whatsapp_send_error, 'El motivo también queda en el mensaje.');

        $auditoria = $this->correcciones_auditadas('lead_compromiso');
        $this->assertCount(1, $auditoria, 'Una fila de auditoría.');
        $fila = $auditoria->first();
        $this->assertSame($id, (int) $fila->objeto_id);
        $this->assertSame('corregir', $fila->accion);
        $this->assertSame('operador', $fila->solicitante);
        $this->assertStringContainsString('Contacto retomado por Lucas', (string) $fila->motivo);
        $this->assertSame('ejecutado', (string) json_decode((string) $fila->antes, true)['status']);
        $this->assertSame('cumplido', (string) json_decode((string) $fila->despues, true)['status']);

        $this->assertSame($mensajes_antes, LeadMessage::query()->count(), 'No se creó ningún mensaje.');
        $this->assertSame($tareas_antes, AdminTask::query()->count(), 'Ni ninguna tarea.');
        $this->assertSame($envios_antes, $this->total_de_envios(), 'No salió nada por WhatsApp.');
        $this->assertSame($pedidos_antes, count(Http::recorded()), 'Ni un pedido HTTP.');
    }

    /**
     * CA15. Repetir la misma corrección es idempotente: 200 con `ya_estaba: true` y sigue habiendo UNA sola fila de auditoría.
     *
     * @return void
     */
    public function test_idempotente(): void
    {
        list($lead, $id) = $this->compromiso_ejecutado_con_mensaje_fallido();
        $this->corregir($id, ['dry_run' => false])->assertStatus(200);

        $otra = $this->corregir($id, ['dry_run' => false]);

        $otra->assertStatus(200);
        $otra->assertJsonPath('ya_estaba', true);
        $this->assertCount(1, $this->correcciones_auditadas('lead_compromiso'), 'No hay una segunda fila.');
        $this->assertSame('cumplido', $this->compromiso($id)->status);
    }

    /**
     * CA15. Después de corregir a `cumplido` el compromiso ya no está en `revisar`: `reintentar` da 422 `no_esta_en_revisar` y
     * no se reenvía nada a nadie.
     *
     * @return void
     */
    public function test_despues_de_corregir_no_se_puede_reintentar(): void
    {
        list($lead, $id) = $this->compromiso_ejecutado_con_mensaje_fallido();
        $this->corregir($id, ['dry_run' => false])->assertStatus(200);
        $envios_antes = $this->total_de_envios();

        $respuesta = $this->withHeaders($this->cabeceras_de_claude())->postJson('/api/claude/lead-compromisos/' . $id . '/reintentar', [
            'motivo' => 'Intento de reenvío después de corregir.', 'solicitante' => 'operador',
            'confirmo_sin_contacto_por_otro_canal' => true, 'dry_run' => false,
        ]);

        $respuesta->assertStatus(422);
        $this->assertContains('no_esta_en_revisar', (array) $respuesta->json('motivos'));
        $this->assertSame($envios_antes, $this->total_de_envios());
    }

    /**
     * CA15. Un compromiso `vigente` (todavía no corrió) no se corrige por este carril: 409 (hay que cancelarlo o esperar al
     * comando).
     *
     * @return void
     */
    public function test_vigente_409(): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_prueba();
        $fila = $this->crear_compromiso_por_el_panel($lead, ['vence_at' => self::VIERNES, 'accion' => 'escribir', 'resumen' => 'Retomar lo del local.']);

        $respuesta = $this->corregir((int) $fila->id, ['dry_run' => false]);

        $respuesta->assertStatus(409);
        $this->assertSame('vigente', $this->compromiso((int) $fila->id)->status);
    }

    /**
     * CA16. Las rutas nuevas están en el catálogo de Claude (no quedan «sin descripción») y `escribe_lucas` está documentado en
     * el alta de compromisos.
     *
     * @return void
     */
    public function test_las_rutas_nuevas_estan_en_el_catalogo(): void
    {
        $servicio = app(ClaudeCatalogService::class);
        $sin_descripcion = (array) $servicio->cotejar()['sin_descripcion'];

        foreach (['POST api/claude/lead-compromisos/{id}/corregir', 'POST api/claude/lead-compromisos/{id}/reintentar'] as $ruta) {
            $this->assertArrayHasKey($ruta, $servicio->rutas_registradas(), 'La ruta existe: ' . $ruta);
            $this->assertNotContains($ruta, $sin_descripcion, 'La ruta está descripta en el catálogo: ' . $ruta);
        }

        $declaradas = $servicio->declaraciones();
        $this->assertArrayHasKey('POST api/claude/leads/{id}/compromisos', $declaradas);
        $this->assertStringContainsString('escribe_lucas', json_encode($declaradas['POST api/claude/leads/{id}/compromisos'], JSON_UNESCAPED_UNICODE), 'escribe_lucas está documentado en el alta de compromisos.');
    }
}
