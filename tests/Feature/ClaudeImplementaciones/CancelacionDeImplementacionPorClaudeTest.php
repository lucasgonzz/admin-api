<?php

namespace Tests\Feature\ClaudeImplementaciones;

use App\Models\AgentImplementation;
use App\Models\AgentImplementationEvent;
use App\Models\Client;
use App\Models\ClientAssistantMessage;
use App\Models\Implementation;
use App\Models\ImplementationMail;
use App\Models\ImplementationMessage;
use App\Models\ImplementationStage;
use App\Services\AvisoDeActualizacionService;
use App\Services\ImplementationFollowups\ImplementationFollowupService;
use Illuminate\Support\Facades\DB;

/**
 * Cancelación y reapertura AUDITABLES de una implementación de sistema por Claude
 * (`POST claude/implementations/{id}/cancel` y `.../reopen`), misión `cancelar-implementacion-auditable`.
 *
 * Caso real que la motiva: la implementación de un cliente que sólo compró agentes se creó por error y no
 * había forma de cerrarla sin borrarla (perdiendo el historial) ni de completarla (mintiendo que se hizo).
 * Estos tests fijan los criterios CA1 a CA9 y CA11 a CA14 del PLAN:
 *
 *  - cancelar NO borra filas ni completa nada (etapas, mensajes, mails y acciones quedan como estaban);
 *  - deja un evento auditable en `implementation_events`, visible en el estado y en el listado;
 *  - es idempotente, reversible (`reopen` al estado previo) y rechaza una completada (422);
 *  - sobre una cancelada ninguna escritura opera (409 `implementacion_cancelada`);
 *  - no toca la implementación de agentes, al cliente ni al asistente del cliente.
 *
 * El estado guardado es `cancelled` (en inglés, como el resto de `implementations.status`).
 *
 * Hoy fallan TODOS por el motivo esperado: las rutas `cancel` y `reopen` no existen (404), el valor
 * `cancelled` no está en el ENUM de `implementations.status` y la tabla `implementation_events` no existe.
 * Los chequeos del seguimiento asociado (CA10 y la parte del seguimiento de CA11) están en
 * `Tests\Feature\ImplementationFollowups\SeguimientoDeUnaImplementacionCanceladaTest`.
 */
class CancelacionDeImplementacionPorClaudeTest extends BaseDeImplementaciones
{
    /** Motivo real del pedido, con acento y todo. */
    const MOTIVO = 'Creada por error: el cliente sólo compró agentes';

    /* ------------------------------------------------------------------------------------------
     | Escenario y helpers
     |----------------------------------------------------------------------------------------- */

    /**
     * El escenario base, como el caso real: un cliente activo con sus dos APIs, una implementación `in_progress`
     * en la etapa 1 de 7 (la 1 en curso, la 2 a la 7 pendientes), una acción registrada en la etapa 1, dos
     * mensajes del hilo, un mail del hito y una implementación de agentes del mismo cliente en curso.
     *
     * @return array{cliente: Client, implementacion: Implementation, agentes: AgentImplementation}
     */
    private function escenario(): array
    {
        $cliente = $this->crear_cliente('San Blas Gómez', ['phone' => '+5493415558888', 'email' => 'sanblas@ejemplo.test']);
        $cliente = $this->crear_las_dos_apis($cliente, 'sanblas');

        $implementacion = $this->crear_implementacion($cliente);

        $this->escribir_data_de_la_etapa($implementacion, 1, ['actions' => [
            ['accion' => 'nota', 'canal' => 'otro', 'texto' => 'Se habló con el dueño', 'at' => now()->toISOString()],
        ]]);

        $this->crear_mensaje($implementacion, 'outbound', now()->subDays(2), 'waweb-uno', 'Hola, soy Lucas');
        $this->crear_mensaje($implementacion, 'inbound', now()->subDay(), 'wamid.dos', 'Hola, gracias');

        ImplementationMail::create([
            'implementation_id' => $implementacion->id, 'hito' => 'bienvenida', 'email' => 'sanblas@ejemplo.test',
            'asunto' => 'Bienvenida', 'estado' => 'enviado', 'enviado_at' => now()->subDays(2), 'reenvios' => 0,
        ]);

        $agentes = AgentImplementation::create([
            'client_id' => $cliente->id,
            'status'    => AgentImplementation::STATUS_IN_PROGRESS,
        ]);

        return ['cliente' => $cliente, 'implementacion' => $implementacion->refresh(), 'agentes' => $agentes->refresh()];
    }

