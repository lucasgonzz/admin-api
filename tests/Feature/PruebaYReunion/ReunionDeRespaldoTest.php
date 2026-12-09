<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminSetting;
use App\Models\AdminTask;
use App\Services\AdminTaskAssignmentResolver;
use App\Services\LeadFlujoEntradaService;
use App\Services\ReunionConLucasService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La reunión con Lucas de respaldo: cuando no hay calendario utilizable (misión embudo-prueba-y-reunion-lucas, criterios CA10 y CA11 del
 * PLAN; §2.3).
 *
 * El respaldo se activa SÓLO si el calendario de Lucas no está disponible (sin conexión, desactivada o sin calendario elegido), si Google
 * falla o si el lead pide un horario que no se ofreció. En ese caso no se inventan horarios: Martín pide día y franja, queda una tarea
 * «Coordinar reunión» para el admin de la reunión con lo que pidió, y el mensaje termina con «Lucas te escribe para confirmarte el
 * horario.» sin decir nunca que quedó agendado.
 *
 * Hoy están EN ROJO: el servicio de la reunión no existe.
 */
class ReunionDeRespaldoTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /** Frase fija con la que termina el mensaje del respaldo. */
    private const FRASE_FIJA = 'Lucas te escribe para confirmarte el horario.';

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
     * CA10. Sin calendario conectado: el bloque no lista horarios y pide día y franja; un paquete con
     * `reunion_lucas: {dia: "jueves", franja: "tarde"}` crea UNA tarea `reunion_lucas` para el admin de la reunión con «Coordinar reunión»
     * en el título y «jueves» y «tarde» en el contenido, no hace ningún pedido a Google y el mensaje termina con la frase fija.
     *
     * @return void
     */
    public function test_sin_calendario_tarea_con_dia_y_franja(): void
    {
        $lucas = $this->crear_a_lucas_para_la_reunion(false);
        $this->fakear_google();
        $lead = $this->lead_con_la_bienvenida('link_enviado');

        $bloque = ReunionConLucasService::bloque_para_el_agente(true);
        $this->assertTextoContieneSinMayusculas('REUNIÓN CON LUCAS', $bloque, 'El bloque de la reunión está igual');
        $this->assertSame([], $this->horarios_del_bloque($bloque), 'Sin calendario no se listan horarios.');
        $this->assertTextoContieneSinMayusculas('franja', $bloque, 'En cambio pide día y franja');

        $mensaje = $this->aplicar_la_reunion($lead, $this->paquete_ia(
            'Dale, coordinamos para el jueves a la tarde.',
            'link_enviado',
            'conversacional',
            [],
            ['reunion_lucas' => ['dia' => 'jueves', 'franja' => 'tarde']]
        ));

        $tareas = AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->get();
        $this->assertCount(1, $tareas, 'Una sola tarea de la reunión.');
        $this->assertSame([(int) $lucas->id], $this->asignados_de($tareas[0]), 'La tarea es para el admin de la reunión.');
        $this->assertStringContainsString('Coordinar reunión', (string) $tareas[0]->title);
        $this->assertStringContainsString('jueves', (string) $tareas[0]->title . ' ' . (string) $tareas[0]->content, 'El día pedido queda en la tarea.');
        $this->assertStringContainsString('tarde', (string) $tareas[0]->title . ' ' . (string) $tareas[0]->content, 'La franja pedida queda en la tarea.');
        $this->assertSame([], $this->llamadas_a_google(), 'Sin calendario no sale ningún pedido a Google.');
        $this->assertStringEndsWith(self::FRASE_FIJA, trim((string) $mensaje->content), 'El mensaje termina con la frase fija del respaldo.');
    }

    /**
     * CA10. Con calendario conectado pero Google devolviendo 500 en el freeBusy: tampoco se ofrecen horarios (no se inventan), el bloque
     * pide día y franja y el turno cae al respaldo sin crear ningún evento.
     *
     * @return void
     */
    public function test_google_falla_no_ofrece_horarios(): void
    {
        $lucas = $this->crear_a_lucas_para_la_reunion(true);
        $this->fakear_google();
        $this->estado_del_freebusy = 500;
        $lead = $this->lead_con_la_bienvenida('link_enviado');

        $bloque = ReunionConLucasService::bloque_para_el_agente(true);
        $this->assertSame([], $this->horarios_del_bloque($bloque), 'Si Google falla no se ofrecen horarios inventados.');
        $this->assertTextoContieneSinMayusculas('franja', $bloque, 'Pasa al respaldo: pide día y franja');

        $mensaje = $this->aplicar_la_reunion($lead, $this->paquete_ia(
            'Dale, coordinamos para el viernes a la mañana.',
            'link_enviado',
            'conversacional',
            [],
            ['reunion_lucas' => ['dia' => 'viernes', 'franja' => 'mañana']]
        ));

        $this->assertCount(0, $this->eventos_creados_en_google(), 'No se crea ningún evento.');
        $tareas = AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->get();
        $this->assertCount(1, $tareas, 'Queda la tarea de coordinar.');
        $this->assertSame([(int) $lucas->id], $this->asignados_de($tareas[0]));
        $this->assertStringEndsWith(self::FRASE_FIJA, trim((string) $mensaje->content));
    }

    /**
     * CA11. Un `reunion_lucas.inicio` que no está entre los horarios libres (un sábado) va al respaldo: tarea «Coordinar reunión» con lo que
     * pidió, ningún evento, la frase fija, y se quita del mensaje cualquier «quedó agendado».
     *
     * @return void
     */
    public function test_horario_no_ofrecido_va_al_respaldo(): void
    {
        $lucas = $this->crear_a_lucas_para_la_reunion(true);
        $this->fakear_google();
        $lead = $this->lead_con_la_bienvenida('link_enviado');

        $mensaje = $this->aplicar_la_reunion($lead, $this->paquete_ia(
            'Quedó agendada la reunión para el sábado a las 10:00.',
            'link_enviado',
            'conversacional',
            [],
            ['reunion_lucas' => ['inicio' => '2026-12-05 10:00']]
        ));

        $this->assertCount(0, $this->eventos_creados_en_google(), 'Un horario que no se ofreció no crea evento.');

        $tareas = AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->get();
        $this->assertCount(1, $tareas, 'Pero sí queda la tarea de coordinar.');
        $this->assertSame([(int) $lucas->id], $this->asignados_de($tareas[0]));
        $this->assertStringContainsString('Coordinar reunión', (string) $tareas[0]->title);
        $this->assertStringContainsString('10:00', (string) $tareas[0]->title . ' ' . (string) $tareas[0]->content, 'Lo que pidió el lead queda en la tarea.');

        $contenido = trim((string) $mensaje->content);
        $this->assertStringEndsWith(self::FRASE_FIJA, $contenido, 'El mensaje termina con la frase fija.');
        $this->assertStringNotContainsStringIgnoringCase('quedó agendad', $contenido, 'No se le dice al lead que quedó agendado.');
    }

    /**
     * CA10 (quién recibe la tarea). `AdminTaskAssignmentResolver::for_reunion_task()` elige, en este orden: el admin de
     * `lead_reunion_admin_id`; si falta, el de `implementation_assigned_admin_id`; si falta, los setters.
     *
     * @return void
     */
    public function test_el_admin_de_la_reunion_sale_de_for_reunion_task(): void
    {
        $this->assertTrue(method_exists(AdminTaskAssignmentResolver::class, 'for_reunion_task'), 'Falta AdminTaskAssignmentResolver::for_reunion_task().');

        $this->limpiar_roles_de_admins();
        $setter = $this->crear_admin_con_roles('Setter', ['es_setter' => true]);
        $impl   = $this->crear_admin_con_roles('Implementador', []);
        $lucas  = $this->crear_admin_con_roles('Lucas', []);

        AdminSetting::set('implementation_assigned_admin_id', (string) $impl->id);
        AdminSetting::set('lead_reunion_admin_id', (string) $lucas->id);
        $this->assertSame([(int) $lucas->id], AdminTaskAssignmentResolver::for_reunion_task(), 'Primero el admin de la reunión.');

        AdminSetting::set('lead_reunion_admin_id', '');
        $this->assertSame([(int) $impl->id], AdminTaskAssignmentResolver::for_reunion_task(), 'Sin admin de la reunión, el de la implementación.');

        AdminSetting::set('implementation_assigned_admin_id', '');
        $this->assertSame([(int) $setter->id], AdminTaskAssignmentResolver::for_reunion_task(), 'Sin ninguno de los dos, los setters.');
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
