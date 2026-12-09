<?php

namespace Tests\Feature\Cuestionario;

use App\Models\Admin;
use App\Models\AdminTask;
use App\Models\Lead;
use App\Models\LeadMessage;
use App\Services\AdminSoloLeadsPolicy;
use App\Services\ReunionConLucasService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Ronda 2 de la misión formulario-calificacion-leads (09/12/2026): lo que dejó la revisión 1.
 *
 *  1. El 409 `ya_reservado` por una tarea de la reunión ya abierta devolvía el título INTERNO de la tarea como `reservado.texto`: tiene que
 *     tener la misma forma pública que `turno.texto` del 201.
 *  2. El endpoint es público: un lead que YA existía no se pisa (ni la auto-respuesta de Martín ni su ficha).
 *  3. Dos envíos simultáneos con el mismo teléfono no crean dos leads (lock por teléfono).
 *  4. El perfil «Sólo Leads» llega a `GET lead/{id}/cuestionarios`.
 *  5. Si la tarea de la reunión no se puede crear, queda rastro en el hilo.
 *
 * Archivo NUEVO: los tests de aceptación (17936d70) no se tocan.
 */
class Ronda2DelCuestionarioTest extends BaseDelCuestionario
{
    /** Texto neutro cuando de la tarea no se puede reconstruir el turno. */
    const TEXTO_NEUTRO = 'Ya tenés una reunión pedida con Lucas; te escribe para confirmarla';

    /**
     * Afirma que un texto es público: ni título interno ni slugs crudos.
     *
     * @param string $texto
     *
     * @return void
     */
    private function assertTextoPublico(string $texto): void
    {
        $this->assertNotSame('', $texto);
        $this->assertStringNotContainsString('Reunión con', $texto, 'No es el título interno de la tarea.');
        $this->assertStringNotContainsString('Coordinar', $texto, 'No es el título interno de la tarea.');
        $this->assertStringNotContainsString('manana', $texto, 'Sin slugs crudos.');
    }

    /**
     * Arma a Lucas, con o sin calendario.
     *
     * @param bool $con_calendario
     *
     * @return void
     */
    private function armar_a_lucas(bool $con_calendario): void
    {
        $this->crear_a_lucas_para_la_reunion($con_calendario);
    }

    // ------------------------------------------------------------------------------------------
    // 1. El texto público del 409
    // ------------------------------------------------------------------------------------------

    /**
     * Un segundo cuestionario del mismo lead (mismo teléfono) que reserva con el calendario conectado: 409 con el MISMO texto público que
     * recibió el 201 de la primera reserva.
     *
     * @return void
     */
    public function test_409_de_otro_cuestionario_del_mismo_lead_con_calendario_tiene_texto_publico(): void
    {
        $this->armar_a_lucas(true);
        $primero = $this->enviar_y_obtener('calificado');
        $inicio  = $this->primer_horario_libre($primero['uuid']);
        $primera = $this->reservar_turno($primero['uuid'], ['inicio' => $inicio]);
        $primera->assertStatus(201);

        $segundo = $this->enviar_y_obtener('calificado', ['whatsapp' => $primero['telefono']]);
        $this->assertSame($primero['lead']->id, $segundo['lead']->id, 'Precondición: es el mismo lead.');

        $respuesta = $this->reservar_turno($segundo['uuid'], ['inicio' => $inicio]);
        $respuesta->assertStatus(409);
        $this->assertSame('ya_reservado', $respuesta->json('codigo'));
        $this->assertSame('agendada', $respuesta->json('reservado.estado'));
        $this->assertSame($primera->json('turno.texto'), $respuesta->json('reservado.texto'), 'Misma forma pública que turno.texto del 201.');
        $this->assertTextoPublico((string) $respuesta->json('reservado.texto'));
        $this->assertSame(self::$MEET_DE_PRUEBA, $respuesta->json('reservado.meet_url'));
    }

