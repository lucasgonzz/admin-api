<?php

namespace Tests\Feature\DiagnosticoInvitacion;

use App\Mail\InvitacionReunionMail;
use App\Models\AdminSetting;
use App\Services\PanelAgent\PanelAgentOperationClassifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FallaSiElServidorSmtpNoArranca;
use Tests\Fakes\ServidorSmtpFake;

/**
 * CA6 a CA14 de la misión invitacion-reunion-diagnostico: `POST …/invitacion/enviar`, la clave de la conversación y la edición a mano posterior.
 */
class EnviarInvitacionTest extends BaseDeLaInvitacion
{
    use FallaSiElServidorSmtpNoArranca;

    /** @var array<int, ServidorSmtpFake> Servidores SMTP de mentira levantados. */
    private $servidores = [];

    /**
     * Baja los servidores SMTP.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        foreach ($this->servidores as $servidor) {
            $servidor->bajar();
        }

        parent::tearDown();
    }

    /**
     * Los PATCH a eventos de Google.
     *
     * @return array<int, \Illuminate\Http\Client\Request>
     */
    private function parches(): array
    {
        return $this->llamadas_a_google('PATCH');
    }

    /**
     * CA6. Un envío en modo `google`: un evento sin invitados y con `sendUpdates=none`, la reunión asentada, un mail y la fila `enviada`.
     *
     * @return void
     */
    public function test_crea_la_sala_guarda_la_reunion_y_manda_el_mail(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDay());
        $id      = (int) $enviado['cuestionario']->id;

        $respuesta = $this->invitar($id, $this->cuerpo_de_la_invitacion());
        $respuesta->assertStatus(200);
        $this->assertFalse($respuesta->json('repetida'));
        $this->assertSame('enviada', $respuesta->json('invitacion.estado'));
        $this->assertSame('caro@ejemplo.test', $respuesta->json('invitacion.email'));
        $this->assertSame('2026-12-23 11:30', $respuesta->json('invitacion.inicio'));
        $this->assertSame(60, $respuesta->json('invitacion.duracion_minutos'));
        $this->assertNull($respuesta->json('invitacion.error'));
        $this->assertNotEmpty($respuesta->json('invitacion.enviada_at'));
        $this->assertSame($id, $respuesta->json('cuestionario.id'));
        $this->assertArrayHasKey('lead_id', $respuesta->json('cuestionario'));
        $this->assertNull($respuesta->json('aviso_calendario'));

        $eventos = $this->eventos_creados_en_google();
        $this->assertCount(1, $eventos);
        $this->assertStringContainsString('sendUpdates=none', (string) $eventos[0]->url());
        $datos = $eventos[0]->data();
        $this->assertArrayNotHasKey('attendees', $datos, 'Google no le manda nada al lead.');
        $fila_invitacion = $this->invitaciones($id)->first();
        $this->assertSame('cc-diag-' . $fila_invitacion->id, $datos['conferenceData']['createRequest']['requestId']);
        $this->assertSame('[CC] Reunión con Lucas — Pinturería Sol', $datos['summary']);
        $this->assertStringContainsString('2026-12-23T11:30', $datos['start']['dateTime']);
        $this->assertStringContainsString('2026-12-23T12:30', $datos['end']['dateTime']);

        $fila = $this->fila($id);
        $this->assertSame('agendada', $fila['reunion_estado']);
        $this->assertSame('2026-12-23 11:30', Carbon::parse($fila['reunion_inicio'])->format('Y-m-d H:i'));
        $this->assertStringContainsString('23/12', $fila['reunion_texto']);
        $this->assertSame(self::$MEET_DE_PRUEBA, $fila['reunion_meet_url']);
        $this->assertSame('evt-inv-1', $fila['reunion_google_event_id']);

        Mail::assertSent(InvitacionReunionMail::class, 1);
        Mail::assertSent(InvitacionReunionMail::class, function ($mail) {
            return $mail->hasTo('caro@ejemplo.test');
        });

