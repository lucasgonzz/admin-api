<?php

namespace Tests\Feature\DiagnosticoInvitacion;

use App\Mail\InvitacionReunionMail;
use App\Models\DiagnosticoInvitacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Correcciones de la revisión 1 de la misión invitacion-reunion-diagnostico: volver a invitar después de «Dejar sin fecha», el aviso del calendario,
 * el mail dictado en un audio, el reenvío a otra casilla, el envío dado por cortado y el link con barra invertida.
 */
class CorreccionesDeLaRevisionTest extends BaseDeLaInvitacion
{
    /** Link de la sala que crea Google la segunda vez. */
    const LINK_NUEVO = 'https://meet.google.com/zzz-yyyy-xxx';

    /**
     * Invita con Google y después aprieta «Dejar sin fecha».
     *
     * @return int Id del diagnóstico.
     */
    private function invitado_y_dejado_sin_fecha(): int
    {
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar()->id;
        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(200);
        $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', ['inicio' => null])->assertStatus(200);

        $fila = $this->fila($id);
        $this->assertEmpty($fila['reunion_google_event_id']);
        $this->assertNull($fila['reunion_inicio']);
        $this->assertSame(self::$MEET_DE_PRUEBA, $fila['reunion_meet_url']);

        return $id;
    }

    /**
     * El link que quedó sin evento ni fecha es viejo: se crean evento y sala nuevos.
     *
     * @return void
     */
    public function test_volver_a_invitar_despues_de_dejar_sin_fecha_crea_otra_sala(): void
    {
        $this->usar_mail_en_memoria();
        $id = $this->invitado_y_dejado_sin_fecha();

        $preparado = $this->preparar($id);
        $preparado->assertStatus(200);
        $this->assertSame('google', $preparado->json('sala.modo'));
        $this->assertNull($preparado->json('sala.meet_url'));

        $previa = $this->vista_previa($id, $this->cuerpo_de_la_invitacion());
        $previa->assertStatus(200);
        $this->assertTrue($previa->json('sala_pendiente'));
        $this->assertStringNotContainsString(self::$MEET_DE_PRUEBA, (string) $previa->json('html'));

        $this->google_evento_id = 'evt-inv-2';
        $this->google_meet_url  = self::LINK_NUEVO;
        $this->invitar($id, $this->cuerpo_de_la_invitacion(['fecha' => '2026-12-29']))->assertStatus(200);

        $this->assertCount(2, $this->eventos_creados_en_google());
        $fila = $this->fila($id);
        $this->assertSame('evt-inv-2', $fila['reunion_google_event_id']);
        $this->assertSame(self::LINK_NUEVO, $fila['reunion_meet_url']);
        $this->assertSame(self::LINK_NUEVO, $this->invitaciones($id)->last()->meet_url);
        $mails = $this->mails_salidos();
        $this->assertCount(2, $mails);
        $this->assertStringContainsString(self::LINK_NUEVO, (string) $mails[1]->getBody());
        $this->assertStringNotContainsString(self::$MEET_DE_PRUEBA, (string) $mails[1]->getBody());
    }

    /**
     * Lo mismo cuando la sala vieja vino de la reserva web, sin ninguna invitación.
     *
     * @return void
     */
    public function test_la_sala_de_una_reserva_web_dejada_sin_fecha_es_vieja(): void
    {
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar([
            'reunion_meet_url'     => self::$MEET_DE_PRUEBA,
            'reunion_reservada_at' => '2026-11-30 10:00:00',
        ])->id;

        $this->assertSame('google', $this->preparar($id)->json('sala.modo'));
    }

    /**
     * En esa situación, si Google falla, el link que pega Lucas es el que se usa y pisa al viejo.
     *
     * @return void
     */
    public function test_con_la_sala_vieja_y_google_caido_vale_el_link_pegado(): void
    {
        Mail::fake();
        $id = $this->invitado_y_dejado_sin_fecha();
        $this->google_post = 500;

        $this->invitar($id, $this->cuerpo_de_la_invitacion())->assertStatus(502)->assertJson(['code' => 'sala_no_disponible']);
        $this->invitar($id, $this->cuerpo_de_la_invitacion(['meet_url' => self::LINK_NUEVO]))->assertStatus(200);

        $this->assertSame(self::LINK_NUEVO, $this->fila($id)['reunion_meet_url']);
    }

    /**
     * Sin calendario conectado no hay con qué crear otra sala: el link guardado sigue valiendo y no hay nada que mover.
     *
     * @return void
     */
    public function test_sin_calendario_el_link_guardado_sigue_valiendo(): void
    {
        Mail::fake();
        $id = (int) $this->diagnostico_para_invitar()->id;
        $this->invitar($id, $this->cuerpo_de_la_invitacion(['meet_url' => self::LINK_NUEVO]))->assertStatus(200);
        $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', ['inicio' => null])->assertStatus(200);

        $this->assertSame('existente', $this->preparar($id)->json('sala.modo'));
        $respuesta = $this->invitar($id, $this->cuerpo_de_la_invitacion());
        $respuesta->assertStatus(200);
        $this->assertNull($respuesta->json('aviso_calendario'));
        $this->assertSame(self::LINK_NUEVO, $this->fila($id)['reunion_meet_url']);
        $this->assertSame([], $this->llamadas_a_google());
    }

