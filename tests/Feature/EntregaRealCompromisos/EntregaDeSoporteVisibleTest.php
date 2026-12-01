<?php

namespace Tests\Feature\EntregaRealCompromisos;

use App\Models\AdminTask;
use App\Models\PruebaWhatsappEnvio;
use App\Models\SupportMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * RONDA 3 de la misión entrega-real-compromisos (pedido de Lucas vía Operador, 1/12/2026 12:55): la entrega REAL de un mensaje de soporte tiene
 * que ser visible y corregible por la API de Claude.
 *
 * El caso medido: los support_messages 3647 (ticket 197) y 3650 (ticket 206) recibieron `failed` 131042 de Kapso a las 11:05/11:06, pero el admin
 * (antes del deploy de la misión) dejó `delivered_at` = hora de aceptación y ningún estado de entrega fallido. Y `claude/query` de `support_message`
 * NO exponía `whatsapp_delivery_status`, `whatsapp_delivered_at` ni `whatsapp_seen_at`: un agente leía `delivered_at` como «entregado» aunque la
 * entrega real fuera `fallido`. «Aceptado por la API no es entregado».
 *
 * Qué cubre cada cosa (para no repetir lo que ya prueba {@see SoporteYHitosDeLaPruebaTest}):
 *  - Ya cubierto allí: `failed` guarda el motivo (CA-B1), hito `failed` → `revisar` (CA-B2/a), `delivered` posterior a `failed` sube sin duplicar el
 *    registro ni crear tareas y un `failed` posterior a `entregado` no baja (CA-B3/b), siete fallos = una alerta (CA-B4/c) y el carril de
 *    `prueba-envios/{id}/corregir` (CA-B5).
 *  - Acá: (1) la LECTURA por `claude/query` (columnas y filtros nuevos), (2) el `failed` TARDÍO sobre un mensaje con `delivered_at` y sin estado,
 *    el `failed` repetido y el aceptado sin webhook, y (3) el carril auditado `POST claude/support-messages/{id}/corregir-entrega` para los
 *    mensajes históricos, sin SQL.
 *
 * Datos sintéticos: nada real ni de salud.
 */
class EntregaDeSoporteVisibleTest extends BaseDeEntregaReal
{
    /**
     * Un mensaje saliente de soporte como los de producción antes del arreglo: la API lo aceptó (`delivered_at` = hora de aceptación) y no hay
     * ningún estado de entrega.
     *
     * @param int $horas_desde_la_aceptacion Hace cuántas horas fue aceptado.
     *
     * @return SupportMessage
     */
    private function mensaje_aceptado_sin_estado(int $horas_desde_la_aceptacion = 5): SupportMessage
    {
        $mensaje = $this->mensaje_de_soporte_con_wamid();
        DB::table('support_messages')->where('id', (int) $mensaje->id)->update([
            'delivered_at' => Carbon::now()->subHours($horas_desde_la_aceptacion)->format('Y-m-d H:i:s'),
        ]);

        return $mensaje->fresh();
    }

