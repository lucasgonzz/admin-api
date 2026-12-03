<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminTask;
use App\Services\LeadFlujoEntradaService;
use App\Services\ReunionConLucasService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La reunión con Lucas cuando su Google Calendar está conectado (misión embudo-prueba-y-reunion-lucas, criterio CA9 del PLAN; §2.3).
 *
 * Lo pedido por Lucas: si al lead le gusta la plataforma, se coordina una reunión con el dueño (Lucas) para explicarle la
 * implementación, escuchar sus dudas y las modificaciones que necesite. Con el calendario de Lucas conectado, Martín le ofrece
 * horarios libres reales, y al elegir uno se crea el evento con Meet, la tarea para Lucas y el mensaje al lead lleva el link.
 *
 * Google va simulado (token, freeBusy y alta de evento con `Http::fake`): nada sale a la red. Reloj fijo: martes 1/12/2026 a las
 * 11:00 de Argentina; ocupados: martes 13:00–14:00 y miércoles 10:00–11:00.
 *
 * Hoy están EN ROJO: el servicio de la reunión no existe (el bloque no ofrece horarios ni el turno crea evento ni tarea).
 */
class ReunionConCalendarioTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /** @var \App\Models\Admin Lucas, el admin de la reunión (con su calendario conectado). */
    private $lucas;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_pyr(true);
        $this->sellar_el_flujo_un_dia_atras();
        $this->sembrar_protocolo_de_leads();
        $this->espiar_whatsapp();

        $this->lucas = $this->crear_a_lucas_para_la_reunion(true);
        $this->fakear_google();
        $this->ocupados_de_google = [
            ['2026-12-01T13:00:00-03:00', '2026-12-01T14:00:00-03:00'],
            ['2026-12-02T10:00:00-03:00', '2026-12-02T11:00:00-03:00'],
        ];
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * CA9. El bloque de la reunión de un lead con el link enviado lista horarios libres (`AAAA-MM-DD HH:MM`): sólo lunes a viernes de
     * 10:00 a 18:00 con lugar para los 45 minutos, desde dos horas adelante, y NO incluye lo ocupado en Google (martes 13:00 y 13:30,
     * miércoles 10:00 y 10:30). Le dice a Martín que devuelva `reunion_lucas` con el `inicio` elegido.
     *
     * @return void
     */
    public function test_bloque_ofrece_horarios_libres(): void
    {
        $lead   = $this->lead_con_la_bienvenida('link_enviado');
        $bloque = ReunionConLucasService::bloque_para_el_agente(true);

        $this->assertTextoContieneSinMayusculas('REUNIÓN CON LUCAS', $bloque, 'El bloque es la reunión con Lucas');
        $this->assertTextoContiene('reunion_lucas', $bloque, 'Le dice cómo devolver la elección');

        $horarios = $this->horarios_del_bloque($bloque);
        $this->assertGreaterThanOrEqual(2, count($horarios), 'Lista al menos dos horarios libres para que el lead elija.');

        foreach (['2026-12-01 13:00', '2026-12-01 13:30', '2026-12-02 10:00', '2026-12-02 10:30'] as $ocupado) {
            $this->assertNotContains($ocupado, $horarios, "El horario {$ocupado} pisa un evento de Google: no se ofrece.");
        }

        $desde = Carbon::now('America/Argentina/Buenos_Aires')->addHours(2);
        foreach ($horarios as $horario) {
            $inicio = Carbon::parse($horario, 'America/Argentina/Buenos_Aires');
            $this->assertTrue($inicio->isWeekday(), "{$horario}: sólo de lunes a viernes.");
            $this->assertGreaterThanOrEqual('10:00', $inicio->format('H:i'), "{$horario}: no antes de las 10:00.");
            $this->assertLessThanOrEqual('17:15', $inicio->format('H:i'), "{$horario}: la reunión de 45 minutos tiene que terminar antes de las 18:00.");
            $this->assertTrue($inicio->greaterThanOrEqualTo($desde), "{$horario}: no antes de dos horas adelante.");
        }

        $freebusy = array_filter($this->llamadas_a_google('POST'), function ($pedido) {
            return strpos((string) $pedido->url(), 'freeBusy') !== false;
        });
        $this->assertNotEmpty($freebusy, 'Los horarios salen de consultar el freeBusy del calendario de Lucas.');
    }

    /**
     * CA9. Un paquete con `reunion_lucas.inicio` igual a un horario listado crea UN evento (POST a `events` con
     * `conferenceDataVersion=1`, en el calendario de Lucas, con el lead invitado), UNA tarea `reunion_lucas` para Lucas con la fecha y
     * la hora en el título y el link de Meet en el contenido, y el mensaje que sale al lead contiene el link de Meet. El estado del lead
     * no cambia.
     *
     * @return void
     */
    public function test_agenda_evento_con_meet_y_tarea(): void
    {
        $lead        = $this->lead_con_la_bienvenida('link_enviado');
        $lead->email = 'dueno@ferreteria.test';
        $lead->save();

        $horarios = $this->horarios_del_bloque(ReunionConLucasService::bloque_para_el_agente(true));
        $this->assertNotEmpty($horarios, 'Precondición: el bloque ofrece horarios.');
        $elegido = $horarios[0];
        $inicio  = Carbon::parse($elegido, 'America/Argentina/Buenos_Aires');

        $mensaje = $this->aplicar_la_reunion($lead, $this->paquete_ia(
            'Perfecto, quedamos para ese horario.',
            'link_enviado',
            'conversacional',
            [],
            ['reunion_lucas' => ['inicio' => $elegido]]
        ));

        $eventos = $this->eventos_creados_en_google();
        $this->assertCount(1, $eventos, 'Se crea un único evento con Meet en el calendario.');
        $this->assertStringContainsString(urlencode(self::$CALENDARIO_DE_LUCAS), (string) $eventos[0]->url(), 'El evento va al calendario de Lucas.');
        $cuerpo = json_encode($eventos[0]->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Reunión con Lucas', $cuerpo, 'El título del evento es «[CC] Reunión con Lucas — <lead>».');
        $this->assertStringContainsString(str_replace(' ', 'T', $elegido), $cuerpo, 'El evento arranca en el horario elegido.');
        $this->assertStringContainsString('dueno@ferreteria.test', $cuerpo, 'El lead queda invitado (tiene mail).');

        $tareas = AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->get();
        $this->assertCount(1, $tareas, 'Una sola tarea de la reunión.');
        $this->assertSame([(int) $this->lucas->id], $this->asignados_de($tareas[0]), 'La tarea es para Lucas.');
        $this->assertStringContainsString($inicio->format('H:i'), (string) $tareas[0]->title, 'La hora va en el título de la tarea.');
        $this->assertMatchesRegularExpression('/' . preg_quote($inicio->format('Y-m-d'), '/') . '|' . preg_quote($inicio->format('d/m'), '/') . '|' . preg_quote($inicio->format('j/n'), '/') . '/', (string) $tareas[0]->title, 'Y la fecha también.');
        $this->assertStringContainsString(self::$MEET_DE_PRUEBA, (string) $tareas[0]->content, 'El contenido de la tarea trae el link de Meet.');

        $this->assertStringContainsString(self::$MEET_DE_PRUEBA, (string) $mensaje->content, 'El mensaje al lead trae el link de la videollamada.');
        $this->assertSame('link_enviado', (string) $lead->fresh()->status, 'La reunión no cambia el estado del lead.');
    }

    /**
     * CA9. Repetir el paquete (un segundo turno con la misma elección) no crea otro evento ni otra tarea.
     *
     * @return void
     */
    public function test_idempotente(): void
    {
        $lead     = $this->lead_con_la_bienvenida('link_enviado');
        $horarios = $this->horarios_del_bloque(ReunionConLucasService::bloque_para_el_agente(true));
        $this->assertNotEmpty($horarios, 'Precondición: el bloque ofrece horarios.');
        $paquete  = $this->paquete_ia('Perfecto, quedamos.', 'link_enviado', 'conversacional', [], ['reunion_lucas' => ['inicio' => $horarios[0]]]);

        $this->aplicar_la_reunion($lead, $paquete);
        $this->assertCount(1, $this->eventos_creados_en_google(), 'Precondición: el primer turno creó el evento.');

        $this->avanzar(120);
        $this->mensaje_del_lead($lead, 'Dale, confirmo');
        $this->aplicar_la_reunion($lead, $paquete);

        $this->assertCount(1, $this->eventos_creados_en_google(), 'El segundo turno no crea otro evento.');
        $this->assertSame(1, AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->count(), 'Ni otra tarea.');
    }

    /**
     * Aplica la reunión con Lucas sobre un paquete del agente y devuelve el mensaje resultante con la forma de un `LeadMessage` (`content`).
     *
     * Ronda 2 (3/12/2026): Martín ya NO propone ni agenda reuniones y `LeadPruebaYReunionService` descarta la clave `reunion_lucas`; el
     * servicio de la reunión queda apagado pero intacto (E5). Estos tests lo siguen fijando por su punto de entrada propio
     * (`ReunionConLucasService::aplicar`), con las mismas aserciones de la ronda 1.
     *
     * @param \App\Models\Lead        $lead
     * @param array<string, mixed> $paquete Paquete del agente con `reunion_lucas`.
     *
     * @return \stdClass Con `content`: el `mensaje_sugerido` que sale al lead.
     */
    private function aplicar_la_reunion(\App\Models\Lead $lead, array $paquete): \stdClass
    {
        $resultado = \App\Services\ReunionConLucasService::aplicar($lead->fresh(), $paquete);

        return (object) ['content' => (string) (isset($resultado['mensaje_sugerido']) ? $resultado['mensaje_sugerido'] : '')];
    }
}