    /**
     * Sala pegada sin evento, pero la reunión ya tenía otra fecha: Lucas tiene que saber que hay que moverla a mano.
     *
     * @return void
     */
    public function test_cambiar_la_fecha_sin_evento_avisa_tambien_con_link_pegado(): void
    {
        Mail::fake();
        $id = (int) $this->diagnostico_para_invitar(['reunion_estado' => 'agendada', 'reunion_inicio' => '2026-12-10 10:00:00'])->id;

        $respuesta = $this->invitar($id, $this->cuerpo_de_la_invitacion(['meet_url' => self::LINK_NUEVO]));
        $respuesta->assertStatus(200);
        $this->assertSame('Movelo a mano en el calendario.', $respuesta->json('aviso_calendario'));
    }

    /**
     * Si otro envío dio por cortado a este mientras Google tardaba, no sale el mail.
     *
     * @return void
     */
    public function test_el_envio_dado_por_cortado_no_manda_el_mail(): void
    {
        Mail::fake();
        $this->calendario_de_la_reunion();
        $id = (int) $this->diagnostico_para_invitar()->id;

        $this->al_crear_en_google = function () use ($id): void {
            DB::table('diagnostico_invitaciones')->where('lead_cuestionario_id', $id)
                ->update(['estado' => 'fallida', 'error' => DiagnosticoInvitacion::ERROR_CORTADA]);
        };

        $respuesta = $this->invitar($id, $this->cuerpo_de_la_invitacion());
        $respuesta->assertStatus(502);
        $this->assertSame(DiagnosticoInvitacion::ERROR_CORTADA, $respuesta->json('message'));
        Mail::assertNothingSent();
        $this->assertSame('fallida', $this->invitaciones($id)->first()->estado);
    }

    /**
     * Una barra invertida engaña al que lee el host: no es un link admitido.
     *
     * @return void
     */
    public function test_el_link_con_barra_invertida_no_se_acepta(): void
    {
        $this->usar_mail_en_memoria();
        $id    = (int) $this->diagnostico_para_invitar()->id;
        $trampa = 'https://evil.test\\@meet.google.com/abc';

        $respuesta = $this->invitar($id, $this->cuerpo_de_la_invitacion(['meet_url' => $trampa]));
        $respuesta->assertStatus(422);
        $this->assertArrayHasKey('meet_url', (array) $respuesta->json('errores'));
        $this->assertSame([], $this->mails_salidos());

        $this->assertTrue($this->vista_previa($id, $this->cuerpo_de_la_invitacion(['meet_url' => $trampa]))->json('sala_pendiente'));
    }

    /**
     * Los textos de los avisos del mail después de preparar.
     *
     * @param int $id Id del diagnóstico.
     *
     * @return array{0: string, 1: array<int, string>} Mail cargado y avisos.
     */
    private function mail_y_avisos(int $id): array
    {
        $respuesta = $this->preparar($id);
        $respuesta->assertStatus(200);

        $textos = [];
        foreach ($respuesta->json('avisos') as $aviso) {
            if ($aviso['campo'] === 'email') {
                $textos[] = $aviso['texto'];
            }
        }

        return [(string) $respuesta->json('campos.email'), $textos];
    }

    /**
     * El aviso del mail que la IA entendió y no está escrito.
     *
     * @return string
     */
    private function aviso_de_dictado(): string
    {
        return 'La IA entendió «dictado@ejemplo.test» en la charla, pero no está escrito tal cual (¿lo dictó en un audio?). Revisá cuál va.';
    }

    /**
     * Mail dictado con el formulario cargado: no se dice que no pasó un mail.
     *
     * @return void
     */
    public function test_mail_dictado_con_formulario_cargado(): void
    {
        $diagnostico = $this->diagnostico_para_invitar();
        $this->mensaje($diagnostico, 'in', 'te mandé un audio con el correo');
        $this->ia_respuesta = ['email' => 'Dictado@ejemplo.test'];

        list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

        $this->assertSame('formulario@ejemplo.test', $mail);
        $this->assertSame([$this->aviso_de_dictado()], $avisos);
    }

    /**
     * Mail dictado con una invitación anterior.
     *
     * @return void
     */
    public function test_mail_dictado_con_invitacion_previa(): void
    {
        $diagnostico = $this->diagnostico_para_invitar();
        $this->sembrar_invitacion((int) $diagnostico->id, ['estado' => 'enviada', 'email' => 'anterior@ejemplo.test']);
        $this->mensaje($diagnostico, 'in', 'te mandé un audio con el correo');
        $this->ia_respuesta = ['email' => 'dictado@ejemplo.test'];

        list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

        $this->assertSame('anterior@ejemplo.test', $mail);
        $this->assertSame([$this->aviso_de_dictado()], $avisos);
    }