    /**
     * Lee `claude/query` de `support_message` con los parámetros dados.
     *
     * @param array<string, mixed> $parametros
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function consultar_mensajes(array $parametros)
    {
        return $this->getJson('/api/claude/query?' . http_build_query($parametros + ['model' => 'support_message']), $this->cabeceras_de_claude());
    }

    /**
     * Pide la corrección de entrega de un mensaje.
     *
     * @param int                  $id
     * @param array<string, mixed> $cuerpo
     * @param bool                 $con_clave
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function corregir_entrega(int $id, array $cuerpo, bool $con_clave = true)
    {
        $url = '/api/claude/support-messages/' . $id . '/corregir-entrega';

        return $con_clave ? $this->withHeaders($this->cabeceras_de_claude())->postJson($url, $cuerpo) : $this->postJson($url, $cuerpo);
    }

    /**
     * Cuerpo válido de una corrección a `fallido`.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function cuerpo_de_correccion(array $extra = []): array
    {
        return $extra + [
            'estado'      => 'fallido',
            'codigo'      => 131042,
            'texto'       => 'Business eligibility payment issue',
            'motivo'      => 'Kapso informó failed 131042 pero el admin quedó con delivered_at de la aceptación.',
            'solicitante' => 'operador',
        ];
    }

    // ------------------------------------------------------------------------------------------
    // (1) Lectura por claude/query
    // ------------------------------------------------------------------------------------------

    /**
     * Un mensaje con `delivered_at` seteado, `whatsapp_send_error` y `whatsapp_delivery_status = fallido` se lee por `claude/query` como FALLIDO
     * (no como entregado): las tres columnas nuevas viajan, el filtro `whatsapp_delivery_status=fallido` lo encuentra, `=entregado` no, y la
     * descripción deja claro que `delivered_at` no es entrega de WhatsApp.
     *
     * @return void
     */
    public function test_claude_query_lee_el_mensaje_como_fallido_y_no_como_entregado(): void
    {
        $fallido = $this->mensaje_aceptado_sin_estado();
        DB::table('support_messages')->where('id', (int) $fallido->id)->update([
            'whatsapp_delivery_status' => 'fallido',
            'whatsapp_send_error'      => 'Código 131042 — Business eligibility payment issue',
        ]);
        $entregado = $this->mensaje_aceptado_sin_estado();
        DB::table('support_messages')->where('id', (int) $entregado->id)->update([
            'whatsapp_delivery_status' => 'entregado',
            'whatsapp_delivered_at'    => Carbon::now()->subHours(4)->format('Y-m-d H:i:s'),
        ]);
        $sin_estado = $this->mensaje_aceptado_sin_estado();

        $todos = $this->consultar_mensajes(['ids' => implode(',', [$fallido->id, $entregado->id, $sin_estado->id])]);
        $todos->assertStatus(200);
        foreach (['whatsapp_delivery_status', 'whatsapp_delivered_at', 'whatsapp_seen_at'] as $columna) {
            $this->assertContains($columna, $todos->json('columnas'), 'Columna expuesta: ' . $columna);
        }

        $fila = collect($todos->json('data'))->firstWhere('id', (int) $fallido->id);
        $this->assertSame('fallido', $fila['whatsapp_delivery_status'], 'Un agente lo lee como fallido.');
        $this->assertNotNull($fila['delivered_at'], 'La hora de aceptación sigue ahí: es otra cosa.');
        $this->assertNull($fila['whatsapp_delivered_at'], 'La entrega real nunca ocurrió.');
        $this->assertStringStartsWith('Código 131042', (string) $fila['whatsapp_send_error']);

        $filtrado = $this->consultar_mensajes(['whatsapp_delivery_status' => 'fallido', 'ids' => implode(',', [$fallido->id, $entregado->id, $sin_estado->id])]);
        $filtrado->assertStatus(200);
        $this->assertSame([(int) $fallido->id], collect($filtrado->json('data'))->pluck('id')->all(), 'El filtro fallido trae sólo el fallido.');

        $sin_entrega = $this->consultar_mensajes(['sin_entrega_real' => 1, 'ids' => implode(',', [$fallido->id, $entregado->id, $sin_estado->id])]);
        $sin_entrega->assertStatus(200);
        $ids = collect($sin_entrega->json('data'))->pluck('id')->map(function ($id) {
            return (int) $id;
        })->sort()->values()->all();
        $this->assertSame([(int) $fallido->id, (int) $sin_estado->id], $ids, 'sin_entrega_real = nulo sobre whatsapp_delivered_at: el fallido y el aceptado sin webhook.');

        $this->consultar_mensajes(['whatsapp_delivery_status' => 'inventado'])->assertStatus(422);

        $descripcion = (string) config('claude_query.modelos.support_message.descripcion') . ' ' . (string) config('claude_query.modelos.support_message.nota');
        $this->assertStringContainsString('aceptado no es entregado', mb_strtolower($descripcion), 'La descripción lo dice.');
        $this->assertStringContainsString('whatsapp_delivery_status', $descripcion, 'Y señala dónde está la entrega real.');
    }

    // ------------------------------------------------------------------------------------------
    // (2) Webhook tardío, repetido y sin webhook
    // ------------------------------------------------------------------------------------------