    /**
     * Cancela por la ruta real.
     *
     * @param Implementation       $implementacion La implementación.
     * @param array<string, mixed> $cuerpo         Lo que se manda (se pisa sobre el cuerpo válido por defecto).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function cancelar(Implementation $implementacion, array $cuerpo = [])
    {
        return $this->postJson('/api/claude/implementations/' . $implementacion->id . '/cancel', array_merge([
            'reason'  => self::MOTIVO,
            'author'  => 'lucas',
            'origin'  => 'claude',
            'dry_run' => false,
        ], $cuerpo), $this->headers());
    }

    /**
     * Reabre por la ruta real.
     *
     * @param Implementation       $implementacion La implementación.
     * @param array<string, mixed> $cuerpo         Lo que se manda (se pisa sobre el cuerpo válido por defecto).
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function reabrir(Implementation $implementacion, array $cuerpo = [])
    {
        return $this->postJson('/api/claude/implementations/' . $implementacion->id . '/reopen', array_merge([
            'reason'  => 'Era otra implementación',
            'author'  => 'lucas',
            'dry_run' => false,
        ], $cuerpo), $this->headers());
    }

    /**
     * Una foto de TODO lo que cancelar no debe tocar: las etapas (estado y cierre), las acciones registradas, los
     * mensajes y los mails del hilo.
     *
     * @param Implementation $implementacion La implementación.
     *
     * @return array<string, mixed>
     */
    private function foto(Implementation $implementacion): array
    {
        $etapas = [];
        foreach (ImplementationStage::where('implementation_id', $implementacion->id)->orderBy('stage_number')->get() as $etapa) {
            $etapas[(int) $etapa->stage_number] = [
                'status'       => (string) $etapa->status,
                'completed_at' => $etapa->completed_at === null ? null : $etapa->completed_at->toDateTimeString(),
            ];
        }

        return [
            'etapas'    => $etapas,
            'acciones'  => $this->data_de_la_etapa($implementacion, 1),
            'mensajes'  => ImplementationMessage::where('implementation_id', $implementacion->id)->count(),
            'mails'     => ImplementationMail::where('implementation_id', $implementacion->id)->count(),
        ];
    }

    /**
     * Cuántas filas hay en la bitácora de eventos de una implementación.
     *
     * @param Implementation $implementacion La implementación.
     *
     * @return int
     */
    private function eventos_de(Implementation $implementacion): int
    {
        return DB::table('implementation_events')->where('implementation_id', $implementacion->id)->count();
    }

    /* ------------------------------------------------------------------------------------------
     | CA1 a CA3: cancelar
     |----------------------------------------------------------------------------------------- */

