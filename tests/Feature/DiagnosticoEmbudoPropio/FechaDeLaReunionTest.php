<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Jobs\ConfirmarReunionWebJob;
use App\Models\AdminSetting;
use App\Models\LeadCuestionario;
use App\Services\Diagnostico\DiagnosticoSugerenciaPrompt;
use Illuminate\Support\Carbon;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * U3 de la misión diagnostico-embudo-propio: la fecha de la reunión del diagnóstico se edita a mano
 * (`PUT api/admin/cuestionarios/{id}/reunion`). Criterios CA17, CA18 y CA19 del PLAN.
 *
 * Reglas que fijan estos tests:
 *  - Con `inicio` la reunión queda `agendada` con el texto en el mismo formato que la reserva; con `inicio: null` («Dejar sin fecha») se vacían estado,
 *    inicio y texto. El link de Meet tiene que ser https (≤ 255) o null; un formato inválido es 422 `{errores}`.
 *  - NADA se le manda al lead al editar: ni envío por WhatsApp Web, ni mensaje personal, ni mensaje saliente del lead, ni la confirmación de la reunión
 *    web, ni un `Schedule` a Meta (R4: no se toca `leads.reunion_web_agendada_at`).
 *  - Si hay un evento de Google vinculado se lo mueve (PATCH) o se lo borra (DELETE) SIEMPRE con `sendUpdates=none`; si Google falla o no hay evento
 *    vinculado, los datos se guardan igual y la respuesta trae `aviso_calendario`.
 *  - Una reserva nueva desde la landing guarda el id del evento de Google.
 *  - Los lectores (sugerencia y seguimiento) usan la fecha nueva.
 *
 * Google nunca se llama de verdad: `Http::fake` (el Google simulado de `BaseDePruebaYReunion`).
 *
 * 🔴 Hoy están EN ROJO: la ruta no existe (404) y la columna `reunion_google_event_id` tampoco.
 */
class FechaDeLaReunionTest extends BaseDelEmbudoPropio
{
    /** Aviso que recibe Lucas cuando el evento de Google no se pudo mover o no hay evento vinculado. */
    const AVISO = 'Movelo a mano en el calendario.';

    /** Clave de ingesta de Claude para el test del seguimiento. */
    const CLAVE = 'clave-de-prueba-u3';

    /**
     * Deja el calendario de Lucas conectado como el calendario de las reuniones (`lead_reunion_admin_id`).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::set('lead_reunion_admin_id', (string) $this->lucas->id);
        $this->conectar_calendario($this->lucas);
    }

    // ------------------------------------------------------------------------------------------
    // Ayudas
    // ------------------------------------------------------------------------------------------

    /**
     * `PUT api/admin/cuestionarios/{id}/reunion`.
     *
     * @param int                  $id     Id del diagnóstico.
     * @param array<string, mixed> $cuerpo `{inicio: "AAAA-MM-DD HH:MM"|null, meet_url?: string|null}`.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function editar_reunion(int $id, array $cuerpo)
    {
        return $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', $cuerpo);
    }

    /**
     * Un diagnóstico calificado con lead, mandado por el camino real.
     *
     * @return array{uuid: string, telefono: string, lead: \App\Models\Lead|null, respuesta: \Illuminate\Testing\TestResponse, cuestionario: LeadCuestionario}
     */
    private function calificado_con_lead(): array
    {
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDays(1));
        $this->assertNotNull($enviado['lead'], 'Precondición: el diagnóstico tiene lead.');

