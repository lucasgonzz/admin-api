<?php

namespace Tests\Feature\Cuestionario;

use App\Models\AdminTask;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * La videollamada con Lucas que se reserva desde el resultado del cuestionario (misión formulario-calificacion-leads, criterios CA10 y
 * CA11 del PLAN; contratos C2 `GET api/landing/diagnostico/{uuid}/turnos` y C3 `POST api/landing/diagnostico/{uuid}/reserva`).
 *
 * Lo pedido por Lucas: sólo el que CALIFICA agenda una videollamada con él, en la misma pantalla del resultado. Con el calendario de
 * Lucas conectado se ofrecen horarios libres reales (Google Calendar, con Meet y la invitación al mail del lead); sin calendario se
 * ofrece día y franja (mañana o tarde) y queda una tarea «Coordinar reunión» para Lucas. El calendario de Lucas no es público: el
 * tibio y el descalificado no pueden pedir turnos ni reservar (404).
 *
 * Usa la base de la reunión con Lucas de la misión embudo-prueba-y-reunion-lucas (`BaseDePruebaYReunion`, que trae el Google simulado,
 * el calendario conectado y los helpers de eventos). El reloj es el martes 1/12/2026 a las 11:00 de Argentina.
 *
 * Hoy están EN ROJO: las rutas no existen (404).
 */
class ReunionDesdeElCuestionarioTest extends BaseDelCuestionario
{
    /** @var \App\Models\Admin Lucas, el admin de la reunión. */
    private $lucas;

    /**
     * Las tareas de la reunión de un lead.
     *
     * @param \App\Models\Lead $lead
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    private function tareas_de_la_reunion($lead)
    {
        return AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->get();
    }

    /**
     * Calificado + Lucas con su calendario conectado y nada ocupado, o sin calendario.
     *
     * @param bool $con_calendario
     *
     * @return void
     */
    private function armar_a_lucas(bool $con_calendario): void
    {
        $this->lucas = $this->crear_a_lucas_para_la_reunion($con_calendario);
    }

    /**
     * CA10. Pedir turnos con un uuid que no existe, o el de un tibio o el de un descalificado, es un 404 `no_disponible` (el calendario de
     * Lucas no es público) y no consulta Google. Reservar con esos mismos uuid es un 404 y no crea tarea ni evento.
     *
     * @return void
     */
    public function test_turnos_404_si_no_califica(): void
    {
        $this->armar_a_lucas(true);

        $tibio         = $this->enviar_y_obtener('tibio');
        $descalificado = $this->enviar_y_obtener('descalificado');

        foreach (['uuid inexistente' => (string) Str::uuid(), 'tibio' => $tibio['uuid'], 'descalificado' => $descalificado['uuid']] as $cual => $uuid) {
            $respuesta = $this->turnos_de($uuid);
            $respuesta->assertStatus(404);
            $this->assertSame('no_disponible', $respuesta->json('codigo'), "Turnos de {$cual}.");

            $this->reservar_turno($uuid, ['inicio' => '2026-12-03 11:00'])->assertStatus(404);
            $this->reservar_turno($uuid, ['dia' => '2026-12-03', 'franja' => 'tarde'])->assertStatus(404);
        }

        $this->assertSame([], $this->llamadas_a_google(), 'Sin turnos para ellos, no se le pregunta nada a Google.');
        $this->assertSame(0, AdminTask::query()->where('created_via', 'reunion_lucas')->count(), 'Ninguna tarea de reunión.');
        $this->assertSame([], $this->eventos_creados_en_google(), 'Ningún evento en el calendario.');
    }