    /**
     * CA1. Cancela sin borrar ni completar: el estado nuevo, las cinco columnas de auditoría, el `completed_at` en
     * null, la etapa actual en la 1, las siete etapas con el mismo estado de antes y todo el historial en pie, más
     * una fila en la bitácora.
     *
     * @return void
     */
    public function test_cancela_sin_borrar_historial_ni_completar(): void
    {
        $e     = $this->escenario();
        $antes = $this->foto($e['implementacion']);

        $this->cancelar($e['implementacion'])->assertStatus(200);

        $fila = Implementation::find($e['implementacion']->id);
        $this->assertSame('cancelled', $fila->status);
        $this->assertSame('in_progress', $fila->status_before_cancel);
        $this->assertNotNull($fila->cancelled_at);
        $this->assertSame('lucas', $fila->cancelled_by);
        $this->assertSame('claude', $fila->cancel_origin);
        $this->assertSame(self::MOTIVO, $fila->cancel_reason);
        $this->assertNull($fila->completed_at, 'Cancelar no completa la implementación.');
        $this->assertSame(1, (int) $fila->current_stage);

        $this->assertSame($antes, $this->foto($e['implementacion']), 'Cancelar no borra ni cambia etapas, acciones, mensajes ni mails.');
        foreach ($this->foto($e['implementacion'])['etapas'] as $numero => $etapa) {
            $this->assertNotSame('completed', $etapa['status'], 'La etapa ' . $numero . ' no se marca completada.');
        }

        $this->assertSame(1, $this->eventos_de($e['implementacion']));
        $evento = DB::table('implementation_events')->where('implementation_id', $e['implementacion']->id)->first();
        $this->assertSame('cancelled', $evento->kind);
        $this->assertSame('in_progress', $evento->from_status);
        $this->assertSame('cancelled', $evento->to_status);
        $this->assertSame(self::MOTIVO, $evento->reason);
        $this->assertSame('lucas', $evento->author);
        $this->assertSame('claude', $evento->origin);
    }

    /**
     * CA2. Sin `dry_run` es un simulacro: dice de qué estado sale y no escribe nada.
     *
     * @return void
     */
    public function test_sin_dry_run_simula_y_no_escribe(): void
    {
        $e = $this->escenario();

        $respuesta = $this->postJson('/api/claude/implementations/' . $e['implementacion']->id . '/cancel', [
            'reason' => self::MOTIVO,
            'author' => 'lucas',
        ], $this->headers());

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('dry_run', true);
        $this->assertStringContainsString('in_progress', $this->cuerpo($respuesta), 'El simulacro dice de qué estado saldría.');

        $this->assertSame('in_progress', Implementation::find($e['implementacion']->id)->status);
        $this->assertSame(0, $this->eventos_de($e['implementacion']));
    }

    /**
     * CA3. Frenos de entrada: sin motivo, con un motivo de tres letras, sin autor, con un origen inventado y con un
     * parámetro de más es 422; un id inexistente es 404. En ninguno cambia la base.
     *
     * @return void
     */
    public function test_frenos_de_entrada_no_escriben(): void
    {
        $e = $this->escenario();

        /* Punto de partida con historial: un cancelar y un reabrir válidos. */
        $this->cancelar($e['implementacion'])->assertStatus(200);
        $this->reabrir($e['implementacion'])->assertStatus(200);
        $this->assertSame(2, $this->eventos_de($e['implementacion']));
        $base = Implementation::find($e['implementacion']->id)->status;

        $casos = [
            'sin reason'      => ['reason' => null],
            'reason corto'    => ['reason' => 'abc'],
            'sin author'      => ['author' => null],
            'origin inventado' => ['origin' => 'robot'],
            'parámetro de más' => ['force' => true],
        ];
        foreach ($casos as $nombre => $cambio) {
            $cuerpo = array_merge(['reason' => self::MOTIVO, 'author' => 'lucas', 'origin' => 'claude', 'dry_run' => false], $cambio);
            $cuerpo = array_filter($cuerpo, function ($valor) {
                return $valor !== null;
            });
            $this->postJson('/api/claude/implementations/' . $e['implementacion']->id . '/cancel', $cuerpo, $this->headers())
                ->assertStatus(422, 'Caso: ' . $nombre);
        }

        $this->assertSame($base, Implementation::find($e['implementacion']->id)->status);
        $this->assertSame(2, $this->eventos_de($e['implementacion']), 'Un freno de entrada no escribe ningún evento.');

        $this->postJson('/api/claude/implementations/99999999/cancel', [
            'reason' => self::MOTIVO, 'author' => 'lucas', 'dry_run' => false,
        ], $this->headers())->assertStatus(404);
    }

