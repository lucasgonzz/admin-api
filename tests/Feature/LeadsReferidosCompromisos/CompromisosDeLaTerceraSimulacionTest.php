<?php

namespace Tests\Feature\LeadsReferidosCompromisos;

use App\Jobs\DetectarCompromisoEnMensajeJob;
use App\Models\Lead;
use App\Models\LeadCompromiso;
use App\Services\LeadCompromisoIaService;

/**
 * Misión simulacion-embudo-perfiles, ronda 7, puntos 1 a 3 (tercera simulación, con los textos reales del hilo).
 *
 *  1. Graciela (#2457 → #2467): «todavía no, lo hablo con mi marido el finde y te aviso», Martín ofrece escribirle el lunes y ella dice
 *     «dale escribime el lunes». El compromiso salió `escribir` (no `esperar`) y el lead siguió `contactado`: la pausa por aplazamiento
 *     también vale cuando el compromiso es `escribir`, si en sus últimos mensajes el lead aplazó la decisión.
 *  2. El mensaje del día pactado (#2493) inventó una demo («me habías dicho que podías hacer la demo… el lunes»). Si el compromiso no es
 *     `llamar` y no hay demo agendada, un borrador que habla de demo, acceso o llamada se reemplaza por el texto neutro del compromiso.
 *  3. Valeria (#2471): «bueno que me llame pero despues de las 5 que cierro» no pasaba el filtro previo a la IA.
 */
class CompromisosDeLaTerceraSimulacionTest extends BaseDeReferidosYCompromisos
{
    /** Teléfono de Graciela (formato de Kapso). */
    private const TELEFONO_DE_GRACIELA = '+5493511230199';