    /**
     * `failed` TARDÍO (horas después de la aceptación) sobre un mensaje con `delivered_at` y sin estado: queda `fallido` con el código 131042,
     * `whatsapp_delivered_at` sigue nulo, una sola fila en `whatsapp_fallos_de_entrega`, y un `failed` repetido no duplica nada.
     *
     * @return void
     */
    public function test_failed_tardio_sobre_un_aceptado_queda_fallido_una_sola_vez(): void
    {
        $mensaje = $this->mensaje_aceptado_sin_estado(5);
        $wamid   = (string) $mensaje->whatsapp_message_id;
        $aceptado = $mensaje->delivered_at->format('Y-m-d H:i:s');

        $this->fallido($wamid);

        $fresco = $mensaje->fresh();
        $this->assertSame('fallido', (string) $fresco->whatsapp_delivery_status);
        $this->assertStringStartsWith('Código 131042', (string) $fresco->whatsapp_send_error);
        $this->assertNull($fresco->whatsapp_delivered_at, 'Un fallo no es una entrega.');
        $this->assertSame($aceptado, $fresco->delivered_at->format('Y-m-d H:i:s'), 'La hora de aceptación no se toca.');
        $this->assertSame(1, $this->fallos_registrados(['mensaje_id' => (int) $mensaje->id]));

        $this->avanzar(300);
        $this->fallido($wamid);
        $this->assertSame(1, $this->fallos_registrados(['mensaje_id' => (int) $mensaje->id]), 'El failed repetido no duplica el registro.');
        $this->assertSame('fallido', (string) $mensaje->fresh()->whatsapp_delivery_status);
        $this->assertNull($mensaje->fresh()->whatsapp_delivered_at);
    }

    /**
     * Un mensaje ACEPTADO por la API sin ningún webhook de estado queda con `whatsapp_delivered_at` y `whatsapp_delivery_status` nulos: no se lee
     * como entrega real aunque tenga `delivered_at`.
     *
     * @return void
     */
    public function test_aceptado_sin_webhook_no_es_entrega_real(): void
    {
        $mensaje = $this->mensaje_aceptado_sin_estado(3);

        $fresco = $mensaje->fresh();
        $this->assertNotNull($fresco->delivered_at);
        $this->assertNull($fresco->whatsapp_delivery_status);
        $this->assertNull($fresco->whatsapp_delivered_at);

        $fila = collect($this->consultar_mensajes(['ids' => (string) $mensaje->id])->json('data'))->first();
        $this->assertNull($fila['whatsapp_delivery_status'], 'Por claude/query tampoco figura como entregado.');
        $this->assertNull($fila['whatsapp_delivered_at']);
    }

    // ------------------------------------------------------------------------------------------
    // (3) Carril auditado sin SQL
    // ------------------------------------------------------------------------------------------

    /**
     * El carril exige la clave de Claude, 404 si el mensaje no existe, y valida motivo (mín. 10), solicitante y destino.
     *
     * @return void
     */
    public function test_carril_clave_404_y_validaciones(): void
    {
        $mensaje = $this->mensaje_aceptado_sin_estado();

        $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion(), false)->assertStatus(401);
        $this->corregir_entrega(99999999, $this->cuerpo_de_correccion())->assertStatus(404);