    /**
     * La ruta exige la clave de ingesta, como todo `claude/*`.
     *
     * @return void
     */
    public function test_sin_clave_devuelve_401(): void
    {
        $this->postJson('/api/claude/implementations/1/cancel', ['reason' => self::MOTIVO, 'author' => 'lucas'])->assertStatus(401);
        $this->postJson('/api/claude/implementations/1/reopen', ['reason' => self::MOTIVO, 'author' => 'lucas'])->assertStatus(401);
    }

    /* ------------------------------------------------------------------------------------------
     | CA4 a CA6: lo que no se cancela, la idempotencia, lo que está corriendo
     |----------------------------------------------------------------------------------------- */

    /**
     * CA4. Una implementación completada no se cancela: 422 con el motivo `implementacion_completada`.
     *
     * @return void
     */
    public function test_una_completada_no_se_cancela_422(): void
    {
        $e = $this->escenario();
        $this->llevar_a_la_etapa($e['implementacion'], 7);
        $e['implementacion']->status       = 'completed';
        $e['implementacion']->completed_at = now()->subDay();
        $e['implementacion']->save();

        $respuesta = $this->cancelar($e['implementacion']);

        $respuesta->assertStatus(422);
        $respuesta->assertJsonPath('motivo', 'implementacion_completada');
        $this->assertSame('completed', Implementation::find($e['implementacion']->id)->status);
        $this->assertSame(0, $this->eventos_de($e['implementacion']));
    }

    /**
     * CA5. Cancelar dos veces es idempotente: la segunda es 200 `ya_estaba_cancelada`, no suma evento y no mueve la
     * fecha de la cancelación.
     *
     * @return void
     */
    public function test_cancelar_dos_veces_es_idempotente(): void
    {
        $e = $this->escenario();

        $this->cancelar($e['implementacion'])->assertStatus(200);
        $cancelada_at = Implementation::find($e['implementacion']->id)->cancelled_at;
        $this->assertNotNull($cancelada_at);

        $segunda = $this->cancelar($e['implementacion'], ['reason' => 'Otro motivo distinto para la segunda']);

        $segunda->assertStatus(200);
        $segunda->assertJsonPath('ya_estaba_cancelada', true);
        $this->assertSame(1, $this->eventos_de($e['implementacion']), 'La segunda cancelación no suma un evento.');
        $fila = Implementation::find($e['implementacion']->id);
        $this->assertEquals($cancelada_at, $fila->cancelled_at, 'La segunda cancelación no mueve cancelled_at.');
        $this->assertSame(self::MOTIVO, $fila->cancel_reason, 'La segunda cancelación no pisa el motivo.');
    }

    /**
     * CA6. No se cancela con algo corriendo contra el sistema del cliente: una instalación `instalando` de hace
     * cinco minutos, o un user setup `en_curso` de hace cinco minutos, es 409 `operacion_en_curso`.
     *
     * @return void
     */
    public function test_no_cancela_con_instalacion_o_user_setup_en_curso(): void
    {
        /* Con una instalación en curso. */
        $uno         = $this->escenario();
        $instalacion = $this->crear_instalacion($uno['cliente'], ['status' => 'instalando', 'started_at' => now()->subMinutes(5)]);

        $respuesta = $this->cancelar($uno['implementacion']);
        $respuesta->assertStatus(409);
        $respuesta->assertJsonPath('motivo', 'operacion_en_curso');
        $this->assertSame('in_progress', Implementation::find($uno['implementacion']->id)->status);
        $this->assertSame(0, $this->eventos_de($uno['implementacion']));

        /* Con el user setup en curso en la etapa 2 (y la instalación ya resuelta). */
        $instalacion->status = 'instalado';
        $instalacion->save();
        $this->escribir_data_de_la_etapa($uno['implementacion'], 2, ['user_setup' => [
            'estado' => 'en_curso', 'iniciado_at' => now()->subMinutes(5)->toISOString(),
        ]]);

        $otra = $this->cancelar($uno['implementacion']);
        $otra->assertStatus(409);
        $otra->assertJsonPath('motivo', 'operacion_en_curso');
        $this->assertSame('in_progress', Implementation::find($uno['implementacion']->id)->status);
        $this->assertSame(0, $this->eventos_de($uno['implementacion']));
    }

