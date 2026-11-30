<?php

namespace Tests\Feature\SimulacionEmbudo;

use App\Models\AdminTask;
use App\Models\Lead;
use App\Services\LeadTareaVendedorService;

/**
 * Misión simulacion-embudo-perfiles, ronda 5, puntos 5 y 6 (segunda simulación): las frases fijas no se duplican y Martín no promete
 * lo que nadie va a cumplir.
 *
 *  5a. La frase de la persona salía dos veces (Omar #2380): la guarda comparaba con mayúsculas. Se compara sin mayúsculas, tildes ni
 *      puntuación.
 *  5b. El aviso de Juan salía duplicado o con «coordiná el horario con Juan» (#2346, #2347, #2321): si el texto ya promete que Juan se
 *      comunica, esa oración se REEMPLAZA por la frase fija (no se suma otra); y se sacan las oraciones que le pasan la coordinación al
 *      lead («cuando te escriba, contale que…», «arreglen el horario entre los dos»).
 *  6.  Omar #2350: «te lo va a ver Juan con vos cuando te llame» a un lead que no pasó a Juan ni tiene tarea abierta. La promesa se
 *      reemplaza por la pregunta de confirmación.
 */
class FraseDeJuanSinDuplicadosTest extends BaseDeLaSimulacionEmbudo
{
    /** El aviso fijo del sí. */
    private const AVISO_NUEVO = 'Juan, del equipo, se va a comunicar con vos para prepararte la demo de la plataforma.';

    /** La pregunta que reemplaza a la promesa sin respaldo. */
    private const CONFIRMACION = '¿Querés que Juan se comunique con vos para prepararte la demo?';

    /** La frase fija del pedido de persona. */
    private const FRASE_PERSONA = 'Ahora le pido a una persona del equipo que revise el chat.';

    /**
     * La charla prendida y el espía de WhatsApp.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_la_charla();
    }

    /**
     * Martín ofrece la demo y el lead contesta `$respuesta`.
     *
     * @param string $estado    Estado del lead.
     * @param string $respuesta Lo que contesta el lead.
     *
     * @return Lead
     */
    private function lead_con_oferta(string $estado, string $respuesta): Lead
    {
        $lead = $this->lead_en_charla($estado, 2);
        $this->avanzar(60);
        $this->mensaje_de_sistema($lead, '¿Te gustaría ver la plataforma en una demo con Juan?');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, $respuesta);