    /**
     * Sin respaldo el campo queda vacío: se conserva el aviso de descarte y se suma la pista del audio, sin cargar el valor.
     *
     * @return void
     */
    public function test_mail_dictado_sin_respaldo(): void
    {
        $diagnostico = $this->diagnostico_para_invitar(['email' => '']);
        $this->mensaje($diagnostico, 'in', 'te mandé un audio con el correo');
        $this->ia_respuesta = ['email' => 'dictado@ejemplo.test'];

        list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

        $this->assertSame('', $mail);
        $this->assertSame([
            'La IA leyó un mail que no está en la charla y lo descartamos. Escribilo a mano.',
            'No está escrito tal cual en la charla (¿lo dictó en un audio?). Confirmalo antes de escribirlo.',
        ], $avisos);
    }

    /**
     * Reenvío con un mail nuevo en el chat: Lucas ve a cuál fue la anterior.
     *
     * @return void
     */
    public function test_reenvio_a_otra_casilla_avisa_a_cual_fue_la_anterior(): void
    {
        $diagnostico = $this->diagnostico_para_invitar(['email' => '']);
        $this->sembrar_invitacion((int) $diagnostico->id, ['estado' => 'enviada', 'email' => 'anterior@ejemplo.test']);
        $this->mensaje($diagnostico, 'in', 'mandalo a nuevo@ejemplo.test');

        list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

        $this->assertSame('nuevo@ejemplo.test', $mail);
        $this->assertSame(['La invitación anterior fue a anterior@ejemplo.test.'], $avisos);
    }

    /**
     * Lo que la IA copia letra por letra y no tiene formato de mail: dictado en un audio o escrito incompleto.
     *
     * @return array<string, array{0: string}>
     */
    public function mails_ilegibles(): array
    {
        return [
            'dictado en un audio' => ['caro arroba ejemplo punto test'],
            'escrito incompleto'  => ['caro@ejemplo'],
        ];
    }

    /**
     * El aviso del mail que pasó por la charla y no se puede usar.
     *
     * @return string
     */
    private function aviso_de_ilegible(): string
    {
        return 'En la charla pasó un mail que no se pudo leer bien (¿lo dictó en un audio o lo escribió incompleto?). Revisá cuál va.';
    }

    /**
     * Mail ilegible con el formulario cargado: no se dice que no pasó un mail.
     *
     * @dataProvider mails_ilegibles
     *
     * @param string $leido Lo que devolvió la IA.
     *
     * @return void
     */
    public function test_mail_ilegible_con_formulario_cargado(string $leido): void
    {
        $diagnostico = $this->diagnostico_para_invitar();
        $this->mensaje($diagnostico, 'in', 'mi mail es ' . $leido);
        $this->ia_respuesta = ['email' => $leido];

        list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

        $this->assertSame('formulario@ejemplo.test', $mail);
        $this->assertSame([$this->aviso_de_ilegible()], $avisos);
    }

    /**
     * Mail ilegible con una invitación anterior.
     *
     * @dataProvider mails_ilegibles
     *
     * @param string $leido Lo que devolvió la IA.
     *
     * @return void
     */
    public function test_mail_ilegible_con_invitacion_previa(string $leido): void
    {
        $diagnostico = $this->diagnostico_para_invitar();
        $this->sembrar_invitacion((int) $diagnostico->id, ['estado' => 'enviada', 'email' => 'anterior@ejemplo.test']);
        $this->mensaje($diagnostico, 'in', 'mi mail es ' . $leido);
        $this->ia_respuesta = ['email' => $leido];

        list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

        $this->assertSame('anterior@ejemplo.test', $mail);
        $this->assertSame([$this->aviso_de_ilegible()], $avisos);
    }

    /**
     * Si el lead dejó un mail bien escrito en el chat, está a la vista: lo ilegible de la IA no suma aviso.
     *
     * @return void
     */
    public function test_mail_ilegible_con_mail_escrito_en_el_chat(): void
    {
        $diagnostico = $this->diagnostico_para_invitar(['email' => '']);
        $this->mensaje($diagnostico, 'in', 'mandalo a nuevo@ejemplo.test');
        $this->ia_respuesta = ['email' => 'nuevo arroba ejemplo punto test'];

        list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

        $this->assertSame('nuevo@ejemplo.test', $mail);
        $this->assertSame([], $avisos);
    }

    /**
     * «null» (o «no», «ninguno») escrito como texto es que la IA no leyó ningún mail.
     *
     * @return void
     */
    public function test_la_ia_que_dice_null_como_texto_no_leyo_un_mail(): void
    {
        $diagnostico = $this->diagnostico_para_invitar();
        $this->mensaje($diagnostico, 'in', 'dale, nos vemos');

        foreach (['null', 'No', 'ninguno'] as $vacio) {
            $this->ia_respuesta = ['email' => $vacio];

            list($mail, $avisos) = $this->mail_y_avisos((int) $diagnostico->id);

            $this->assertSame('formulario@ejemplo.test', $mail);
            $this->assertSame(['No pasó un mail por el chat: es el que dejó en el formulario.'], $avisos);
        }
    }
}