    /* ------------------------------------------------------------------------------------------
     | CA7 y CA8: se ve
     |----------------------------------------------------------------------------------------- */

    /**
     * CA7. Visible en el estado: `GET claude/implementations/{id}` muestra el estado nuevo, los cinco campos de la
     * cancelación, el `completed_at` en null y el evento en `eventos`.
     *
     * @return void
     */
    public function test_el_estado_muestra_la_cancelacion_y_el_evento(): void
    {
        $e = $this->escenario();
        $this->cancelar($e['implementacion'])->assertStatus(200);

        $estado = $this->getJson('/api/claude/implementations/' . $e['implementacion']->id, $this->headers());

        $estado->assertStatus(200);
        $estado->assertJsonPath('implementation.status', 'cancelled');
        $estado->assertJsonPath('implementation.status_before_cancel', 'in_progress');
        $estado->assertJsonPath('implementation.cancelled_by', 'lucas');
        $estado->assertJsonPath('implementation.cancel_origin', 'claude');
        $estado->assertJsonPath('implementation.cancel_reason', self::MOTIVO);
        $this->assertNotNull($estado->json('implementation.cancelled_at'));
        $this->assertNull($estado->json('implementation.completed_at'));

        $evento = $estado->json('eventos.0');
        $this->assertSame('cancelled', $evento['kind']);
        $this->assertSame('in_progress', $evento['from_status']);
        $this->assertSame('cancelled', $evento['to_status']);
        $this->assertSame(self::MOTIVO, $evento['reason']);
        $this->assertSame('lucas', $evento['author']);
        $this->assertSame('claude', $evento['origin']);
    }

    /**
     * CA8. Visible y filtrable en el listado (`GET claude/query?model=implementation`): con `status=in_progress` ya
     * no aparece; con `status=cancelled` aparece con su motivo; con `include=eventos` trae el evento.
     *
     * @return void
     */
    public function test_el_listado_filtra_por_cancelled_y_trae_eventos(): void
    {
        $e = $this->escenario();
        $this->cancelar($e['implementacion'])->assertStatus(200);
        $id = (int) $e['implementacion']->id;

        $abiertas = $this->getJson('/api/claude/query?' . http_build_query(['model' => 'implementation', 'status' => 'in_progress', 'client_id' => $e['cliente']->id]), $this->headers());
        $abiertas->assertStatus(200);
        $this->assertNotContains($id, array_column($abiertas->json('data'), 'id'), 'Una cancelada deja de listarse como in_progress.');

        $canceladas = $this->getJson('/api/claude/query?' . http_build_query(['model' => 'implementation', 'status' => 'cancelled', 'client_id' => $e['cliente']->id]), $this->headers());
        $canceladas->assertStatus(200);
        $filas = collect($canceladas->json('data'))->keyBy('id');
        $this->assertTrue($filas->has($id), 'status=cancelled la trae.');
        $this->assertSame(self::MOTIVO, $filas[$id]['cancel_reason']);

        $con_eventos = $this->getJson('/api/claude/query?' . http_build_query(['model' => 'implementation', 'status' => 'cancelled', 'client_id' => $e['cliente']->id, 'include' => 'eventos']), $this->headers());
        $con_eventos->assertStatus(200);
        $fila = collect($con_eventos->json('data'))->keyBy('id')[$id];
        $this->assertCount(1, $fila['eventos']);
        $this->assertSame('cancelled', $fila['eventos'][0]['kind']);
    }

    /* ------------------------------------------------------------------------------------------
     | CA9: nada se opera sobre una cancelada
     |----------------------------------------------------------------------------------------- */