        $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion(['motivo' => 'corto']))->assertStatus(422)->assertJsonValidationErrors('motivo');
        $sin_solicitante = $this->cuerpo_de_correccion();
        unset($sin_solicitante['solicitante']);
        $this->corregir_entrega((int) $mensaje->id, $sin_solicitante)->assertStatus(422)->assertJsonValidationErrors('solicitante');
        $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion(['estado' => 'entregado']))->assertStatus(422)->assertJsonValidationErrors('estado');
        $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion(['codigo' => 'abc']))->assertStatus(422)->assertJsonValidationErrors('codigo');

        $this->assertNull($mensaje->fresh()->whatsapp_delivery_status, 'Nada de eso escribió.');
        $this->assertCount(0, $this->correcciones_auditadas('support_message'));
    }

    /**
     * `dry_run` por defecto TRUE: no escribe y dice qué haría; con `dry_run=false` corrige. No toca `delivered_at`, no setea
     * `whatsapp_delivered_at`, guarda el error con el formato de Meta, audita sin teléfonos y no envía NADA ni crea tareas ni registra racha.
     *
     * @return void
     */
    public function test_carril_simula_por_defecto_y_corrige_sin_enviar_nada(): void
    {
        $this->espiar_envios_de_whatsapp();
        $mensaje  = $this->mensaje_aceptado_sin_estado();
        $aceptado = $mensaje->delivered_at->format('Y-m-d H:i:s');
        $tareas   = AdminTask::query()->count();

        $simulado = $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion());
        $simulado->assertStatus(200);
        $simulado->assertJsonPath('dry_run', true);
        $this->assertNotNull($simulado->json('que_haria'));
        $this->assertNull($mensaje->fresh()->whatsapp_delivery_status, 'El dry_run no escribe.');
        $this->assertCount(0, $this->correcciones_auditadas('support_message'));

        $real = $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion(['dry_run' => false]));
        $real->assertStatus(200);
        $real->assertJsonPath('dry_run', false);

        $fresco = $mensaje->fresh();
        $this->assertSame('fallido', (string) $fresco->whatsapp_delivery_status);
        $this->assertSame('Código 131042 — Business eligibility payment issue', (string) $fresco->whatsapp_send_error, 'Mismo formato que WhatsappErrorDeMeta.');
        $this->assertSame($aceptado, $fresco->delivered_at->format('Y-m-d H:i:s'), 'delivered_at no se toca.');
        $this->assertNull($fresco->whatsapp_delivered_at, 'No se inventa una entrega real.');

        $auditoria = $this->correcciones_auditadas('support_message');
        $this->assertCount(1, $auditoria);
        $this->assertSame((int) $mensaje->id, (int) $auditoria->first()->objeto_id);
        $this->assertSame('operador', $auditoria->first()->solicitante);
        $this->assertStringContainsString('fallido', (string) $auditoria->first()->despues);
        $this->assertStringNotContainsString((string) $mensaje->ticket->whatsapp_phone, (string) $auditoria->first()->antes . (string) $auditoria->first()->despues, 'Sin teléfonos en la auditoría.');
        $this->assertStringNotContainsString('Distribuidora de prueba', (string) $auditoria->first()->antes . (string) $auditoria->first()->despues, 'Sin nombres en la auditoría.');

        $this->assertSame(0, $this->total_de_envios(), 'No envía NADA.');
        $this->assertSame($tareas, AdminTask::query()->count(), 'No crea tareas ni dispara la alerta de racha (es una corrección histórica).');
        $this->assertSame(0, $this->fallos_registrados(), 'No suma al registro de fallos seguidos.');
    }

    /**
     * Idempotente: repetir la misma corrección no duplica la auditoría ni cambia nada. Un `whatsapp_send_error` que ya existía no se pisa.
     *
     * @return void
     */
    public function test_carril_idempotente_y_no_pisa_el_error_existente(): void
    {
        $mensaje = $this->mensaje_aceptado_sin_estado();
        DB::table('support_messages')->where('id', (int) $mensaje->id)->update(['whatsapp_send_error' => 'Error previo guardado por otro camino']);
        $cuerpo = $this->cuerpo_de_correccion(['dry_run' => false]);

        $this->corregir_entrega((int) $mensaje->id, $cuerpo)->assertStatus(200);
        $this->assertSame('Error previo guardado por otro camino', (string) $mensaje->fresh()->whatsapp_send_error, 'No se pisa un error que ya estaba.');

        $repetida = $this->corregir_entrega((int) $mensaje->id, $cuerpo);
        $repetida->assertStatus(200);
        $repetida->assertJsonPath('ya_estaba', true);
        $this->assertCount(1, $this->correcciones_auditadas('support_message'), 'No hay una segunda fila de auditoría.');
        $this->assertSame('fallido', (string) $mensaje->fresh()->whatsapp_delivery_status);
    }

    /**
     * Un mensaje ya `entregado` o `leido` con `whatsapp_delivered_at` real es 409: no se pisa una entrega real.
     *
     * @return void
     */
    public function test_carril_no_pisa_una_entrega_real(): void
    {
        $mensaje = $this->mensaje_aceptado_sin_estado();
        $this->entregado((string) $mensaje->whatsapp_message_id);
        $this->assertNotNull($mensaje->fresh()->whatsapp_delivered_at, 'Precondición: entrega real.');

        $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion(['dry_run' => false]))->assertStatus(409);
        $this->corregir_entrega((int) $mensaje->id, $this->cuerpo_de_correccion())->assertStatus(409);
        $this->assertSame('entregado', (string) $mensaje->fresh()->whatsapp_delivery_status);
        $this->assertCount(0, $this->correcciones_auditadas('support_message'));

        $leido = $this->mensaje_aceptado_sin_estado();
        $this->leido((string) $leido->whatsapp_message_id);
        $this->corregir_entrega((int) $leido->id, $this->cuerpo_de_correccion(['dry_run' => false]))->assertStatus(409);
        $this->assertSame('leido', (string) $leido->fresh()->whatsapp_delivery_status);
    }

    /**
     * Sólo mensajes SALIENTES de admin con `whatsapp_message_id`: uno entrante o uno sin wamid es 422 y no se escribe nada.
     *
     * @return void
     */
    public function test_carril_solo_mensajes_salientes_con_wamid(): void
    {
        $entrante = $this->mensaje_aceptado_sin_estado();
        DB::table('support_messages')->where('id', (int) $entrante->id)->update(['sender_type' => 'user']);
        $sin_wamid = $this->mensaje_aceptado_sin_estado();
        DB::table('support_messages')->where('id', (int) $sin_wamid->id)->update(['whatsapp_message_id' => null]);

        $this->corregir_entrega((int) $entrante->id, $this->cuerpo_de_correccion(['dry_run' => false]))->assertStatus(422);
        $this->corregir_entrega((int) $sin_wamid->id, $this->cuerpo_de_correccion(['dry_run' => false]))->assertStatus(422);

        $this->assertNull($entrante->fresh()->whatsapp_delivery_status);
        $this->assertNull($sin_wamid->fresh()->whatsapp_delivery_status);
        $this->assertCount(0, $this->correcciones_auditadas('support_message'));
    }

    /**
     * Si el mensaje es el empujón de un hito de la prueba (fila `enviado`), la corrección marca la fila en `revisar`, con el motivo de Meta.
     *
     * @return void
     */
    public function test_carril_marca_el_hito_para_revisar(): void
    {
        list($negocio, $lead) = $this->negocio_en_prueba_con_bienvenida();
        $resultado = app(\App\Services\PruebaWhatsappService::class)->empujar($negocio, $lead);
        $this->assertSame('enviado', $resultado['estado'], 'Precondición: el hito sale.');
        $fila = PruebaWhatsappEnvio::query()->where('client_id', (int) $negocio->id)->where('plantilla', 'like', 'cc_prueba_paso_%')->orderByDesc('id')->first();
        $this->assertNotNull($fila);
        $this->assertSame('enviado', (string) $fila->estado);

        $this->corregir_entrega((int) $fila->support_message_id, $this->cuerpo_de_correccion(['dry_run' => false]))->assertStatus(200);

        $this->assertSame('revisar', (string) $fila->fresh()->estado, 'El hito que Meta no entregó deja de contar como avisado.');
        $this->assertStringContainsString('131042', (string) $fila->fresh()->detalle);
        $this->assertSame('fallido', (string) SupportMessage::query()->find((int) $fila->support_message_id)->whatsapp_delivery_status);
    }

    /**
     * El carril está en el catálogo de `claude/*`: la ruta de la API figura en `config/claude_catalog.php`.
     *
     * @return void
     */
    public function test_carril_figura_en_el_catalogo(): void
    {
        $this->assertArrayHasKey('POST api/claude/support-messages/{id}/corregir-entrega', config('claude_catalog.endpoints'));
    }
}