    /**
     * Lo mismo sin calendario: día y franja en palabras, sin el slug de la franja.
     *
     * @return void
     */
    public function test_409_de_otro_cuestionario_del_mismo_lead_en_franjas_tiene_texto_publico(): void
    {
        $this->armar_a_lucas(false);
        $primero = $this->enviar_y_obtener('calificado');
        $primera = $this->reservar_turno($primero['uuid'], ['dia' => '2026-12-03', 'franja' => 'manana']);
        $primera->assertStatus(201);

        $segundo   = $this->enviar_y_obtener('calificado', ['whatsapp' => $primero['telefono']]);
        $respuesta = $this->reservar_turno($segundo['uuid'], ['dia' => '2026-12-04', 'franja' => 'tarde']);

        $respuesta->assertStatus(409);
        $this->assertSame('a_coordinar', $respuesta->json('reservado.estado'));
        $this->assertSame($primera->json('turno.texto'), $respuesta->json('reservado.texto'));
        $this->assertSame('jueves 3/12 a la mañana', $respuesta->json('reservado.texto'));
        $this->assertTextoPublico((string) $respuesta->json('reservado.texto'));
    }

    /**
     * Una tarea `reunion_lucas` creada por `aplicar()` (día y franja en palabras de Martín): el 409 la cuenta en palabras públicas.
     *
     * @return void
     */
    public function test_409_con_tarea_de_aplicar_a_coordinar_tiene_texto_publico(): void
    {
        $this->armar_a_lucas(false);
        $enviado = $this->enviar_y_obtener('calificado');

        ReunionConLucasService::aplicar($enviado['lead']->fresh(), [
            'mensaje_sugerido' => 'Dale, coordinamos.',
            'reunion_lucas'    => ['dia' => 'jueves', 'franja' => 'tarde'],
        ]);
        $this->assertSame(1, AdminTask::query()->where('lead_id', $enviado['lead']->id)->where('created_via', 'reunion_lucas')->count(), 'Precondición: la tarea de aplicar().');

        $respuesta = $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-04', 'franja' => 'manana']);

        $respuesta->assertStatus(409);
        $this->assertSame('ya_reservado', $respuesta->json('codigo'));
        $this->assertSame('jueves a la tarde', $respuesta->json('reservado.texto'));
        $this->assertTextoPublico((string) $respuesta->json('reservado.texto'));
    }

    /**
     * Una tarea de `aplicar()` ya agendada en el calendario: «jueves 3/12 a las 11:00», no «Reunión con … el 03/12».
     *
     * @return void
     */
    public function test_409_con_tarea_de_aplicar_agendada_tiene_texto_publico(): void
    {
        $this->armar_a_lucas(true);
        $enviado = $this->enviar_y_obtener('calificado');

        ReunionConLucasService::aplicar($enviado['lead']->fresh(), [
            'mensaje_sugerido' => 'Dale, coordinamos.',
            'reunion_lucas'    => ['inicio' => '2026-12-03 11:00'],
        ]);
        $tarea = AdminTask::query()->where('lead_id', $enviado['lead']->id)->where('created_via', 'reunion_lucas')->first();
        $this->assertNotNull($tarea, 'Precondición: la tarea de aplicar().');
        $this->assertStringContainsString('agendada', (string) $tarea->content, 'Precondición: quedó agendada.');

        $respuesta = $this->reservar_turno($enviado['uuid'], ['inicio' => '2026-12-04 10:00']);

        $respuesta->assertStatus(409);
        $this->assertSame('agendada', $respuesta->json('reservado.estado'));
        $this->assertSame('jueves 3/12 a las 11:00', $respuesta->json('reservado.texto'));
        $this->assertTextoPublico((string) $respuesta->json('reservado.texto'));
    }