    /**
     * CA9. Sobre una cancelada, cada escritura es 409 `implementacion_cancelada` (aun en simulacro) y después de
     * todas, etapas, mensajes, mails y acciones siguen exactamente igual: avanzar (con y sin dry_run), registrar una
     * acción, instalar, user setup, mail, whatsapp, activar el plan, marcar un hito y el «Avanzar etapa» del panel.
     *
     * @return void
     */
    public function test_ninguna_escritura_opera_una_cancelada(): void
    {
        $e = $this->escenario();
        $this->cancelar($e['implementacion'])->assertStatus(200);
        $antes = $this->foto($e['implementacion']);

        $base    = '/api/claude/implementations/' . $e['implementacion']->id;
        $nombre  = $e['cliente']->name;
        $llamadas = [
            'advance con dry_run'    => [$base . '/advance', ['etapa_actual' => 1, 'dry_run' => true]],
            'advance real'           => [$base . '/advance', ['etapa_actual' => 1, 'dry_run' => false]],
            'actions'                => [$base . '/actions', ['accion' => 'nota', 'canal' => 'otro', 'texto' => 'algo']],
            'install simulacro'      => [$base . '/install', ['dry_run' => true]],
            'install real'           => [$base . '/install', ['dry_run' => false, 'confirm_client_name' => $nombre]],
            'user-setup simulacro'   => [$base . '/user-setup', ['dry_run' => true]],
            'user-setup real'        => [$base . '/user-setup', ['dry_run' => false, 'confirm_client_name' => $nombre]],
            'mail simulacro'         => [$base . '/mail', ['hito' => 'bienvenida', 'dry_run' => true]],
            'mail real'              => [$base . '/mail', ['hito' => 'bienvenida', 'dry_run' => false, 'confirm_client_name' => $nombre]],
            'whatsapp simulacro'     => [$base . '/whatsapp', ['texto' => 'Hola', 'accion' => 'nota', 'etapa' => 1, 'dry_run' => true]],
            'whatsapp real'          => [$base . '/whatsapp', ['texto' => 'Hola', 'accion' => 'nota', 'etapa' => 1, 'operation_id' => 'operacion-0001', 'dry_run' => false, 'confirm_client_name' => $nombre]],
            'plan'                   => [$base . '/plan', ['activar' => true, 'dry_run' => false]],
            'hitos'                  => [$base . '/hitos', ['hito' => 'prueba', 'estado' => 'no_aplica', 'motivo' => 'No corresponde', 'dry_run' => false]],
        ];

        foreach ($llamadas as $nombre_del_caso => $llamada) {
            $respuesta = $this->postJson($llamada[0], $llamada[1], $this->headers());
            $respuesta->assertStatus(409, 'Caso: ' . $nombre_del_caso);
            $this->assertSame('implementacion_cancelada', $respuesta->json('motivo'), 'Caso: ' . $nombre_del_caso);
        }

        /* El botón «Avanzar etapa» del panel. */
        $this->actingAs($this->crear_admin(), 'sanctum')
            ->postJson('/api/admin/implementation/' . $e['implementacion']->id . '/advance-stage')
            ->assertStatus(409);

        $this->assertSame($antes, $this->foto($e['implementacion']), 'Ninguna escritura rechazada toca el historial.');
        $this->assertSame('cancelled', Implementation::find($e['implementacion']->id)->status);
        $this->assertSame(1, (int) Implementation::find($e['implementacion']->id)->current_stage);
    }

    /* ------------------------------------------------------------------------------------------
     | CA11: reabrir
     |----------------------------------------------------------------------------------------- */