        return $lead->fresh();
    }

    /**
     * Cuántas veces aparece `$aguja` en `$texto`, sin distinguir mayúsculas.
     *
     * @param string $texto
     * @param string $aguja
     *
     * @return int
     */
    private function veces(string $texto, string $aguja): int
    {
        return substr_count(mb_strtolower($texto), mb_strtolower($aguja));
    }

    /**
     * 5a (Omar #2380). El modelo ya escribió la frase de la persona (en minúscula, a mitad de mensaje): no se le suma otra al final.
     *
     * @return void
     */
    public function test_la_frase_de_la_persona_no_se_duplica_aunque_este_en_minuscula(): void
    {
        foreach ([
            'Dale, Omar, ahora le pido a una persona del equipo que revise el chat.',
            'Dale, Omar. Ahora le pido a una persona del equipo que revise el chat',
            'Dale, Omar, AHORA LE PIDO A UNA PERSONA DEL EQUIPO QUE REVISE EL CHAT!',
        ] as $texto) {
            $lead = $this->lead_en_charla('contactado', 2);
            $this->avanzar(60);
            $this->mensaje_del_lead($lead, 'quiero hablar con una persona');

            $mensaje = $this->turno($lead->fresh(), $this->paquete_ia($texto, 'contactado'));

            $this->assertSame(1, $this->veces((string) $mensaje->content, 'le pido a una persona del equipo'), 'La frase sale una sola vez: ' . $mensaje->content);
            $this->assertTrue((bool) $lead->fresh()->requiere_intervencion_humana, 'Y el lead igual queda escalado.');
        }
    }

    /**
     * 5a. El control: sin la frase en el texto, se agrega una vez, al final.
     *
     * @return void
     */
    public function test_sin_la_frase_se_agrega_una_vez(): void
    {
        $lead = $this->lead_en_charla('contactado', 2);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'quiero hablar con una persona');

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Dale, contame qué necesitás.', 'contactado'));

        $this->assertSame(1, $this->veces((string) $mensaje->content, 'le pido a una persona del equipo'));
        $this->assertStringEndsWith(self::FRASE_PERSONA, trim((string) $mensaje->content));
    }

    /**
     * 5b (Diego #2346). El modelo prometió que Juan se comunica y le pasó la coordinación al lead: sale UNA vez la frase fija y sin la
     * coordinación entre los dos.
     *
     * @return void
     */
    public function test_el_aviso_de_juan_reemplaza_la_promesa_y_saca_la_coordinacion_al_lead(): void
    {
        $lead = $this->lead_con_oferta('contactado', 'Dale, sí, quiero verla a la tarde');

        $mensaje = $this->turno($lead, $this->paquete_ia(
            'Genial, anotado. Juan se va a comunicar con vos por WhatsApp. Cuando te escriba, contale que a la tarde estás: así arreglan el horario entre los dos.',
            'acepto_probar',
            'conversacional',
            [],
            ['cita_del_si' => 'Dale, sí, quiero verla a la tarde']
        ));

        $texto = (string) $mensaje->content;
        $this->assertSame('acepto_probar', (string) $lead->fresh()->status, 'Precondición: pasó a Juan.');
        $this->assertSame(1, $this->veces($texto, 'prepararte la demo'), 'El aviso fijo sale una vez: ' . $texto);
        $this->assertSame(1, $this->veces($texto, 'juan'), 'Juan se nombra una sola vez: ' . $texto);
        $this->assertStringNotContainsString('contale', mb_strtolower($texto));
        $this->assertStringNotContainsString('arreglan el horario', mb_strtolower($texto));
        $this->assertStringContainsString('Genial, anotado.', $texto, 'Lo demás del texto queda.');
    }

    /**
     * 5b (Valeria #2347, Seba #2321). «Juan te llama para coordinar el horario» y «coordiná el horario con Juan» tampoco quedan: el
     * aviso fijo reemplaza a la primera y la segunda se va.
     *
     * @return void
     */
    public function test_la_coordinacion_con_juan_se_reemplaza_por_el_aviso_fijo(): void
    {
        foreach ([
            'Perfecto, queda anotado. Juan te llama para coordinar el horario y mostrarte la plataforma.',
            'Perfecto, queda anotado. Coordiná el horario con Juan cuando te escriba.',
        ] as $texto) {
            $lead = $this->lead_con_oferta('contactado', 'Sí, quiero probarlo');

            $mensaje = $this->turno($lead, $this->paquete_ia($texto, 'acepto_probar', 'conversacional', [], ['cita_del_si' => 'Sí, quiero probarlo']));

            $contenido = (string) $mensaje->content;
            $this->assertSame(1, $this->veces($contenido, 'prepararte la demo'), 'Sale el aviso fijo, una vez: ' . $contenido);
            $this->assertSame(1, $this->veces($contenido, 'juan'), 'Una sola mención a Juan: ' . $contenido);
            $this->assertStringNotContainsString('coordin', mb_strtolower($contenido));
            $this->assertStringContainsString('queda anotado', mb_strtolower($contenido));
        }
    }

    /**
     * 5b. El control: si el texto ya trae el aviso fijo, no se le suma otro.
     *
     * @return void
     */
    public function test_si_el_texto_ya_trae_el_aviso_fijo_no_se_repite(): void
    {
        $lead = $this->lead_con_oferta('contactado', 'Sí, quiero probarlo');

        $mensaje = $this->turno($lead, $this->paquete_ia('Genial. ' . self::AVISO_NUEVO, 'acepto_probar', 'conversacional', [], ['cita_del_si' => 'Sí, quiero probarlo']));

        $this->assertSame(1, $this->veces((string) $mensaje->content, 'prepararte la demo'));
    }

    /**
     * 6 (Omar #2350). A un lead que no pasó a Juan y no tiene tarea de Juan abierta no se le promete que Juan lo llama: la promesa se
     * reemplaza por la pregunta de confirmación.
     *
     * @return void
     */
    public function test_la_promesa_de_contacto_de_juan_sin_respaldo_se_cambia_por_la_pregunta(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y lo del precio?');

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia(
            'Eso lo vemos enseguida. Lo que preguntaste del precio ya te lo va a ver Juan con vos cuando te llame.',
            'contactado'
        ));

        $texto = (string) $mensaje->content;
        $this->assertStringNotContainsString('cuando te llame', $texto, 'No promete la llamada: ' . $texto);
        $this->assertStringContainsString(self::CONFIRMACION, $texto, 'Pregunta en vez de prometer.');
        $this->assertSame('contactado', (string) $lead->fresh()->status, 'Y el lead no pasa a Juan por eso.');
    }

    /**
     * 6. Lo mismo con el lead escalado a una persona (el caso real de Omar): la escalada no es una tarea de Juan.
     *
     * @return void
     */
    public function test_un_lead_escalado_sin_tarea_de_juan_tampoco_recibe_la_promesa(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        $lead->requiere_intervencion_humana = true;
        $lead->intervencion_motivo          = 'anuncios de Facebook';
        $lead->save();
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'y lo del precio?');

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Lo del precio te lo va a ver Juan con vos cuando te llame.', 'contactado'));

        /* Ronda 9/10: a un lead escalado no se le nombra a Juan: ni la promesa ni la pregunta de confirmación; queda la frase de la persona. */
        $this->assertStringNotContainsString('cuando te llame', (string) $mensaje->content);
        $this->assertStringNotContainsString('Juan', (string) $mensaje->content);
        $this->assertStringContainsString('una persona del equipo', (string) $mensaje->content);
    }

    /**
     * 6. El respaldo existe: con una tarea de Juan abierta, la promesa se respeta.
     *
     * @return void
     */
    public function test_con_una_tarea_de_juan_abierta_la_promesa_se_respeta(): void
    {
        $lead = $this->lead_en_charla('contactado', 3);
        LeadTareaVendedorService::crear($lead->fresh(), 'acepto_probar');
        $this->assertSame(1, AdminTask::query()->where('lead_id', (int) $lead->id)->where('is_done', false)->count(), 'Precondición: hay una tarea de Juan abierta.');
        $this->avanzar(60);
        $this->mensaje_del_lead($lead, 'ok, y cuándo me llaman?');

        $mensaje = $this->turno($lead->fresh(), $this->paquete_ia('Hoy te llama Juan para coordinar la demo.', 'contactado'));

        $this->assertStringContainsString('Hoy te llama Juan para coordinar la demo.', (string) $mensaje->content, 'Juan ya tiene la tarea: la promesa es verdadera.');
        $this->assertStringNotContainsString('¿Querés que Juan', (string) $mensaje->content);
    }
}