    /**
     * Si de la tarea no se puede reconstruir el turno, el texto es neutro para el lead.
     *
     * @return void
     */
    public function test_409_con_tarea_irreconocible_da_texto_neutro(): void
    {
        $this->armar_a_lucas(false);
        $enviado = $this->enviar_y_obtener('calificado');

        AdminTask::create([
            'created_by_admin_id' => 0,
            'assigned_admin_id'   => null,
            'lead_id'             => (int) $enviado['lead']->id,
            'title'               => 'Coordinar reunión con Raúl: cuando pueda, algo de la semana que viene',
            'content'             => 'Texto libre de la tarea.',
            'todos'               => null,
            'is_done'             => false,
            'sort_order'          => 0,
            'created_via'         => 'reunion_lucas',
        ]);

        $respuesta = $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-04', 'franja' => 'manana']);

        $respuesta->assertStatus(409);
        $this->assertSame(self::TEXTO_NEUTRO, $respuesta->json('reservado.texto'));
        $this->assertSame('a_coordinar', $respuesta->json('reservado.estado'));
    }

    // ------------------------------------------------------------------------------------------
    // 2. Un lead preexistente no se pisa
    // ------------------------------------------------------------------------------------------

    /**
     * Crea un lead que ya existía, con Martín prendido y (opcional) una ficha del vendedor.
     *
     * @param array<string, mixed>|null $ficha
     *
     * @return Lead
     */
    private function lead_preexistente(?array $ficha): Lead
    {
        $telefono = $this->telefono_nuevo();
        $lead     = Lead::create(['contact_name' => 'Cliente de siempre', 'phone' => $telefono['normalizado'], 'status' => 'contactado']);
        DB::table('leads')->where('id', $lead->id)->update([
            'claude_auto_reply' => true,
            'ficha_vendedor'    => $ficha !== null ? json_encode($ficha, JSON_UNESCAPED_UNICODE) : null,
        ]);
        $this->telefono_normalizado = $telefono['normalizado'];

        return $lead->fresh();
    }

    /**
     * El lead que ya existía conserva `claude_auto_reply` y los valores de su ficha; sólo se completan las claves vacías.
     *
     * @return void
     */
    public function test_lead_existente_conserva_auto_respuesta_y_ficha(): void
    {
        $lead = $this->lead_preexistente(['dolor' => 'Lo cargó Martín', 'plazo' => 'En tres meses', 'calificado_por' => 'martin', 'calificado_at' => '2026-11-01T10:00:00-03:00']);

        $this->enviar($this->cuerpo('calificado', ['whatsapp' => $this->telefono_normalizado]))->assertStatus(201);

        $lead = $lead->fresh();
        $this->assertSame('calificado', $lead->status, 'Lo demás queda igual: pasa a Calificados.');
        $this->assertTrue((bool) $lead->claude_auto_reply, 'Un formulario público no le apaga la auto-respuesta a un lead existente.');
        $this->assertSame('Lo cargó Martín', $lead->ficha_vendedor['dolor'], 'No se pisa un valor existente.');
        $this->assertSame('En tres meses', $lead->ficha_vendedor['plazo'], 'No se pisa un valor existente.');
        $this->assertSame('martin', $lead->ficha_vendedor['calificado_por'], 'No se pisa quién calificó.');
        $this->assertSame('2026-11-01T10:00:00-03:00', $lead->ficha_vendedor['calificado_at'], 'No se pisa cuándo calificó.');
        $this->assertNotEmpty($lead->ficha_vendedor['personas'] ?? null, 'La clave vacía sí se completa.');
    }

    /**
     * Un lead existente sin ficha: se completa entera (con `calificado_por` y `calificado_at`) pero la auto-respuesta sigue prendida.
     *
     * @return void
     */
    public function test_lead_existente_sin_ficha_la_completa_y_sigue_con_auto_respuesta(): void
    {
        $lead = $this->lead_preexistente(null);

        $this->enviar($this->cuerpo('calificado', ['whatsapp' => $this->telefono_normalizado]))->assertStatus(201);

        $lead = $lead->fresh();
        $this->assertTrue((bool) $lead->claude_auto_reply);
        foreach (['dolor', 'plazo', 'personas', 'calificado_at'] as $clave) {
            $this->assertNotEmpty($lead->ficha_vendedor[$clave] ?? null, "La ficha trae «{$clave}».");
        }
        $this->assertSame('diagnostico_web', $lead->ficha_vendedor['calificado_por']);
    }

    // ------------------------------------------------------------------------------------------
    // 3. Doble envío simultáneo
    // ------------------------------------------------------------------------------------------