    /**
     * Motor y detección con IA prendidos; el envío automático, apagado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prender_el_motor(['deteccion' => true, 'envio_automatico' => false]);
    }

    /**
     * Graciela con el hilo real: la oferta de Martín con el precio y Juan (#2449), su aplazamiento (#2457), la propuesta de escribirle el
     * lunes (#2464) y su «dale escribime el lunes» (#2467), que llega por el webhook. La IA de compromisos devuelve `$respuesta`.
     *
     * @param array<string, mixed> $respuesta Lo que contesta la IA de compromisos.
     * @param bool                 $aplazo    Si el aplazamiento (#2457) está en el hilo.
     *
     * @return Lead
     */
    private function graciela(array $respuesta, bool $aplazo = true): Lead
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DE_GRACIELA, 'contact_name' => 'Graciela']);
        $this->saliente_a_las($lead, 'Y sobre lo de Jorge, te entiendo. El plan Intermedio son $42.700 por mes los primeros 3 meses. ¿Querés que Juan, del equipo, te muestre la plataforma con tu caso?', '2026-11-26 09:00:00');
        if ($aplazo) {
            $this->entrante_a_las($lead, 'mirá, me interesa mucho, eh, de verdad, pero todavía no, lo hablo con mi marido el finde y te aviso, porque las decisiones de plata las tomamos juntos, viste', '2026-11-26 09:05:00');
        } else {
            $this->entrante_a_las($lead, 'contame un poco más de cómo funciona la cuenta corriente', '2026-11-26 09:05:00');
        }
        $this->saliente_a_las($lead, 'Me parece perfecto, Graciela. ¿Te escribo el lunes para ver qué decidieron?', '2026-11-26 09:10:00');
        $this->fakear_la_ia_de_compromisos([$respuesta]);

        $this->postear_kapso(self::TELEFONO_DE_GRACIELA, 'dale escribime el lunes')->assertStatus(200);
        $jobs = $this->jobs_encolados(DetectarCompromisoEnMensajeJob::class);
        $this->assertCount(1, $jobs, 'Precondición: el webhook despachó la detección.');
        $this->correr_job($jobs->last());

        return $lead->fresh();
    }

    /**
     * 1. Compromiso `escribir` después de aplazar la decisión: el lead pasa a `en_pausa`.
     *
     * @return void
     */
    public function test_escribir_despues_de_aplazar_pasa_a_en_pausa(): void
    {
        $lead = $this->graciela(['hay_compromiso' => true, 'fecha' => '2026-11-30', 'accion' => 'escribir', 'cita' => 'dale escribime el lunes']);

        $this->assertCount(1, $this->compromisos_de($lead, 'vigente'), 'Precondición: el compromiso `escribir` se creó.');
        $this->assertSame('en_pausa', (string) $lead->status, 'Aplazó la decisión y quedó en que le escriben el lunes: en pausa, no «contactado».');
    }

    /**
     * 1. El control: el mismo «dale escribime el lunes» SIN un aplazamiento en el hilo no pausa al lead (quiere que le escriban, no aplazó).
     *
     * @return void
     */
    public function test_escribir_sin_aplazamiento_no_pausa(): void
    {
        $lead = $this->graciela(['hay_compromiso' => true, 'fecha' => '2026-11-30', 'accion' => 'escribir', 'cita' => 'dale escribime el lunes'], false);

        $this->assertCount(1, $this->compromisos_de($lead, 'vigente'));
        $this->assertSame('contactado', (string) $lead->status);
    }

    /**
     * Un compromiso de la hora pactada, con la IA devolviendo `$texto`, y el borrador que sale.
     *
     * @param string $accion `escribir` o `esperar`.
     * @param string $texto  Lo que devuelve la IA.
     *
     * @return array{ok: bool, texto: string|null, motivo: string|null}
     */
    private function redactar_con(string $accion, string $texto): array
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => '+54935111' . random_int(10000, 99999), 'contact_name' => 'Graciela']);
        $this->entrante_a_las($lead, 'todavía no, lo hablo con mi marido y te aviso', '2026-11-26 11:00:00');
        $fila = $this->crear_compromiso_por_el_panel($lead, ['vence_at' => '2026-11-30 10:00', 'accion' => $accion, 'resumen' => 'Ver qué decidieron con el marido.']);
        $this->fakear_la_ia_de_compromisos([$texto]);

        return app(LeadCompromisoIaService::class)->redactar($lead->fresh(), LeadCompromiso::query()->find((int) $fila->id));
    }

    /**
     * 2. El borrador de #2493 («me habías dicho que podías hacer la demo… te dejo el acceso listo») en un compromiso `escribir` sin demo
     * agendada: sale el texto neutro, sin demo ni acceso.
     *
     * @return void
     */
    public function test_un_borrador_que_inventa_una_demo_se_reemplaza_por_el_texto_neutro(): void
    {
        $resultado = $this->redactar_con('escribir', 'Hola Graciela! Te escribo como quedamos: me habías dicho que podías hacer la demo de ComercioCity el lunes. ¿Sigue en pie? Decime el horario que te queda cómodo y te dejo el acceso listo.');

        $this->assertTrue($resultado['ok'], 'El texto neutro es válido y sale.');
        $this->assertDoesNotMatchRegularExpression('/demo|acceso|llamada|horario/iu', (string) $resultado['texto'], 'No afirma acuerdos que no existen: ' . $resultado['texto']);
        $this->assertStringContainsString('Graciela', (string) $resultado['texto']);
    }

    /**
     * 2. Con `esperar` el texto neutro pregunta cómo le fue con lo que iba a hablar.
     *
     * @return void
     */
    public function test_con_esperar_el_texto_neutro_pregunta_como_le_fue(): void
    {
        $resultado = $this->redactar_con('esperar', 'Hola Graciela, quedamos en que me confirmabas la demo del lunes y te dejo el acceso.');

        $this->assertTrue($resultado['ok']);
        $this->assertStringContainsString('cómo te fue', mb_strtolower((string) $resultado['texto']));
        $this->assertDoesNotMatchRegularExpression('/demo|acceso/iu', (string) $resultado['texto']);
    }

    /**
     * 2. El control: un borrador que no habla de demos pasa tal cual.
     *
     * @return void
     */
    public function test_un_borrador_sin_demo_no_se_toca(): void
    {
        $resultado = $this->redactar_con('escribir', $this->texto_valido_de_martin());

        $this->assertTrue($resultado['ok']);
        $this->assertSame($this->texto_valido_de_martin(), $resultado['texto']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function frases_en_tercera_persona(): array
    {
        return [
            'que me llame'       => ['bueno que me llame pero despues de las 5 que cierro'],
            'que me llamen'      => ['que me llamen despues de las 5'],
            'que me contacte'    => ['que me contacte Juan cuando cierre'],
            'que me escriba'     => ['que me escriba por favor despues de las 7'],
            'llamenme'           => ['llámenme después de las 6'],
            'me pueden llamar'   => ['me pueden llamar a las 5?'],
            'me llaman'          => ['me llaman después de cerrar'],
            'que me contacten'   => ['que me contacten después de las 5'],
            'que me escriban'    => ['que me escriban cuando puedan'],
        ];
    }

    /**
     * 3. El filtro previo a la IA reconoce el pedido en tercera persona.
     *
     * @dataProvider frases_en_tercera_persona
     *
     * @param string $texto
     *
     * @return void
     */
    public function test_el_filtro_reconoce_la_tercera_persona(string $texto): void
    {
        $this->assertTrue(DetectarCompromisoEnMensajeJob::el_texto_sugiere_un_compromiso($texto), $texto);
    }

    /**
     * 3. Lo que no es un pedido sigue sin pasar el filtro.
     *
     * @return void
     */
    public function test_el_filtro_sigue_dejando_afuera_lo_que_no_es_un_pedido(): void
    {
        foreach (['dale, gracias', 'cuánto sale por mes?', 'que me cuentan de la tienda'] as $texto) {
            $this->assertFalse(DetectarCompromisoEnMensajeJob::el_texto_sugiere_un_compromiso($texto), $texto);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public function mensajes_que_no_son_un_aplazamiento(): array
    {
        return [
            'ahora no puedo'          => ['ahora no puedo, estoy manejando. escribime a la tarde'],
            'lo veo re bien'          => ['lo veo re bien, escribime mañana y arrancamos'],
            'ahora no tengo sistema'  => ['me interesa! ahora no tengo sistema, escribime mañana'],
            'ahora no estoy en local' => ['ahora no estoy en el local, escribime a las 5 y lo vemos'],
        ];
    }

    /**
     * Ronda 8. CONTROLES NEGATIVOS: pedir que le escriban a otra hora, con interés o sin poder atender ahora NO es aplazar la decisión: el
     * lead queda como estaba (en_pausa lo sacaría del tablero y cerraría sus tareas).
     *
     * @dataProvider mensajes_que_no_son_un_aplazamiento
     *
     * @param string $texto
     *
     * @return void
     */
    public function test_pedir_otra_hora_no_pausa(string $texto): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DE_GRACIELA, 'contact_name' => 'Ana']);
        $this->saliente_a_las($lead, 'El plan Intermedio son $42.700 por mes. ¿Querés que Juan, del equipo, te muestre la plataforma?', '2026-11-26 09:00:00');
        $this->fakear_la_ia_de_compromisos([['hay_compromiso' => true, 'fecha' => '2026-11-27', 'accion' => 'escribir', 'cita' => $texto]]);

        $this->postear_kapso(self::TELEFONO_DE_GRACIELA, $texto)->assertStatus(200);
        $jobs = $this->jobs_encolados(DetectarCompromisoEnMensajeJob::class);
        $this->assertCount(1, $jobs, 'Precondición: el webhook despachó la detección.');
        $this->correr_job($jobs->last());

        $lead = $lead->fresh();
        $this->assertCount(1, $this->compromisos_de($lead, 'vigente'), 'Precondición: el compromiso se creó.');
        $this->assertSame('contactado', (string) $lead->status, $texto);
    }

    /**
     * Ronda 8, punto 7 (compromiso #31 de la cuarta simulación): «lo hablo con mi marido el finde y te aviso» dicho un jueves vence el
     * lunes siguiente al fin de semana a media mañana, aunque la IA haya devuelto el martes: nunca antes del domingo.
     *
     * @return void
     */
    public function test_el_finde_vence_el_lunes_siguiente_a_media_manana(): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DE_GRACIELA, 'contact_name' => 'Graciela']);
        $this->saliente_a_las($lead, 'El plan Intermedio son $42.700 por mes. ¿Querés que Juan te muestre la plataforma?', '2026-11-26 09:00:00');
        $this->fakear_la_ia_de_compromisos([['hay_compromiso' => true, 'fecha' => '2026-12-01', 'accion' => 'esperar', 'cita' => 'lo hablo con mi marido el finde y te aviso']]);

        $this->postear_kapso(self::TELEFONO_DE_GRACIELA, 'todavía no, lo hablo con mi marido el finde y te aviso')->assertStatus(200);
        $jobs = $this->jobs_encolados(DetectarCompromisoEnMensajeJob::class);
        $this->assertCount(1, $jobs);
        $this->correr_job($jobs->last());

        $compromisos = $this->compromisos_de($lead->fresh(), 'vigente');
        $this->assertCount(1, $compromisos);
        $this->assertSame('2026-11-30 10:30:00', $this->fecha_ar($compromisos->first()->vence_at), 'El lunes 30/11 a media mañana, no el martes a las 18.');
    }

    /**
     * Ronda 8, punto 7. CONTROL NEGATIVO: sin «el finde», la fecha de la IA no se toca.
     *
     * @return void
     */
    public function test_sin_finde_la_fecha_de_la_ia_no_se_toca(): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DE_GRACIELA, 'contact_name' => 'Graciela']);
        $this->saliente_a_las($lead, 'El plan Intermedio son $42.700 por mes. ¿Querés que Juan te muestre la plataforma?', '2026-11-26 09:00:00');
        $this->fakear_la_ia_de_compromisos([['hay_compromiso' => true, 'fecha' => '2026-12-01', 'hora' => '18:00', 'accion' => 'esperar', 'cita' => 'el martes te aviso']]);

        $this->postear_kapso(self::TELEFONO_DE_GRACIELA, 'lo hablo con mi socio y el martes te aviso')->assertStatus(200);
        $this->correr_job($this->jobs_encolados(DetectarCompromisoEnMensajeJob::class)->last());

        $this->assertSame('2026-12-01 18:00:00', $this->fecha_ar($this->compromisos_de($lead->fresh(), 'vigente')->first()->vence_at));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}> hoy, texto del lead, acción de la IA, fecha de la IA, vencimiento esperado
     */
    public function tabla_del_finde(): array
    {
        return [
            'lunes, el miércoles'           => ['2026-11-30 12:00:00', 'escribime el miércoles', 'escribir', '2026-12-02', '2026-12-02 10:00:00', ''],
            'martes, el jueves'             => ['2026-12-01 12:00:00', 'escribime el jueves', 'escribir', '2026-12-03', '2026-12-03 10:00:00', ''],
            'lunes, mañana'                 => ['2026-11-30 12:00:00', 'escribime mañana', 'escribir', '2026-12-01', '2026-12-01 10:00:00', ''],
            'finde + miércoles'             => ['2026-11-30 12:00:00', 'el finde no puedo, escribime el miércoles', 'escribir', '2026-12-02', '2026-12-02 10:00:00', ''],
            'finde + mañana'                => ['2026-11-30 12:00:00', 'el finde lo charlo pero escribime mañana', 'escribir', '2026-12-01', '2026-12-01 10:00:00', ''],
            'finde en pasado'               => ['2026-11-30 12:00:00', 'el finde estuve afuera, escribime el jueves', 'escribir', '2026-12-03', '2026-12-03 10:00:00', ''],
            'sábado, el finde que viene'    => ['2026-11-28 12:00:00', 'el finde que viene lo hablo con mi marido y te aviso', 'esperar', '2026-12-01', '2026-12-07 10:30:00', ''],
        ];
    }

    /**
     * Ronda 9, punto 3. La tabla de la revisión: «el finde» sólo corrige un fin de semana FUTURO sin otro día ni momento nombrado; con otro
     * día, otro momento o en tiempo pasado se respeta la fecha de la IA; «el finde que viene» dicho un sábado es el lunes posterior a ESE
     * fin de semana (el siguiente).
     *
     * @dataProvider tabla_del_finde
     *
     * @param string $hoy
     * @param string $texto
     * @param string $accion
     * @param string $fecha_ia
     * @param string $esperado
     *
     * @return void
     */
    public function test_la_tabla_del_finde(string $hoy, string $texto, string $accion, string $fecha_ia, string $esperado): void
    {
        $this->ir_a($hoy);
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DE_GRACIELA, 'contact_name' => 'Graciela']);
        $this->saliente_a_las($lead, 'El plan Intermedio son $42.700 por mes. ¿Querés que Juan te muestre la plataforma?', \Carbon\Carbon::now()->subHours(3)->format('Y-m-d H:i:s'));
        $this->fakear_la_ia_de_compromisos([['hay_compromiso' => true, 'fecha' => $fecha_ia, 'accion' => $accion, 'cita' => $texto]]);

        $this->postear_kapso(self::TELEFONO_DE_GRACIELA, $texto)->assertStatus(200);
        $this->correr_job($this->jobs_encolados(DetectarCompromisoEnMensajeJob::class)->last());

        $compromiso = $this->compromisos_de($lead->fresh(), 'vigente')->first();
        $this->assertNotNull($compromiso, 'Se creó el compromiso.');
        $this->assertSame($esperado, $this->fecha_ar($compromiso->vence_at), $texto);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function aplazamientos_de_la_hora_con_esperar(): array
    {
        return [
            'atendiendo'         => ['me encanta! ahora estoy atendiendo, a la tarde te escribo yo', 'esperar'],
            'mañana a la mañana' => ['buenísimo, mañana a la mañana te escribo y arrancamos', 'esperar'],
            'por ahora no puedo' => ['por ahora no puedo hablar, escribime el lunes', 'escribir'],
        ];
    }

    /**
     * Ronda 9, punto 4. CONTROLES NEGATIVOS: `esperar` pasa por la MISMA regla de aplazamiento de la decisión que `escribir`; el aplazamiento
     * de la HORA («estoy atendiendo», «mañana a la mañana te escribo», «por ahora no puedo hablar») no pausa.
     *
     * @dataProvider aplazamientos_de_la_hora_con_esperar
     *
     * @param string $texto
     * @param string $accion
     *
     * @return void
     */
    public function test_aplazar_la_hora_no_pausa_tampoco_con_esperar(string $texto, string $accion): void
    {
        $this->ir_a('2026-11-26 12:00:00');
        $lead = $this->lead_de_ro(['phone' => self::TELEFONO_DE_GRACIELA, 'contact_name' => 'Ana']);
        $this->saliente_a_las($lead, 'El plan Intermedio son $42.700 por mes. ¿Querés que Juan, del equipo, te muestre la plataforma?', '2026-11-26 09:00:00');
        $this->fakear_la_ia_de_compromisos([['hay_compromiso' => true, 'fecha' => '2026-11-27', 'accion' => $accion, 'cita' => $texto]]);

        $this->postear_kapso(self::TELEFONO_DE_GRACIELA, $texto)->assertStatus(200);
        $this->correr_job($this->jobs_encolados(DetectarCompromisoEnMensajeJob::class)->last());

        $this->assertCount(1, $this->compromisos_de($lead->fresh(), 'vigente'), 'Precondición: el compromiso se creó.');
        $this->assertSame('contactado', (string) $lead->fresh()->status, $texto);
    }
}