    /**
     * CA11. Reabrir vuelve al estado previo: `in_progress`, las cinco columnas en null, `completed_at` en null y dos
     * eventos (el segundo `reopened`, de `cancelled` a `in_progress`). Después se vuelve a poder operar.
     *
     * @return void
     */
    public function test_reabrir_vuelve_al_estado_previo(): void
    {
        $e = $this->escenario();
        $this->cancelar($e['implementacion'])->assertStatus(200);

        $this->reabrir($e['implementacion'])->assertStatus(200);

        $fila = Implementation::find($e['implementacion']->id);
        $this->assertSame('in_progress', $fila->status);
        $this->assertNull($fila->cancelled_at);
        $this->assertNull($fila->cancelled_by);
        $this->assertNull($fila->cancel_origin);
        $this->assertNull($fila->cancel_reason);
        $this->assertNull($fila->status_before_cancel);
        $this->assertNull($fila->completed_at);

        $eventos = DB::table('implementation_events')->where('implementation_id', $fila->id)->orderBy('id')->get();
        $this->assertCount(2, $eventos);
        $this->assertSame('reopened', $eventos[1]->kind);
        $this->assertSame('cancelled', $eventos[1]->from_status);
        $this->assertSame('in_progress', $eventos[1]->to_status);
        $this->assertSame('Era otra implementación', $eventos[1]->reason);
        $this->assertSame('lucas', $eventos[1]->author);

        /* Ya no la frena el 409: el simulacro de avance vuelve a contestar como siempre. */
        $this->postJson('/api/claude/implementations/' . $fila->id . '/advance', ['etapa_actual' => 1, 'dry_run' => true], $this->headers())
            ->assertStatus(200);
    }

    /**
     * CA11. Cancelada desde `paused` reabre a `paused`, no a `in_progress`: vuelve al estado que tenía.
     *
     * @return void
     */
    public function test_reabrir_desde_pausada(): void
    {
        $e = $this->escenario();
        $e['implementacion']->status = 'paused';
        $e['implementacion']->save();

        $this->cancelar($e['implementacion'])->assertStatus(200);
        $this->assertSame('paused', Implementation::find($e['implementacion']->id)->status_before_cancel);

        $this->reabrir($e['implementacion'])->assertStatus(200);

        $this->assertSame('paused', Implementation::find($e['implementacion']->id)->status);
    }

    /**
     * CA11. Reabrir una que no está cancelada es 200 `sin_cambios` y no escribe ningún evento.
     *
     * @return void
     */
    public function test_reabrir_una_abierta_no_cambia_nada(): void
    {
        $e = $this->escenario();

        $respuesta = $this->reabrir($e['implementacion']);

        $respuesta->assertStatus(200);
        $respuesta->assertJsonPath('sin_cambios', true);
        $this->assertSame('in_progress', Implementation::find($e['implementacion']->id)->status);
        $this->assertSame(0, $this->eventos_de($e['implementacion']));
    }

    /**
     * CA11. Reabrir exige motivo (422 sin él o con uno corto) y, sin `dry_run`, es un simulacro que no cambia nada.
     *
     * @return void
     */
    public function test_reabrir_exige_motivo(): void
    {
        $e = $this->escenario();
        $this->cancelar($e['implementacion'])->assertStatus(200);

        $this->postJson('/api/claude/implementations/' . $e['implementacion']->id . '/reopen', ['author' => 'lucas', 'dry_run' => false], $this->headers())
            ->assertStatus(422);
        $this->reabrir($e['implementacion'], ['reason' => 'abc'])->assertStatus(422);
        $this->assertSame('cancelled', Implementation::find($e['implementacion']->id)->status);

        $simulacro = $this->postJson('/api/claude/implementations/' . $e['implementacion']->id . '/reopen', [
            'reason' => 'Era otra implementación', 'author' => 'lucas',
        ], $this->headers());
        $simulacro->assertStatus(200);
        $simulacro->assertJsonPath('dry_run', true);
        $this->assertSame('cancelled', Implementation::find($e['implementacion']->id)->status, 'Sin dry_run=false no reabre.');
        $this->assertSame(1, $this->eventos_de($e['implementacion']));
    }

    /* ------------------------------------------------------------------------------------------
     | CA12 y CA13: lo ajeno y los automáticos
     |----------------------------------------------------------------------------------------- */