    /**
     * Con el lock del teléfono tomado por otro envío en curso, este NO busca ni crea nada: contesta 503 `reintentar` (el lock se cuenta en el
     * envío que lo tiene). Cuando se suelta, el reintento sale y queda UN solo lead.
     *
     * @return void
     */
    public function test_envio_con_el_lock_del_telefono_tomado_espera_y_no_crea_nada(): void
    {
        config(['cuestionario.espera_alta_segundos' => 1]);
        $cuerpo = $this->cuerpo('calificado');

        $lock = Cache::lock('cuestionario_alta:' . $this->telefono_normalizado, 30);
        $this->assertTrue($lock->get(), 'Precondición: el lock lo tiene «otro envío».');

        $bloqueado = $this->enviar($cuerpo);
        $bloqueado->assertStatus(503);
        $this->assertSame('reintentar', $bloqueado->json('codigo'));
        $this->assertSame(0, Lead::query()->where('phone', $this->telefono_normalizado)->count(), 'No se creó ningún lead.');
        $this->assertSame(0, $this->cantidad_de_cuestionarios(), 'No se escribió ninguna fila.');

        $lock->release();

        $this->enviar($cuerpo)->assertStatus(201);
        $this->enviar($cuerpo)->assertStatus(201);
        $this->assertSame(1, Lead::query()->where('phone', $this->telefono_normalizado)->count(), 'Un solo lead para el mismo teléfono.');
    }

    // ------------------------------------------------------------------------------------------
    // 4. Perfil «Sólo Leads»
    // ------------------------------------------------------------------------------------------

    /**
     * Juan (perfil «Sólo Leads») lee las respuestas del diagnóstico en la ficha: 200, con las respuestas, el contacto y la reunión.
     *
     * @return void
     */
    public function test_perfil_solo_leads_lee_los_cuestionarios_del_lead(): void
    {
        $this->armar_a_lucas(false);
        $enviado = $this->enviar_y_obtener('calificado');
        $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'manana'])->assertStatus(201);

        $juan = Admin::create(['name' => 'Juan', 'email' => 'juan-cuestionario-' . uniqid() . '@test.local', 'password' => bcrypt('secret'), 'solo_leads' => true]);

        $respuesta = $this->actingAs($juan, 'sanctum')->getJson('/api/admin/lead/' . $enviado['lead']->id . '/cuestionarios');

        $respuesta->assertStatus(200);
        $this->assertSame('calificado', $respuesta->json('cuestionarios.0.resultado'));
        $this->assertNotEmpty($respuesta->json('cuestionarios.0.respuestas'));
        $this->assertSame('Raúl Benítez', $respuesta->json('cuestionarios.0.contacto.nombre'));
        $this->assertSame('a_coordinar', $respuesta->json('cuestionarios.0.reunion.estado'));
        $this->assertContains('GET api/admin/lead/{id}/cuestionarios', AdminSoloLeadsPolicy::RUTAS_DE_CUESTIONARIOS);
    }

    // ------------------------------------------------------------------------------------------
    // 5. La tarea que no se pudo crear
    // ------------------------------------------------------------------------------------------

    /**
     * Si la tarea de la reunión no se puede crear, la reserva igual contesta (la fila ya tiene la reunión) pero queda el aviso en el hilo.
     *
     * @return void
     */
    public function test_si_no_se_pudo_crear_la_tarea_queda_el_evento_en_el_hilo(): void
    {
        $this->armar_a_lucas(false);
        $enviado = $this->enviar_y_obtener('calificado');

        AdminTask::creating(function () {
            throw new \RuntimeException('falla simulada al crear la tarea');
        });

        $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'manana'])->assertStatus(201);

        $this->assertSame(0, AdminTask::query()->where('lead_id', $enviado['lead']->id)->where('created_via', 'reunion_lucas')->count());
        $this->assertTrue(
            LeadMessage::query()->where('lead_id', $enviado['lead']->id)->where('content', 'like', '%No se pudo crear la tarea de la reunión%')->exists(),
            'Queda un evento en el hilo que avisa que la tarea no se creó.'
        );
    }
}