    /**
     * CA10. Con el calendario conectado: modo `calendario`, duración 45, y los horarios son libres de verdad: de lunes a viernes, de 10:00 a
     * 18:00, desde dos horas adelante, y ninguno empieza entre las 09:30 y las 10:59 del día en que Google tiene un evento de 10:00 a 11:00.
     * Cada horario trae su `hasta` (inicio + 45 minutos).
     *
     * @return void
     */
    public function test_turnos_con_calendario_respetan_ocupados(): void
    {
        $this->armar_a_lucas(true);
        /* Miércoles 2/12 de 10:00 a 11:00 ocupado en el calendario de Lucas. */
        $this->ocupados_de_google = [['2026-12-02T10:00:00-03:00', '2026-12-02T11:00:00-03:00']];
        $enviado = $this->enviar_y_obtener('calificado');

        $respuesta = $this->turnos_de($enviado['uuid']);
        $respuesta->assertStatus(200);

        $this->assertSame('calendario', $respuesta->json('modo'));
        $this->assertSame(45, $respuesta->json('duracion_minutos'));
        $dias = $respuesta->json('dias');
        $this->assertNotEmpty($dias, 'Hay días con horarios.');

        $ahora_mas_dos_horas = Carbon::now('America/Argentina/Buenos_Aires')->addHours(2);
        $dia_ocupado         = null;
        foreach ($dias as $dia) {
            $fecha = Carbon::parse($dia['fecha'], 'America/Argentina/Buenos_Aires');
            $this->assertTrue($fecha->isWeekday(), "{$dia['fecha']}: sólo de lunes a viernes.");
            $this->assertNotEmpty($dia['horarios'], "{$dia['fecha']}: un día sin horarios no se lista.");

            foreach ($dia['horarios'] as $horario) {
                $inicio = Carbon::parse($dia['fecha'] . ' ' . $horario['hora'], 'America/Argentina/Buenos_Aires');
                $this->assertGreaterThanOrEqual('10:00', $horario['hora'], "{$dia['fecha']} {$horario['hora']}: no antes de las 10:00.");
                $this->assertTrue($inicio->copy()->addMinutes(45)->format('H:i') <= '18:00', "{$dia['fecha']} {$horario['hora']}: tiene que terminar antes de las 18:00.");
                $this->assertTrue($inicio->greaterThanOrEqualTo($ahora_mas_dos_horas), "{$dia['fecha']} {$horario['hora']}: no antes de dos horas adelante.");
                $this->assertSame($inicio->copy()->addMinutes(45)->format('H:i'), $horario['hasta'], "{$dia['fecha']} {$horario['hora']}: el «hasta» es inicio + 45 minutos.");
            }

            if ($dia['fecha'] === '2026-12-02') {
                $dia_ocupado = $dia;
            }
        }

        $this->assertNotNull($dia_ocupado, 'El miércoles 2/12 tiene horarios libres (el resto del día).');
        $horas = array_column($dia_ocupado['horarios'], 'hora');
        foreach ($horas as $hora) {
            $this->assertFalse($hora >= '09:30' && $hora <= '10:59', "El horario {$hora} del 2/12 pisa el evento de Google de 10:00 a 11:00.");
        }
        $this->assertContains('11:00', $horas, 'Pero a las 11:00, cuando se libera, sí se ofrece.');

        $freebusy = array_filter($this->llamadas_a_google('POST'), function ($pedido) {
            return strpos((string) $pedido->url(), 'freeBusy') !== false;
        });
        $this->assertNotEmpty($freebusy, 'Los horarios salen de consultar el freeBusy del calendario de Lucas.');
    }

    /**
     * CA10. Sin calendario conectado: modo `franjas` con los próximos 5 días hábiles desde mañana (sin sábados ni domingos), cada uno con
     * `manana` y `tarde`. No se le pregunta nada a Google ni se inventan horarios.
     *
     * @return void
     */
    public function test_turnos_en_franjas_sin_calendario(): void
    {
        $this->armar_a_lucas(false);
        $enviado = $this->enviar_y_obtener('calificado');

        $respuesta = $this->turnos_de($enviado['uuid']);
        $respuesta->assertStatus(200);

        $this->assertSame('franjas', $respuesta->json('modo'));
        $dias = $respuesta->json('dias');
        $this->assertSame(
            ['2026-12-02', '2026-12-03', '2026-12-04', '2026-12-07', '2026-12-08'],
            array_column($dias, 'fecha'),
            'Los próximos 5 días hábiles desde mañana (miércoles 2/12): sin el sábado 5 ni el domingo 6.'
        );
        foreach ($dias as $dia) {
            $this->assertSame(['manana', 'tarde'], array_column($dia['franjas'], 'clave'), "{$dia['fecha']}: mañana y tarde.");
            $this->assertSame(['Mañana (10 a 13 h)', 'Tarde (14 a 18 h)'], array_column($dia['franjas'], 'texto'));
        }
        $this->assertSame([], $this->llamadas_a_google(), 'Sin calendario no se consulta a Google.');
    }