        return $enviado;
    }

    /**
     * Le vincula un evento de Google a la reunión del diagnóstico (como queda una reserva nueva).
     *
     * @param int    $id        Id del diagnóstico.
     * @param string $evento_id Id del evento de Google.
     *
     * @return void
     */
    private function vincular_evento(int $id, string $evento_id): void
    {
        DB::table('lead_cuestionarios')->where('id', $id)->update([
            'reunion_estado'          => 'agendada',
            'reunion_inicio'          => '2026-12-10 10:00:00',
            'reunion_texto'           => 'jueves 10/12 a las 10:00',
            'reunion_meet_url'        => 'https://meet.google.com/viejo-viejo-vie',
            'reunion_google_event_id' => $evento_id,
        ]);
    }

    /**
     * Cambia el Google simulado para que los PATCH y/o DELETE contesten con el estado dado (el resto sigue como en la base de tests).
     *
     * @param int $estado_patch  Estado HTTP de los PATCH.
     * @param int $estado_delete Estado HTTP de los DELETE.
     *
     * @return void
     */
    private function google_con_estados(int $estado_patch, int $estado_delete): void
    {
        Http::swap(new Factory());
        Http::fake(function ($request) use ($estado_patch, $estado_delete) {
            if (strpos((string) $request->url(), 'www.googleapis.com/calendar/v3/calendars/') !== false) {
                if ($request->method() === 'PATCH') {
                    return Http::response($estado_patch >= 400 ? ['error' => ['message' => 'Falla simulada de Google']] : ['id' => 'evt-viejo'], $estado_patch);
                }
                if ($request->method() === 'DELETE') {
                    return Http::response($estado_delete >= 400 ? ['error' => ['message' => 'Falla simulada de Google']] : [], $estado_delete);
                }
            }

            return $this->responder_como_google($request);
        });
    }

    /**
     * Los pedidos de Google que son de un método dado y apuntan a un evento.
     *
     * @param string $metodo `PATCH` o `DELETE`.
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    private function pedidos_al_evento(string $metodo): array
    {
        return array_values(array_filter($this->llamadas_a_google($metodo), function ($pedido) {
            return strpos((string) $pedido->url(), '/events/') !== false;
        }));
    }

    /**
     * Cuántas filas hay hoy en las tres tablas por donde saldría algo al lead (envíos por WhatsApp Web, mensajes del personal y mensajes del lead).
     *
     * @return array<string, int>
     */
    private function filas_de_salida(): array
    {
        return [
            'whatsapp_web_envios'         => (int) DB::table('whatsapp_web_envios')->count(),
            'whatsapp_personal_messages'  => (int) DB::table('whatsapp_personal_messages')->count(),
            'lead_messages_salientes'     => (int) DB::table('lead_messages')->where('sender', '!=', 'lead')->count(),
        ];
    }

    // ------------------------------------------------------------------------------------------
    // CA17: editar y vaciar, sin mensajes
    // ------------------------------------------------------------------------------------------

    /**
     * CA17. `{inicio: "2026-12-23 15:00", meet_url}` deja la reunión `agendada`, el inicio a las 15:00 de Argentina, el texto con «23/12» y «15:00» y el link
     * guardado. `{inicio: null}` vacía estado, inicio y texto. No sale NADA al lead (ni envío, ni mensaje, ni la confirmación de la reunión web) y no se crea
     * ningún evento de Meta ni se toca `leads.reunion_web_agendada_at` (R4).
     *
     * @return void
     */
    public function test_editar_y_vaciar_sin_mensajes(): void
    {
        $enviado = $this->calificado_con_lead();
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;

        $marca_web_antes = DB::table('leads')->where('id', $lead_id)->value('reunion_web_agendada_at');
        $salida_antes    = $this->filas_de_salida();
        $meta_antes      = $this->cantidad_de_filas_de_meta();

        Bus::fake();
        Queue::fake();

        $respuesta = $this->editar_reunion($id, ['inicio' => '2026-12-23 15:00', 'meet_url' => 'https://meet.google.com/abc-defg-hij']);
        $respuesta->assertStatus(200);
        $this->assertSame($id, $respuesta->json('cuestionario.id'), 'La respuesta trae el diagnóstico presentado.');

        $fila = DB::table('lead_cuestionarios')->where('id', $id)->first();
        $this->assertSame('agendada', $fila->reunion_estado);
        $this->assertSame('2026-12-23 15:00', Carbon::parse($fila->reunion_inicio)->format('Y-m-d H:i'), 'El inicio queda a las 15:00 de Argentina.');
        $this->assertStringContainsString('23/12', (string) $fila->reunion_texto);
        $this->assertStringContainsString('15:00', (string) $fila->reunion_texto);
        $this->assertLessThanOrEqual(80, mb_strlen((string) $fila->reunion_texto));
        $this->assertSame('https://meet.google.com/abc-defg-hij', $fila->reunion_meet_url);

        /* Dejar sin fecha: vacía estado, inicio y texto. */
        $vaciada = $this->editar_reunion($id, ['inicio' => null]);
        $vaciada->assertStatus(200);
        $fila = DB::table('lead_cuestionarios')->where('id', $id)->first();
        $this->assertNull($fila->reunion_estado);
        $this->assertNull($fila->reunion_inicio);
        $this->assertNull($fila->reunion_texto);

        /* Nada al lead ni a Meta. */
        $this->assertSame($salida_antes, $this->filas_de_salida(), 'No se crea ningún envío ni mensaje saliente al lead.');
        Bus::assertNotDispatched(ConfirmarReunionWebJob::class);
        $this->assertSame($meta_antes, $this->cantidad_de_filas_de_meta(), 'Editar la fecha no registra ningún evento de Meta.');
        $this->assertSame($marca_web_antes, DB::table('leads')->where('id', $lead_id)->value('reunion_web_agendada_at'), 'No se toca la marca de la reserva web del lead.');
    }

    /**
     * CA17. Un `inicio` con formato inválido, uno inexistente (31/02) o un link `http` o demasiado largo es 422 con `errores` y NO cambia la fila; la clave
     * `inicio` es obligatoria; un id inexistente es 404.
     *
     * @return void
     */
    public function test_validaciones_y_404(): void
    {
        $enviado = $this->calificado_con_lead();
        $id      = (int) $enviado['cuestionario']->id;
        $antes   = (array) DB::table('lead_cuestionarios')->where('id', $id)->first();

        $casos = [
            'formato inválido'  => ['inicio' => '23/12/2026 3pm'],
            'día inexistente'   => ['inicio' => '2026-02-31 15:00'],
            'hora inexistente'  => ['inicio' => '2026-12-23 25:00'],
            'sin la clave'      => ['meet_url' => 'https://meet.google.com/abc-defg-hij'],
            'link http'         => ['inicio' => '2026-12-23 15:00', 'meet_url' => 'http://meet.google.com/abc-defg-hij'],
            'link muy largo'    => ['inicio' => '2026-12-23 15:00', 'meet_url' => 'https://meet.google.com/' . str_repeat('a', 300)],
            'link no es texto'  => ['inicio' => '2026-12-23 15:00', 'meet_url' => ['https://meet.google.com/abc']],
        ];
        foreach ($casos as $nombre => $cuerpo) {
            $respuesta = $this->editar_reunion($id, $cuerpo);
            $respuesta->assertStatus(422);
            $this->assertNotEmpty($respuesta->json('errores'), 'Caso «' . $nombre . '»: trae `errores`.');
        }

        $this->assertSame($antes, (array) DB::table('lead_cuestionarios')->where('id', $id)->first(), 'Con un pedido inválido la fila no cambia.');

        $this->editar_reunion(999999, ['inicio' => null])->assertStatus(404);
    }

    /**
     * CA17. `meet_url: null` vacía el link guardado; si la clave no viene, el link no se toca.
     *
     * @return void
     */
    public function test_el_link_de_meet_se_vacia_solo_si_viene_null(): void
    {
        $enviado = $this->calificado_con_lead();
        $id      = (int) $enviado['cuestionario']->id;

        $this->editar_reunion($id, ['inicio' => '2026-12-23 15:00', 'meet_url' => 'https://meet.google.com/abc-defg-hij'])->assertStatus(200);

        $this->editar_reunion($id, ['inicio' => '2026-12-24 16:30'])->assertStatus(200);
        $this->assertSame('https://meet.google.com/abc-defg-hij', DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_meet_url'), 'Sin la clave el link no se toca.');

        $this->editar_reunion($id, ['inicio' => '2026-12-24 16:30', 'meet_url' => null])->assertStatus(200);
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_meet_url'), 'Con null el link se vacía.');
    }

    // ------------------------------------------------------------------------------------------
    // CA18: el evento de Google
    // ------------------------------------------------------------------------------------------

    /**
     * CA18. Con un evento vinculado, editar la fecha hace un PATCH a `…/events/<id>?sendUpdates=none` con el inicio nuevo y el fin a los 45 minutos, sin avisar;
     * dejar sin fecha hace un DELETE con `sendUpdates=none` y la columna del evento queda null. No se crea ningún evento nuevo y no hay `aviso_calendario`.
     *
     * @return void
     */
    public function test_mueve_y_borra_el_evento_sin_avisar(): void
    {
        $enviado = $this->calificado_con_lead();
        $id      = (int) $enviado['cuestionario']->id;
        $this->vincular_evento($id, 'evt-viejo');

        $respuesta = $this->editar_reunion($id, ['inicio' => '2026-12-23 15:00']);
        $respuesta->assertStatus(200);
        $this->assertNull($respuesta->json('aviso_calendario'), 'Con el evento movido no hay aviso.');

        $patch = $this->pedidos_al_evento('PATCH');
        $this->assertCount(1, $patch, 'Un único PATCH al evento.');
        $url = (string) $patch[0]->url();
        $this->assertStringContainsString(urlencode(self::$CALENDARIO_DE_LUCAS), $url, 'Va al calendario de las reuniones.');
        $this->assertStringContainsString('/events/evt-viejo', $url);
        $this->assertStringContainsString('sendUpdates=none', $url, 'Mover el evento no avisa al invitado.');
        $cuerpo = json_encode($patch[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('2026-12-23T15:00', $cuerpo, 'El inicio nuevo.');
        $this->assertStringContainsString('2026-12-23T15:45', $cuerpo, 'El fin: la duración de la reunión (45 minutos).');
        $this->assertSame('evt-viejo', DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_google_event_id'), 'Mover no cambia el id del evento.');
        $this->assertSame([], $this->eventos_creados_en_google(), 'No se crea un evento nuevo.');

        /* Dejar sin fecha: se borra el evento, también sin avisar. */
        $vaciada = $this->editar_reunion($id, ['inicio' => null]);
        $vaciada->assertStatus(200);
        $this->assertNull($vaciada->json('aviso_calendario'));

        $delete = $this->pedidos_al_evento('DELETE');
        $this->assertCount(1, $delete, 'Un único DELETE al evento.');
        $this->assertStringContainsString('/events/evt-viejo', (string) $delete[0]->url());
        $this->assertStringContainsString('sendUpdates=none', (string) $delete[0]->url(), 'Borrar el evento no avisa al invitado.');
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_google_event_id'), 'Con el evento borrado la columna queda vacía.');
        $this->assertNull(DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_estado'));
    }

    /**
     * CA18. Si Google falla (500) al mover o al borrar, los datos se guardan igual (200), la respuesta trae `aviso_calendario` y el id del evento se conserva
     * (todavía existe en el calendario).
     *
     * @return void
     */
    public function test_falla_de_google_avisa(): void
    {
        $enviado = $this->calificado_con_lead();
        $id      = (int) $enviado['cuestionario']->id;
        $this->vincular_evento($id, 'evt-viejo');
        $this->google_con_estados(500, 500);

        $respuesta = $this->editar_reunion($id, ['inicio' => '2026-12-23 15:00']);
        $respuesta->assertStatus(200);
        $this->assertSame(self::AVISO, $respuesta->json('aviso_calendario'));
        $fila = DB::table('lead_cuestionarios')->where('id', $id)->first();
        $this->assertSame('agendada', $fila->reunion_estado, 'Los datos se guardan igual.');
        $this->assertSame('2026-12-23 15:00', Carbon::parse($fila->reunion_inicio)->format('Y-m-d H:i'));
        $this->assertSame('evt-viejo', $fila->reunion_google_event_id, 'El evento sigue vinculado.');

        $vaciada = $this->editar_reunion($id, ['inicio' => null]);
        $vaciada->assertStatus(200);
        $this->assertSame(self::AVISO, $vaciada->json('aviso_calendario'));
        $fila = DB::table('lead_cuestionarios')->where('id', $id)->first();
        $this->assertNull($fila->reunion_estado, 'Dejar sin fecha se guarda igual.');
        $this->assertSame('evt-viejo', $fila->reunion_google_event_id, 'Si el DELETE falló, el id se conserva.');
    }

    /**
     * CA18. Sin evento vinculado (reservas viejas) los datos se guardan y la respuesta trae `aviso_calendario`; no se llama a Google para mover ni borrar
     * nada.
     *
     * @return void
     */
    public function test_sin_evento_vinculado_avisa(): void
    {
        $enviado = $this->calificado_con_lead();
        $id      = (int) $enviado['cuestionario']->id;

        $respuesta = $this->editar_reunion($id, ['inicio' => '2026-12-23 15:00']);
        $respuesta->assertStatus(200);
        $this->assertSame(self::AVISO, $respuesta->json('aviso_calendario'));
        $this->assertSame('agendada', DB::table('lead_cuestionarios')->where('id', $id)->value('reunion_estado'));
        $this->assertSame([], $this->pedidos_al_evento('PATCH'), 'No hay evento que mover.');
        $this->assertSame([], $this->pedidos_al_evento('DELETE'), 'No hay evento que borrar.');
        $this->assertSame([], $this->eventos_creados_en_google(), 'Tampoco se crea uno nuevo.');
    }

    /**
     * CA18. Una reserva nueva desde la landing (con el calendario conectado) guarda el id del evento de Google en el diagnóstico.
     *
     * @return void
     */
    public function test_reserva_guarda_el_evento(): void
    {
        $enviado = $this->enviar_y_obtener('calificado', ['email' => 'raul@ferreteria.test']);
        $inicio  = $this->primer_horario_libre($enviado['uuid']);

        $this->reservar_turno($enviado['uuid'], ['inicio' => $inicio, 'fbp' => self::FBP, 'event_source_url' => self::URL_PAGINA])->assertStatus(201);

        $this->assertSame('evt-pyr-1', DB::table('lead_cuestionarios')->where('uuid', $enviado['uuid'])->value('reunion_google_event_id'), 'Queda el id del evento que creó Google.');
    }

    // ------------------------------------------------------------------------------------------
    // CA19: los lectores usan la fecha nueva
    // ------------------------------------------------------------------------------------------

    /**
     * CA19. Una reunión que estaba para dentro de una semana y se mueve a mañana pasa a ser el caso `recordar_reunion` de la sugerencia, y el seguimiento
     * de Claude (`GET api/claude/diagnosticos/seguimiento`) devuelve el inicio nuevo. Nada se calcula con la fecha vieja.
     *
     * @return void
     */
    public function test_sugerencia_y_seguimiento_usan_la_nueva(): void
    {
        config(['services.claude_task_ingest.key' => self::CLAVE]);

        $diagnostico = $this->crear_diagnostico_directo('calificado', '2026-11-30 10:00:00', [
            'reunion_estado'   => 'agendada',
            'reunion_inicio'   => '2026-12-08 10:00:00',
            'reunion_texto'    => 'martes 8/12 a las 10:00',
            'reunion_meet_url' => 'https://meet.google.com/abc-defg-hij',
        ]);
        $id = (int) $diagnostico->id;

        $prompt = new DiagnosticoSugerenciaPrompt();
        $antes  = $prompt->situacion($diagnostico->fresh(), [], Carbon::now());
        $this->assertNotSame(DiagnosticoSugerenciaPrompt::CASO_RECORDAR_REUNION, $antes['caso'], 'Precondición: con la fecha vieja no hay nada que recordar todavía.');

        $this->editar_reunion($id, ['inicio' => '2026-12-02 15:00'])->assertStatus(200);

        $despues = $prompt->situacion($diagnostico->fresh(), [], Carbon::now());
        $this->assertSame(DiagnosticoSugerenciaPrompt::CASO_RECORDAR_REUNION, $despues['caso'], 'Con la reunión para mañana toca recordarla.');
        $this->assertStringContainsString('15:00', implode("\n", $despues['lineas']));

        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $listado = $this->withHeaders(['X-Claude-Task-Key' => self::CLAVE])->getJson('/api/claude/diagnosticos/seguimiento?por_pagina=25');
        $listado->assertStatus(200);
        $encontrado = null;
        foreach ((array) $listado->json('diagnosticos') as $item) {
            if ((int) $item['id'] === $id) {
                $encontrado = $item;
            }
        }
        $this->assertNotNull($encontrado, 'El diagnóstico figura en el seguimiento.');
        $this->assertStringStartsWith('2026-12-02T15:00', (string) $encontrado['reunion']['inicio'], 'El seguimiento devuelve el inicio nuevo.');
        $this->assertSame('agendada', $encontrado['reunion']['estado']);
    }
}