        $this->assertSame('enviada', $fila_invitacion->estado);
        $this->assertSame(self::$MEET_DE_PRUEBA, $fila_invitacion->meet_url);
        $this->assertSame('google', $fila_invitacion->sala_origen);
        $this->assertSame('evt-inv-1', $fila_invitacion->google_event_id);
        $this->assertSame((int) $this->lucas->id, (int) $fila_invitacion->calendar_admin_id);
        $this->assertSame((int) $this->lucas->id, (int) $fila_invitacion->admin_id);
        $this->assertSame((int) $enviado['lead']->id, (int) $fila_invitacion->lead_id);
    }

    /**
     * CA6. Sin lead también crea la sala y manda.
     *
     * @return void
     */
    public function test_funciona_sin_lead(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar()->id;

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);

        $this->assertCount(1, $this->eventos_creados_en_google());
        $this->assertNull($this->invitaciones($id)->first()->lead_id);
        Mail::assertSent(InvitacionReunionMail::class, 1);
    }

    /**
     * Validaciones: nada queda escrito.
     *
     * @return void
     */
    public function test_validaciones_no_escriben_nada(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id    = (int) $this->diagnostico_para_invitar()->id;
        $antes = $this->fila($id);

        $casos = [
            ['email', ['email' => 'no-es-un-mail'], 'Ese mail no es válido.'],
            ['fecha', ['fecha' => '2026-02-31'], 'Elegí un día y una hora reales.'],
            ['fecha', ['fecha' => '2026-11-30'], 'Ese horario ya pasó.'],
            ['duracion_minutos', ['duracion_minutos' => 20], 'Elegí 30, 45, 60 o 90 minutos.'],
            ['op', ['op' => 'x'], 'Falta el identificador del envío. Cerrá el panel y volvé a abrirlo.'],
        ];
        foreach ($casos as $caso) {
            list($campo, $cambios, $texto) = $caso;
            $respuesta = $this->invitar($id, $this->cuerpo_de_la_invitacion($cambios));
            $respuesta->assertStatus(422);
            $this->assertSame([$texto], $respuesta->json('errores.' . $campo));
        }

        $this->invitar(987654321, $this->cuerpo_de_la_invitacion())->assertStatus(404);
        $this->assertSame($antes, $this->fila($id));
        $this->assertCount(0, $this->invitaciones($id));
        $this->assertSame([], $this->llamadas_a_google());
        Mail::assertNothingSent();
    }

    /**
     * CA7. La misma `op` dos veces: un mail, un evento. La misma `op` con otros datos: 409.
     *
     * @return void
     */
    public function test_doble_clic_no_duplica(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id     = (int) $this->diagnostico_para_invitar()->id;
        $cuerpo = $this->cuerpo_de_la_invitacion();

        $this->invitar($id, $cuerpo)->assertStatus(200);
        $segunda = $this->invitar($id, $cuerpo);
        $segunda->assertStatus(200);
        $this->assertTrue($segunda->json('repetida'));
        $this->assertSame('enviada', $segunda->json('invitacion.estado'));

        $this->invitar($id, array_merge($cuerpo, ['email' => 'otra@ejemplo.test']))->assertStatus(409)->assertJson(['code' => 'op_con_otro_contenido']);
        $this->invitar((int) $this->diagnostico_para_invitar()->id, $cuerpo)->assertStatus(409)->assertJson(['code' => 'op_con_otro_contenido']);

        Mail::assertSent(InvitacionReunionMail::class, 1);
        $this->assertCount(1, $this->eventos_creados_en_google());
        $this->assertCount(1, $this->invitaciones($id));
    }

    /**
     * CA7. Con otra invitación en curso, 409 y nada nuevo.
     *
     * @return void
     */
    public function test_otra_en_curso_da_409(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar()->id;
        $this->sembrar_invitacion($id, ['op' => 'op-en-curso-1']);

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(409)->assertJson(['code' => 'invitacion_en_curso', 'message' => 'La invitación se está enviando. Esperá unos segundos.']);
        $this->invitar($id, $this->cuerpo_de_la_invitacion(['op' => 'op-en-curso-1']))->assertStatus(409)->assertJson(['code' => 'invitacion_en_curso']);

        $this->assertCount(1, $this->invitaciones($id));
        $this->assertSame([], $this->llamadas_a_google());
        Mail::assertNothingSent();
    }

    /**
     * Una `enviando` de más de dos minutos se da por cortada y deja enviar.
     *
     * @return void
     */
    public function test_en_curso_vieja_se_da_por_cortada(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar()->id;
        $this->sembrar_invitacion($id, ['created_at' => now()->subMinutes(3)->toDateTimeString()]);

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);

        $filas = $this->invitaciones($id);
        $this->assertSame('fallida', $filas[0]->estado);
        $this->assertSame('Se cortó antes de terminar: no sabemos si el mail salió.', $filas[0]->error);
        $this->assertSame('enviada', $filas[1]->estado);
    }

    /**
     * CA8. Reenviar con otra `op`: dos mails, un solo evento, la misma sala.
     *
     * @return void
     */
    public function test_reenviar_reusa_sala_y_evento(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar()->id;

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);
        $this->invitar($id, $this->cuerpo_de_la_invitacion(['meet_url' => 'https://zoom.us/j/123456']))->assertStatus(200);

        Mail::assertSent(InvitacionReunionMail::class, 2);
        $this->assertCount(1, $this->eventos_creados_en_google());
        $this->assertSame(self::$MEET_DE_PRUEBA, $this->fila($id)['reunion_meet_url'], 'El link guardado gana.');
        $filas = $this->invitaciones($id);
        $this->assertSame('existente', $filas[1]->sala_origen);
        $this->assertSame('evt-inv-1', $filas[1]->google_event_id);
        $this->assertSame(self::$MEET_DE_PRUEBA, $filas[1]->meet_url);
    }

    /**
     * CA8. Reenviar con otra fecha mueve ese evento, con la duración elegida.
     *
     * @return void
     */
    public function test_reenviar_con_otra_fecha_mueve_el_evento(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar()->id;

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);
        $this->invitar($id, $this->cuerpo_de_la_invitacion(['fecha' => '2026-12-24', 'hora' => '16:00', 'duracion_minutos' => 90]))->assertStatus(200);

        $this->assertCount(1, $this->eventos_creados_en_google());
        $parches = $this->parches();
        $this->assertCount(1, $parches);
        $this->assertStringContainsString('/events/evt-inv-1', (string) $parches[0]->url());
        $this->assertStringContainsString('sendUpdates=none', (string) $parches[0]->url());
        $this->assertStringContainsString('2026-12-24T16:00', $parches[0]->data()['start']['dateTime']);
        $this->assertStringContainsString('2026-12-24T17:30', $parches[0]->data()['end']['dateTime']);
    }

    /**
     * CA9. Google caído: 502, sin mail y la reunión intacta.
     *
     * @return void
     */
    public function test_google_caido_no_cambia_nada(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $this->google_post = 500;
        $id     = (int) $this->diagnostico_para_invitar()->id;
        $antes  = $this->fila($id);
        $cuerpo = $this->cuerpo_de_la_invitacion();

        $this->invitar($id, $cuerpo)->assertStatus(502)->assertJson(['code' => 'sala_no_disponible', 'message' => 'Google no pudo crear la sala. Pegá un link de Meet y volvé a enviar.']);
        $this->invitar($id, $cuerpo)->assertStatus(502)->assertJson(['code' => 'sala_no_disponible']);

        $this->assertSame($antes, $this->fila($id));
        $this->assertSame('fallida', $this->invitaciones($id)->first()->estado);
        Mail::assertNothingSent();
    }

    /**
     * CA9. Un evento sin link se borra.
     *
     * @return void
     */
    public function test_evento_sin_link_se_borra(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $this->google_con_link = false;
        $id    = (int) $this->diagnostico_para_invitar()->id;
        $antes = $this->fila($id);

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(502)->assertJson(['code' => 'sala_no_disponible']);

        $borrados = $this->llamadas_a_google('DELETE');
        $this->assertCount(1, $borrados);
        $this->assertStringContainsString('/events/evt-inv-1', (string) $borrados[0]->url());
        $this->assertSame($antes, $this->fila($id));
        Mail::assertNothingSent();
    }

    /**
     * CA9. Sin calendario (o tras fallar Google) sale con el link pegado; uno que no es de videollamada se rechaza.
     *
     * @return void
     */
    public function test_link_pegado(): void
    {
        Mail::fake();
        $id = (int) $this->diagnostico_para_invitar()->id;

        $sin = $this->invitar($id, $this->cuerpo_de_la_invitacion());
        $sin->assertStatus(422);
        $this->assertSame(['Pegá el link de la sala (Google Meet, Zoom o Teams).'], $sin->json('errores.meet_url'));
        $mal = $this->invitar($id, $this->cuerpo_de_la_invitacion(['meet_url' => 'https://ejemplo.test/sala']));
        $mal->assertStatus(422);
        $this->assertSame(['Ese link no es de Google Meet, Zoom ni Teams.'], $mal->json('errores.meet_url'));

        $ok = $this->invitar($id, $this->cuerpo_de_la_invitacion(['meet_url' => 'https://us02web.zoom.us/j/123456']));
        $ok->assertStatus(200);
        $this->assertNull($ok->json('aviso_calendario'));
        $this->assertSame([], $this->llamadas_a_google());
        $this->assertSame('https://us02web.zoom.us/j/123456', $this->fila($id)['reunion_meet_url']);
        $this->assertSame('pegada', $this->invitaciones($id)->first()->sala_origen);
        Mail::assertSent(InvitacionReunionMail::class, 1);

        /* Modo google que falló: el link pegado se usa y no se crea evento. */
        $this->calendario_de_la_reunion();
        $otro = (int) $this->diagnostico_para_invitar()->id;
        $this->invitar($otro, $this->cuerpo_de_la_invitacion(['meet_url' => 'https://meet.google.com/peg-ado-sala']))->assertStatus(200);
        $this->assertSame([], $this->eventos_creados_en_google());
        $this->assertSame('pegada', $this->invitaciones($otro)->first()->sala_origen);
    }

    /**
     * CA10. Mail rechazado o SMTP caído: 502, la reunión y la sala quedan, y el reintento no crea otra sala.
     *
     * @return void
     */
    public function test_mail_que_no_sale_deja_reunion_y_sala(): void
    {
        $this->calendario_de_la_reunion();
        $servidor = ServidorSmtpFake::levantar(ServidorSmtpFake::MODO_RECHAZA);
        if ($servidor === null) {
            $this->el_servidor_smtp_no_arranco();
        }
        $this->servidores[] = $servidor;
        $servidor->apuntar_el_mailer('smtp');
        config(['mail.default' => 'smtp']);

        $id     = (int) $this->diagnostico_para_invitar()->id;
        $cuerpo = $this->cuerpo_de_la_invitacion();

        $respuesta = $this->invitar($id, $cuerpo);
        $respuesta->assertStatus(502);
        $this->assertSame('mail_no_enviado', $respuesta->json('code'));
        $this->assertSame('La reunión y la sala quedaron guardadas, pero el mail no salió: el servidor rechazó esa dirección.', $respuesta->json('message'));
        $this->assertSame('fallida', $respuesta->json('invitacion.estado'));
        $this->assertSame($id, $respuesta->json('cuestionario.id'));
        $this->assertSame('agendada', $this->fila($id)['reunion_estado']);
        $this->assertSame(self::$MEET_DE_PRUEBA, $this->fila($id)['reunion_meet_url']);
        $this->invitar($id, $cuerpo)->assertStatus(502)->assertJson(['code' => 'mail_no_enviado']);

        /* SMTP caído: un puerto cerrado. */
        $servidor->bajar();
        config(['mail.default' => 'smtp_caido', 'mail.mailers.smtp_caido' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'encryption' => null, 'username' => null, 'password' => null, 'timeout' => 2, 'auth_mode' => null]]);
        $caido = $this->invitar($id, $this->cuerpo_de_la_invitacion());
        $caido->assertStatus(502);
        $this->assertSame('La reunión y la sala quedaron guardadas, pero el mail no salió: falló el servidor de correo.', $caido->json('message'));

        Mail::fake();
        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);
        Mail::assertSent(InvitacionReunionMail::class, 1);
        $this->assertCount(1, $this->eventos_creados_en_google());
        foreach ($this->invitaciones($id) as $fila) {
            $this->assertNotSame('enviando', $fila->estado);
        }
    }

    /**
     * CA11. Enviar no avisa por otro canal ni pisa mails.
     *
     * @return void
     */
    public function test_no_avisa_por_otro_canal_ni_pisa_mails(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDay());
        $id      = (int) $enviado['cuestionario']->id;
        $lead_id = (int) $enviado['lead']->id;

        $contar = function () {
            $salida = [];
            foreach (['lead_eventos_meta', 'whatsapp_web_envios', 'whatsapp_personal_messages', 'lead_messages'] as $tabla) {
                $salida[$tabla] = (int) DB::table($tabla)->count();
            }

            return $salida;
        };
        $antes           = $contar();
        $meta_antes      = $this->pedidos_a_meta();
        $plantillas      = count($this->whatsapp->plantillas);
        $textos          = count($this->whatsapp->textos);
        $mail_formulario = $this->fila($id)['email'];
        $mail_lead       = DB::table('leads')->where('id', $lead_id)->value('email');
        $marca_web       = DB::table('leads')->where('id', $lead_id)->value('reunion_web_agendada_at');
        Bus::fake();
        Queue::fake();

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);

        $this->assertSame($antes, $contar());
        $this->assertSame($meta_antes, $this->pedidos_a_meta());
        $this->assertCount($plantillas, $this->whatsapp->plantillas);
        $this->assertCount($textos, $this->whatsapp->textos);
        $this->assertSame($mail_formulario, $this->fila($id)['email']);
        $this->assertSame($mail_lead, DB::table('leads')->where('id', $lead_id)->value('email'));
        $this->assertSame($marca_web, DB::table('leads')->where('id', $lead_id)->value('reunion_web_agendada_at'));
        Queue::assertNothingPushed();
    }

    /**
     * CA12. Mismo middleware que la conversación y `enviar` clasificado como `terceros`.
     *
     * @return void
     */
    public function test_proteccion_y_clasificacion_del_agente(): void
    {
        Mail::fake();
        $id = (int) $this->diagnostico_para_invitar()->id;

        /* Las rutas existen para Lucas. */
        $this->preparar($id)->assertStatus(200);

        $clasificador = app(PanelAgentOperationClassifier::class);
        $base         = 'api/admin/cuestionarios/{id}/invitacion/';
        $this->assertSame('terceros', $clasificador->classify('POST', $base . 'enviar'));
        $this->assertNotSame('terceros', $clasificador->classify('POST', $base . 'preparar'));
        $this->assertNotSame('terceros', $clasificador->classify('POST', $base . 'vista-previa'));

        $this->loguear_a($this->crear_admin_del_tablero('Fuera de la lista'));
        $this->preparar($id)->assertStatus(404);
        $this->vista_previa($id, $this->cuerpo_de_la_invitacion())->assertStatus(404);
        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(404);
        Mail::assertNothingSent();
    }

    /**
     * CA13. La conversación suma `invitacion` sin cambiar el resto.
     *
     * @return void
     */
    public function test_la_conversacion_informa_la_ultima(): void
    {
        Mail::fake();
        $id  = (int) $this->diagnostico_para_invitar()->id;
        $url = '/api/admin/cuestionarios/' . $id . '/conversacion';

        $antes = $this->getJson($url);
        $antes->assertStatus(200);
        $this->assertSame(['ultima' => null, 'sala_cuenta' => null], $antes->json('invitacion'));
        foreach (['cuestionario', 'telefono', 'mensajes', 'hay_mas', 'antes_de', 'ventana', 'primer_contacto', 'envios_web', 'sugerencia', 'worker'] as $clave) {
            $this->assertArrayHasKey($clave, $antes->json());
        }

        $this->calendario_de_la_reunion();
        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);

        $despues = $this->getJson($url);
        $ultima  = $despues->json('invitacion.ultima');
        $this->assertSame(['id', 'estado', 'email', 'inicio', 'duracion_minutos', 'enviada_at', 'error'], array_keys($ultima));
        $this->assertSame('enviada', $ultima['estado']);
        $this->assertSame('2026-12-23 11:30', $ultima['inicio']);
        $this->assertSame('admin' . $this->lucas->id . '@test.local', $despues->json('invitacion.sala_cuenta'));

        /* Una `enviando` de más de dos minutos se presenta como fallida sin escribir. */
        $vieja = $this->sembrar_invitacion($id, ['created_at' => now()->subMinutes(3)->toDateTimeString()]);
        $this->assertSame('fallida', $this->getJson($url)->json('invitacion.ultima.estado'));
        $this->assertSame('enviando', DB::table('diagnostico_invitaciones')->where('id', $vieja)->value('estado'));
    }

    /**
     * CA14. Editar la fecha a mano conserva la duración de la invitación y la conexión que creó el evento; sin invitación, 45 minutos.
     *
     * @return void
     */
    public function test_editar_a_mano_conserva_duracion_y_conexion(): void
    {
        Mail::fake();
        $this->conectar_calendario($this->lucas, true, 'agenda-del-logueado@ejemplo.test');
        $id = (int) $this->diagnostico_para_invitar()->id;
        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);

        $editada = $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', ['inicio' => '2026-12-28 10:00']);
        $editada->assertStatus(200);
        $this->assertNull($editada->json('aviso_calendario'));
        $parches = $this->parches();
        $this->assertCount(1, $parches);
        $this->assertStringContainsString(urlencode('agenda-del-logueado@ejemplo.test'), (string) $parches[0]->url());
        $this->assertStringContainsString('2026-12-28T11:00', $parches[0]->data()['end']['dateTime']);

        /* Sin invitación: como hoy (calendario de la reunión y 45 minutos). */
        AdminSetting::set('lead_reunion_admin_id', (string) $this->lucas->id);
        AdminSetting::flush_memo();
        $sin = (int) $this->diagnostico_para_invitar(['reunion_estado' => 'agendada', 'reunion_inicio' => '2026-12-10 10:00:00', 'reunion_google_event_id' => 'evt-otro'])->id;
        $this->putJson('/api/admin/cuestionarios/' . $sin . '/reunion', ['inicio' => '2026-12-28 10:00'])->assertStatus(200);
        $parches = $this->parches();
        $this->assertStringContainsString('2026-12-28T10:45', $parches[1]->data()['end']['dateTime']);
    }
}