    /**
     * CA10 (Google caído). Con el calendario conectado pero Google fallando, se cae al modo `franjas`: no se muestran horarios inventados.
     *
     * @return void
     */
    public function test_turnos_en_franjas_si_google_falla(): void
    {
        $this->armar_a_lucas(true);
        $this->estado_del_freebusy = 500;
        $enviado = $this->enviar_y_obtener('calificado');

        $respuesta = $this->turnos_de($enviado['uuid']);
        $respuesta->assertStatus(200);

        $this->assertSame('franjas', $respuesta->json('modo'), 'Si Google falla, día y franja en lugar de horarios.');
        $this->assertCount(5, $respuesta->json('dias'));
        $this->assertSame([], $this->eventos_creados_en_google());
    }

    /**
     * CA11. Reservar un horario libre con el calendario conectado: 201 `agendada` con el link de Meet; UN evento en el calendario de Lucas
     * con el lead invitado; UNA tarea `reunion_lucas` para Lucas con el horario y el link, y con el resumen de lo que respondió; y la
     * fila del cuestionario con la reunión (estado, texto y Meet).
     *
     * @return void
     */
    public function test_reserva_agendada_con_meet(): void
    {
        $this->armar_a_lucas(true);
        $enviado = $this->enviar_y_obtener('calificado', ['email' => 'raul@ferreteria.test']);
        $inicio  = $this->primer_horario_libre($enviado['uuid']);

        $respuesta = $this->reservar_turno($enviado['uuid'], [
            'inicio' => $inicio, 'fbp' => self::FBP, 'event_source_url' => self::URL_PAGINA,
        ]);
        $respuesta->assertStatus(201);

        $this->assertSame('agendada', $respuesta->json('estado'));
        $this->assertSame(self::$MEET_DE_PRUEBA, $respuesta->json('meet_url'), 'Devuelve el link de la videollamada.');
        $this->assertNotEmpty($respuesta->json('turno.texto'), 'Devuelve el turno en texto para mostrar («jueves 3/12 a las 10:00»).');

        /* El evento de Google. */
        $eventos = $this->eventos_creados_en_google();
        $this->assertCount(1, $eventos, 'Un único evento con Meta en el calendario.');
        $this->assertStringContainsString(urlencode(self::$CALENDARIO_DE_LUCAS), (string) $eventos[0]->url(), 'El evento va al calendario de Lucas.');
        $cuerpo = json_encode($eventos[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString(str_replace(' ', 'T', $inicio), $cuerpo, 'Arranca en el horario elegido.');
        $this->assertStringContainsString('raul@ferreteria.test', $cuerpo, 'El lead queda invitado con su mail.');

        /* La tarea para Lucas. */
        $tareas = $this->tareas_de_la_reunion($enviado['lead']);
        $this->assertCount(1, $tareas, 'Una sola tarea de la reunión.');
        $this->assertSame([(int) $this->lucas->id], $this->asignados_de($tareas[0]), 'La tarea es para Lucas.');
        $this->assertStringContainsString(Carbon::parse($inicio)->format('H:i'), (string) $tareas[0]->title, 'La hora va en el título.');
        $contenido = (string) $tareas[0]->content;
        $this->assertStringContainsString(self::$MEET_DE_PRUEBA, $contenido, 'El link de Meet va en el contenido.');
        foreach (['Ferretería', '4 a 10'] as $dato) {
            $this->assertStringContainsString($dato, $contenido, "El resumen del cuestionario va en la tarea: «{$dato}».");
        }

        /* La fila del cuestionario. */
        $fila = $this->fila_del_cuestionario($enviado['uuid']);
        $this->assertSame('agendada', $fila->reunion_estado);
        $this->assertSame(self::$MEET_DE_PRUEBA, $fila->reunion_meet_url);
        $this->assertSame($respuesta->json('turno.texto'), $fila->reunion_texto);
        $this->assertNotNull($fila->reunion_inicio);
        $this->assertNotNull($fila->reunion_reservada_at);
    }

    /**
     * CA11. Un horario que ya no está libre (Google tiene un evento de 10:00 a 11:00) es un 409 `turno_tomado` que trae los turnos
     * frescos (la misma forma que el GET, sin ese horario) y NO crea tarea ni evento ni marca de reunión.
     *
     * @return void
     */
    public function test_turno_tomado(): void
    {
        $this->armar_a_lucas(true);
        $this->ocupados_de_google = [['2026-12-02T10:00:00-03:00', '2026-12-02T11:00:00-03:00']];
        $enviado = $this->enviar_y_obtener('calificado');

        $respuesta = $this->reservar_turno($enviado['uuid'], ['inicio' => '2026-12-02 10:00']);
        $respuesta->assertStatus(409);

        $this->assertSame('turno_tomado', $respuesta->json('codigo'));
        $turnos = $respuesta->json('turnos');
        $this->assertSame('calendario', $turnos['modo'], 'Trae los turnos frescos con la forma del GET.');
        $this->assertNotEmpty($turnos['dias']);
        foreach ($turnos['dias'] as $dia) {
            foreach ($dia['horarios'] as $horario) {
                $this->assertFalse($dia['fecha'] === '2026-12-02' && $horario['hora'] >= '09:30' && $horario['hora'] <= '10:59', 'El horario tomado no se vuelve a ofrecer.');
            }
        }

        $this->assertSame(0, $this->tareas_de_la_reunion($enviado['lead'])->count(), 'Ninguna tarea.');
        $this->assertSame([], $this->eventos_creados_en_google(), 'Ningún evento.');
        $this->assertNull($this->fila_del_cuestionario($enviado['uuid'])->reunion_estado, 'La fila no registra reunión.');
        $this->assertNull(DB::table('leads')->where('id', $enviado['lead']->id)->value('reunion_web_agendada_at'), 'Ni la marca de que reservó.');
    }

    /**
     * CA11. Sin calendario conectado, `{dia, franja: "tarde"}` es un 201 `a_coordinar` sin link de Meet: queda la tarea «Coordinar reunión
     * con …» para Lucas con el día y «tarde», ningún evento en Google, y la fila del cuestionario con la reunión a coordinar.
     *
     * @return void
     */
    public function test_reserva_a_coordinar(): void
    {
        $this->armar_a_lucas(false);
        $enviado = $this->enviar_y_obtener('calificado');

        $respuesta = $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'tarde']);
        $respuesta->assertStatus(201);

        $this->assertSame('a_coordinar', $respuesta->json('estado'));
        $this->assertNull($respuesta->json('meet_url'), 'Sin calendario no hay Meet todavía.');
        $this->assertNotEmpty($respuesta->json('turno.texto'));

        $this->assertSame([], $this->eventos_creados_en_google(), 'Ningún evento en Google.');

        $tareas = $this->tareas_de_la_reunion($enviado['lead']);
        $this->assertCount(1, $tareas, 'Una sola tarea.');
        $this->assertSame([(int) $this->lucas->id], $this->asignados_de($tareas[0]), 'Para Lucas.');
        $this->assertStringContainsString('Coordinar reunión', (string) $tareas[0]->title);
        $this->assertStringContainsString('tarde', (string) $tareas[0]->title . ' ' . (string) $tareas[0]->content, 'Lo que pidió el lead queda en la tarea.');
        $this->assertMatchesRegularExpression('/2026-12-03|03\/12|3\/12|jueves/i', (string) $tareas[0]->title . ' ' . (string) $tareas[0]->content, 'Y el día también.');

        $fila = $this->fila_del_cuestionario($enviado['uuid']);
        $this->assertSame('a_coordinar', $fila->reunion_estado);
        $this->assertNull($fila->reunion_meet_url);
        $this->assertNotNull($fila->reunion_reservada_at);
    }

