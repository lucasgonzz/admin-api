<?php

namespace Tests\Feature\Cuestionario;

use App\Models\FollowupTemplate;
use App\Models\LeadMessage;
use Illuminate\Support\Facades\Artisan;

/**
 * La confirmación por WhatsApp de la videollamada reservada desde el cuestionario (misión formulario-calificacion-leads, criterio CA12
 * del PLAN; decisión D9).
 *
 * Al reservar, el lead recibe por WhatsApp la plantilla `cc_videollamada_lucas_web` (UTILITY, `es_AR`) con tres variables: `{{1}}` el
 * primer nombre, `{{2}}` el turno en texto y `{{3}}` «Entrás desde este link: <meet>» si quedó agendada con calendario, o «Lucas te
 * escribe por acá para confirmarte el horario.» si quedó a coordinar. El envío sale DESPUÉS de responder y sólo si la plantilla está
 * aprobada en Meta (el mismo gate que la confirmación de la demo de la landing): si no lo está, no sale nada y queda un evento en el hilo
 * que lo dice, para que Lucas sepa que el lead no recibió el mensaje. El aviso a Lucas ya lo da la tarea de la reunión.
 *
 * El comando `cuestionario:crear-plantilla` crea la plantilla en Meta; sin `--crear` sólo simula (no llama a Meta ni escribe filas).
 *
 * Hoy están EN ROJO: las rutas y el comando no existen.
 */
class ConfirmacionDeLaReunionWebTest extends BaseDelCuestionario
{
    /** Nombre de la plantilla de la confirmación (PLAN §2). */
    private const PLANTILLA = 'cc_videollamada_lucas_web';

    /** Cuerpo de la plantilla, como se crea en Meta. */
    private const CUERPO = "Hola {{1}}, quedó agendada tu videollamada con Lucas de ComercioCity para el {{2}}. {{3}}\n\nSi necesitás cambiar el horario, respondé este mensaje.";

    /**
     * Registra la plantilla en la tabla, aprobada por Meta o todavía en revisión.
     *
     * @param bool $aprobada
     *
     * @return FollowupTemplate
     */
    private function registrar_la_plantilla(bool $aprobada): FollowupTemplate
    {
        return FollowupTemplate::create([
            'template_name' => self::PLANTILLA,
            'estado'        => 'videollamada_lucas',
            'dia_numero'    => 0,
            'body_template' => self::CUERPO,
            'language_code' => 'es_AR',
            'activa'        => $aprobada,
            'meta_status'   => $aprobada ? 'APPROVED' : 'PENDING',
            'meta_category' => 'UTILITY',
        ]);
    }

    /**
     * Cómo queda el texto de la plantilla con sus tres variables.
     *
     * @param array<int, string> $variables
     *
     * @return string
     */
    private function texto_con(array $variables): string
    {
        $texto = self::CUERPO;
        foreach ($variables as $i => $valor) {
            $texto = str_replace('{{' . ($i + 1) . '}}', $valor, $texto);
        }

        return $texto;
    }

    /**
     * CA12. Con la plantilla aprobada y el turno agendado con calendario, sale UNA plantilla al teléfono del lead con el primer nombre, el
     * texto del turno y «Entrás desde este link: <meet>», y el mensaje queda en el hilo (de sistema, con el id de WhatsApp).
     *
     * @return void
     */
    public function test_plantilla_aprobada_agendada(): void
    {
        $plantilla = $this->registrar_la_plantilla(true);
        $this->crear_a_lucas_para_la_reunion(true);
        $enviado = $this->enviar_y_obtener('calificado');
        $inicio  = $this->primer_horario_libre($enviado['uuid']);

        $reserva = $this->reservar_turno($enviado['uuid'], ['inicio' => $inicio]);
        $reserva->assertStatus(201);
        $this->assertSame('agendada', $reserva->json('estado'));

        $this->assertCount(1, $this->whatsapp->plantillas, 'Sale una sola plantilla de WhatsApp.');
        $envio = $this->whatsapp->plantillas[0];
        $this->assertSame($enviado['telefono'], $envio['to']);
        $this->assertSame(self::PLANTILLA, $envio['template']);
        $this->assertSame('es_AR', $envio['language']);
        $this->assertSame(
            ['Raúl', (string) $reserva->json('turno.texto'), 'Entrás desde este link: ' . self::$MEET_DE_PRUEBA],
            $envio['variables'],
            'Primer nombre, turno y link de Meet.'
        );

        $mensaje = LeadMessage::query()->where('lead_id', $enviado['lead']->id)->where('followup_template_id', $plantilla->id)->first();
        $this->assertNotNull($mensaje, 'El mensaje queda en el hilo del lead.');
        $this->assertSame('sistema', $mensaje->sender);
        $this->assertSame('wamid.cuestionario.1', $mensaje->whatsapp_message_id);
        $this->assertSame($this->texto_con($envio['variables']), $mensaje->content);
        $this->assertFalse(LeadMessage::query()->where('lead_id', $enviado['lead']->id)->where('content', 'like', 'No salió el WhatsApp%')->exists());
    }