    /**
     * CA12. Cancelar y reabrir no toca lo ajeno: la implementación de agentes del cliente (estado, etapa y
     * `updated_at`, y sus eventos), el propio cliente (estado, activo y `updated_at`) ni el asistente del cliente.
     *
     * @return void
     */
    public function test_no_toca_agentes_cliente_ni_asistente(): void
    {
        $e = $this->escenario();

        $agentes_antes    = $e['agentes']->only(['status', 'current_stage', 'updated_at']);
        $cliente_antes    = Client::find($e['cliente']->id)->only(['estado', 'is_active', 'updated_at']);
        $eventos_agentes  = AgentImplementationEvent::count();
        $mensajes_asistente = ClientAssistantMessage::where('client_id', $e['cliente']->id)->count();

        $this->cancelar($e['implementacion'])->assertStatus(200);
        $this->reabrir($e['implementacion'])->assertStatus(200);

        $agentes = AgentImplementation::find($e['agentes']->id);
        $this->assertEquals($agentes_antes, $agentes->only(['status', 'current_stage', 'updated_at']));
        $this->assertSame(AgentImplementation::STATUS_IN_PROGRESS, $agentes->status);
        $this->assertSame($eventos_agentes, AgentImplementationEvent::count(), 'No se escribe ningún evento de agentes.');
        $this->assertEquals($cliente_antes, Client::find($e['cliente']->id)->only(['estado', 'is_active', 'updated_at']));
        $this->assertSame($mensajes_asistente, ClientAssistantMessage::where('client_id', $e['cliente']->id)->count());
    }

    /**
     * CA13. Los automáticos ignoran una cancelada: el alta automática de seguimientos no le crea uno y el aviso de
     * actualización no la cuenta como implementación abierta; al reabrir, vuelve a contar.
     *
     * @return void
     */
    public function test_los_automaticos_ignoran_una_cancelada(): void
    {
        $e = $this->escenario();
        $this->cancelar($e['implementacion'])->assertStatus(200);

        app(ImplementationFollowupService::class)->dar_de_alta_las_nuevas();
        $this->assertSame(0, DB::table('implementation_followups')->where('client_id', $e['cliente']->id)->count());
        $this->assertFalse(AvisoDeActualizacionService::tiene_implementacion_abierta((int) $e['cliente']->id));

        $this->reabrir($e['implementacion'])->assertStatus(200);
        $this->assertTrue(AvisoDeActualizacionService::tiene_implementacion_abierta((int) $e['cliente']->id));
    }

    /* ------------------------------------------------------------------------------------------
     | CA14: el catálogo
     |----------------------------------------------------------------------------------------- */

    /**
     * CA14. El catálogo declara las dos rutas nuevas y sus parámetros (sin el de la ruta) son exactamente los de las
     * listas blancas del controlador.
     *
     * @return void
     */
    public function test_el_catalogo_declara_los_parametros_de_cancel_y_reopen(): void
    {
        $rutas = [
            'POST api/claude/implementations/{id}/cancel' => 'PARAMETROS_DE_LA_CANCELACION',
            'POST api/claude/implementations/{id}/reopen' => 'PARAMETROS_DE_LA_REAPERTURA',
        ];

        foreach ($rutas as $clave => $constante) {
            $endpoint = config('claude_catalog.endpoints.' . $clave);
            $this->assertIsArray($endpoint, 'El catálogo no declara ' . $clave);

            $declarados = [];
            foreach ($endpoint['parametros'] as $parametro) {
                if (strpos($parametro['nombre'], '(en la ruta)') === false) {
                    $declarados[] = $parametro['nombre'];
                }
            }

            $lista_blanca = constant(\App\Http\Controllers\Api\ClaudeImplementationOpsController::class . '::' . $constante);
            sort($declarados);
            sort($lista_blanca);
            $this->assertSame($lista_blanca, $declarados, $clave . ': los parámetros del catálogo coinciden con la lista blanca.');
        }
    }
}