    /**
     * CA11. Reservar dos veces es idempotente: el segundo POST es un 409 `ya_reservado` con la reunión que ya tenía, y sigue habiendo UNA
     * tarea y UN evento. Después, el GET de turnos devuelve esa reunión en `reservado` y ningún día.
     *
     * @return void
     */
    public function test_segunda_reserva_409(): void
    {
        $this->armar_a_lucas(true);
        $enviado = $this->enviar_y_obtener('calificado');
        $inicio  = $this->primer_horario_libre($enviado['uuid']);

        $primera = $this->reservar_turno($enviado['uuid'], ['inicio' => $inicio]);
        $primera->assertStatus(201);

        $segunda = $this->reservar_turno($enviado['uuid'], ['inicio' => $inicio]);
        $segunda->assertStatus(409);
        $this->assertSame('ya_reservado', $segunda->json('codigo'));
        $this->assertSame('agendada', $segunda->json('reservado.estado'));
        $this->assertSame($primera->json('turno.texto'), $segunda->json('reservado.texto'));
        $this->assertSame(self::$MEET_DE_PRUEBA, $segunda->json('reservado.meet_url'));

        $this->assertSame(1, $this->tareas_de_la_reunion($enviado['lead'])->count(), 'Sigue habiendo una sola tarea.');
        $this->assertCount(1, $this->eventos_creados_en_google(), 'Sigue habiendo un solo evento.');

        /* Otro horario o franja tampoco duplica. */
        $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-04', 'franja' => 'manana'])->assertStatus(409);
        $this->assertSame(1, $this->tareas_de_la_reunion($enviado['lead'])->count());

        /* El GET ya no ofrece turnos: cuenta lo que reservó. */
        $turnos = $this->turnos_de($enviado['uuid']);
        $turnos->assertStatus(200);
        $this->assertSame([], $turnos->json('dias'), 'Ya reservó: no hay días para elegir.');
        $this->assertSame('agendada', $turnos->json('reservado.estado'));
        $this->assertSame($primera->json('turno.texto'), $turnos->json('reservado.texto'));
        $this->assertSame(self::$MEET_DE_PRUEBA, $turnos->json('reservado.meet_url'));
    }