    /**
     * CA12. Con la plantilla aprobada y el turno a coordinar (sin calendario), la tercera variable es «Lucas te escribe por acá para
     * confirmarte el horario.» y no hay link.
     *
     * @return void
     */
    public function test_plantilla_aprobada_a_coordinar(): void
    {
        $this->registrar_la_plantilla(true);
        $this->crear_a_lucas_para_la_reunion(false);
        $enviado = $this->enviar_y_obtener('calificado');

        $reserva = $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'tarde']);
        $reserva->assertStatus(201);
        $this->assertSame('a_coordinar', $reserva->json('estado'));

        $this->assertCount(1, $this->whatsapp->plantillas, 'Sale una sola plantilla de WhatsApp.');
        $envio = $this->whatsapp->plantillas[0];
        $this->assertSame($enviado['telefono'], $envio['to']);
        $this->assertSame(self::PLANTILLA, $envio['template']);
        $this->assertSame(
            ['Raúl', (string) $reserva->json('turno.texto'), 'Lucas te escribe por acá para confirmarte el horario.'],
            $envio['variables']
        );
        $this->assertStringNotContainsString('meet.google.com', implode(' ', $envio['variables']), 'Sin calendario no hay link.');
    }

    /**
     * CA12. Con la plantilla todavía sin aprobar (en revisión en Meta), NO sale ningún WhatsApp y queda UN evento en el hilo que dice «No
     * salió el WhatsApp de confirmación…» con el motivo; la reserva igual se hizo (la pantalla y el Meet no dependen de Meta).
     *
     * @return void
     */
    public function test_sin_aprobar_deja_evento(): void
    {
        $this->registrar_la_plantilla(false);
        $this->crear_a_lucas_para_la_reunion(false);
        $enviado = $this->enviar_y_obtener('calificado');

        $this->reservar_turno($enviado['uuid'], ['dia' => '2026-12-03', 'franja' => 'tarde'])->assertStatus(201);

        $this->assertSame([], $this->whatsapp->plantillas, 'Sin plantilla aprobada no se manda ninguna.');
        $this->assertSame([], $this->whatsapp->textos);

        $eventos = LeadMessage::query()->where('lead_id', $enviado['lead']->id)->where('content', 'like', 'No salió el WhatsApp de confirmación%')->get();
        $this->assertCount(1, $eventos, 'Queda un evento que dice por qué no salió.');
        $this->assertSame('sistema', $eventos[0]->sender);
        $this->assertStringContainsString(self::PLANTILLA, (string) $eventos[0]->content, 'Nombra la plantilla.');
        $this->assertStringContainsString('aprobad', (string) $eventos[0]->content, 'Dice que falta la aprobación.');
    }

    /**
     * CA12. `cuestionario:crear-plantilla` sin `--crear` es una simulación: termina bien, no hace ningún pedido a Meta y no escribe
     * ninguna fila en `followup_templates`.
     *
     * @return void
     */
    public function test_comando_simula_sin_tocar_meta(): void
    {
        $this->assertArrayHasKey('cuestionario:crear-plantilla', Artisan::all(), 'Falta el comando cuestionario:crear-plantilla.');
        $antes = FollowupTemplate::query()->count();

        $salida = Artisan::call('cuestionario:crear-plantilla');

        $this->assertSame(0, $salida, 'La simulación termina bien.');
        $this->assertSame(0, $this->pedidos_a_meta(), 'No llama a Meta.');
        $this->assertSame($antes, FollowupTemplate::query()->count(), 'No escribe filas.');
        $this->assertSame(0, FollowupTemplate::query()->where('template_name', self::PLANTILLA)->count(), 'No registra la plantilla.');
        $this->assertStringContainsString(self::PLANTILLA, Artisan::output(), 'Muestra qué crearía.');
    }
}