    /**
     * CA11 (formato). Un cuerpo que no es `{inicio}` ni `{dia, franja}` válidos, con una clave de más, una franja que no existe o un inicio
     * mal escrito, es un 422 y no escribe nada.
     *
     * @return void
     */
    public function test_formato_invalido_422(): void
    {
        $this->armar_a_lucas(false);
        $enviado = $this->enviar_y_obtener('calificado');

        $malos = [
            'vacío'                        => [],
            'inicio mal escrito'           => ['inicio' => 'mañana a la tarde'],
            'franja que no existe'         => ['dia' => '2026-12-03', 'franja' => 'noche'],
            'día sin franja'               => ['dia' => '2026-12-03'],
            'franja sin día'               => ['franja' => 'tarde'],
            'clave de más'                 => ['dia' => '2026-12-03', 'franja' => 'tarde', 'resultado' => 'calificado'],
            'día que no es una fecha'      => ['dia' => 'jueves', 'franja' => 'tarde'],
        ];

        foreach ($malos as $cual => $cuerpo) {
            $this->reservar_turno($enviado['uuid'], $cuerpo)->assertStatus(422);
        }

        $this->assertSame(0, $this->tareas_de_la_reunion($enviado['lead'])->count(), 'Ningún formato inválido crea tarea.');
        $this->assertNull($this->fila_del_cuestionario($enviado['uuid'])->reunion_estado);
    }
}
