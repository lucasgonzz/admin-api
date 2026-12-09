<?php

namespace Tests\Feature\PruebaYReunion;

use App\Jobs\GenerateLeadAiSuggestionJob;
use App\Jobs\SendLeadPresentationMessageJob;
use App\Models\AdminSetting;
use App\Models\Lead;
use App\Models\LeadScheduledMessage;
use App\Services\LeadFlujoEntradaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * La bienvenida de cuatro mensajes del modo «prueba y reunión» (misión embudo-prueba-y-reunion-lucas, criterios CA1, CA2,
 * CA4 y CA5 del PLAN; §2.1).
 *
 * Lo pedido por Lucas (3/12/2026): cuando un lead escribe por primera vez pidiendo información, le salen cuatro mensajes
 * cortos de Martín (saludo, qué es ComercioCity, para quién, migración) y, si no contesta en 30 minutos, un quinto con la
 * página (ese lo cubre `LandingALosTreintaMinutosTest`).
 *
 * Todo corre por el webhook real de Kapso y los jobs que quedan en la cola falsa; nada sale de la máquina (el espía de
 * WhatsApp guarda lo que saldría). Reloj fijo: martes 1/12/2026 a las 11:00 de Argentina.
 *
 * Hoy están EN ROJO los de PyR prendido (el modo no existe: salen los dos mensajes de siempre); `test_apagado_queda_como_hoy`
 * es de no-regresión (CA5) y pasa ya.
 */
class BienvenidaDeCuatroMensajesTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

    /** Primer mensaje sin pregunta (el texto de un anuncio). */
    private const SIN_PREGUNTA = 'Hola, quiero info';

    /** Primer mensaje con pregunta. */
    private const CON_PREGUNTA = '¿Cuánto sale el sistema?';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_pyr(true);
        $this->sellar_el_flujo_un_dia_atras();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------
    // CA1 — sin pregunta
    // ------------------------------------------------------------------------------------------

    /**
     * CA1. Primer mensaje sin pregunta: salen 4 mensajes de `sender = sistema`, en orden, con los textos por defecto del PLAN y
     * los kinds `whatsapp_welcome`, `whatsapp_pyr_que_es`, `whatsapp_pyr_rubros`, `whatsapp_pyr_migracion`. El lead sigue en
     * `nuevo`; quedan programados `nuevo_30m` (a los 30 minutos, con `cancel_if_lead_replies`) y `nuevo_22h`; no existe `nuevo_3h`.
     *
     * @return void
     */
    public function test_primer_mensaje_sin_pregunta_salen_los_cuatro_en_orden(): void
    {
        list($lead) = $this->escribir_el_primer_mensaje(self::SIN_PREGUNTA);
        $this->assertSame(0, $this->mensajes_de_sistema($lead)->count(), 'Con el flujo prendido no sale el auto: la primera burbuja es el saludo de Martín.');

        $jobs = $this->jobs_encolados(SendLeadPresentationMessageJob::class);
        $this->assertCount(1, $jobs, 'Tiene que quedar un solo job de la llegada.');

        $espia = $this->espiar_whatsapp();
        $this->correr_job($jobs->first());
        $ancla = now();

        $textos = $this->textos_pyr();
        $this->assertSame([$textos[1], $textos[2], $textos[3], $textos[4]], $this->cuerpos_enviados($espia), 'Salen los cuatro textos, en orden, uno por burbuja.');

        $mensajes = $this->mensajes_de_sistema($lead);
        $this->assertCount(4, $mensajes, 'Exactamente cuatro mensajes de sistema.');
        $this->assertSame($this->kinds_pyr(), $mensajes->pluck('system_message_kind')->all());
        $this->assertSame([$textos[1], $textos[2], $textos[3], $textos[4]], $mensajes->pluck('content')->all());
        $this->assertSame('nuevo', (string) $lead->fresh()->status, 'Los cuatro mensajes no cambian el estado del lead.');

        $this->assertSame(['nuevo_22h', 'nuevo_30m'], $this->claves_pendientes($lead), 'Quedan nuevo_30m y nuevo_22h; no existe nuevo_3h.');

        $treinta = $this->unico_paso($lead, 'nuevo_30m');
        $this->assertTrue((bool) $treinta->cancel_if_lead_replies, 'Si el lead contesta, el paso de los 30 minutos se cancela solo.');
        $segundos = $ancla->diffInSeconds(\Carbon\Carbon::instance($treinta->scheduled_send_at));
        $this->assertGreaterThanOrEqual(1800, $segundos, 'El quinto sale a los 30 minutos (no antes).');
        $this->assertLessThanOrEqual(1860, $segundos, 'Y a los 30 minutos, no mucho después (el reloj está dentro de la franja).');
        $this->assertSame($textos[5], (string) $treinta->content, 'El texto del quinto es el de la página.');
    }

    /**
     * CA1. Si el job se reintenta no duplica: correrlo dos veces deja los cuatro mensajes una sola vez. Y si se cayó a mitad (salieron
     * dos), el reintento manda SÓLO los dos que faltan.
     *
     * @return void
     */
    public function test_reintento_no_duplica(): void
    {
        $textos = $this->textos_pyr();

        /* Dos corridas del mismo job. */
        list($lead) = $this->escribir_el_primer_mensaje(self::SIN_PREGUNTA);
        $job   = $this->jobs_encolados(SendLeadPresentationMessageJob::class)->first();
        $this->assertNotNull($job, 'No quedó encolado el job de la llegada.');
        $espia = $this->espiar_whatsapp();

        $this->correr_job($job);
        $this->correr_job($job);

        $this->assertSame([$textos[1], $textos[2], $textos[3], $textos[4]], $this->cuerpos_enviados($espia), 'La segunda corrida no tiene que mandar nada.');
        $this->assertCount(4, $this->mensajes_de_sistema($lead));
        $this->assertSame(['nuevo_22h', 'nuevo_30m'], $this->claves_pendientes($lead), 'Y los pasos programados tampoco se duplican.');

        /* El job se cayó a mitad: ya salieron la primera y la segunda; el reintento manda sólo la tercera y la cuarta. */
        list($otro) = $this->escribir_el_primer_mensaje(self::SIN_PREGUNTA);
        $this->mensaje_de_sistema($otro, $textos[1], $this->kinds_pyr()[0]);
        $this->mensaje_de_sistema($otro, $textos[2], $this->kinds_pyr()[1]);

        $jobs_de_otro = $this->jobs_encolados(SendLeadPresentationMessageJob::class);
        $this->assertCount(2, $jobs_de_otro, 'Un job por lead.');
        $espia_2 = $this->espiar_whatsapp();
        $this->correr_job($jobs_de_otro->last());

        $this->assertSame([$textos[3], $textos[4]], $this->cuerpos_enviados($espia_2), 'El reintento manda sólo lo que falta.');
        $this->assertCount(4, $this->mensajes_de_sistema($otro));
    }

    // ------------------------------------------------------------------------------------------
    // CA2 — con pregunta
    // ------------------------------------------------------------------------------------------

    /**
     * CA2. Primer mensaje con pregunta («¿Cuánto sale el sistema?»): salen los cuatro igual (hoy no sale ninguno). El webhook NO agenda
     * la IA en ese inbound; al salir el 4.º se agenda la sugerencia de IA; y `ia_contesta_el_primer_mensaje` da true recién con los
     * cuatro entregados.
     *
     * @return void
     */
    public function test_con_pregunta_salen_los_cuatro_y_despues_la_ia(): void
    {
        list($lead) = $this->escribir_el_primer_mensaje(self::CON_PREGUNTA);

        $this->assertCount(0, $this->jobs_encolados(GenerateLeadAiSuggestionJob::class), 'El primer inbound no agenda la IA: los cuatro mensajes todavía no salieron.');
        $this->assertFalse(LeadFlujoEntradaService::ia_contesta_el_primer_mensaje((int) $lead->id), 'Con los cuatro todavía debidos, la IA no contesta el primer mensaje.');

        $jobs = $this->jobs_encolados(SendLeadPresentationMessageJob::class);
        $this->assertCount(1, $jobs, 'Aunque el primer mensaje pregunte, queda la presentación (hoy no queda ninguna).');

        $espia = $this->espiar_whatsapp();
        $this->correr_job($jobs->first());

        $textos = $this->textos_pyr();
        $this->assertSame([$textos[1], $textos[2], $textos[3], $textos[4]], $this->cuerpos_enviados($espia), 'Salen los cuatro aunque haya una pregunta.');
        $this->assertCount(1, $this->jobs_encolados(GenerateLeadAiSuggestionJob::class), 'Al salir el cuarto se agenda la sugerencia de la IA (que va a contestar la pregunta).');
        $this->assertTrue(LeadFlujoEntradaService::ia_contesta_el_primer_mensaje((int) $lead->id), 'Con los cuatro entregados la IA sí contesta el primer mensaje.');
    }

    // ------------------------------------------------------------------------------------------
    // CA4 — los textos se pisan por admin_settings
    // ------------------------------------------------------------------------------------------

    /**
     * CA4. Las claves `lead_whatsapp_pyr_llegada_1..4` pisan los cuatro textos; un valor vacío vuelve al default.
     *
     * @return void
     */
    public function test_textos_se_pisan_por_admin_settings(): void
    {
        $propios = [
            1 => 'Buenas, soy Martín de ComercioCity.',
            2 => 'Es una plataforma de gestión, tienda y agentes de IA.',
            3 => 'Atendemos distribuidoras, ferreterías y supermercados.',
            4 => 'Te armamos todo a medida y migramos tus datos.',
        ];
        foreach ($propios as $n => $texto) {
            AdminSetting::set('lead_whatsapp_pyr_llegada_' . $n, $texto);
        }
        /* El cuarto vacío: rige el default. */
        AdminSetting::set('lead_whatsapp_pyr_llegada_4', '');

        list($lead) = $this->escribir_el_primer_mensaje(self::SIN_PREGUNTA);
        $espia = $this->espiar_whatsapp();
        $this->correr_job($this->jobs_encolados(SendLeadPresentationMessageJob::class)->first());

        $textos = $this->textos_pyr();
        $this->assertSame([$propios[1], $propios[2], $propios[3], $textos[4]], $this->cuerpos_enviados($espia), 'Los tres pisados salen con su texto y el vacío con el default.');
        $this->assertCount(4, $this->mensajes_de_sistema($lead));
    }

    // ------------------------------------------------------------------------------------------
    // CA5 — apagado, como hoy
    // ------------------------------------------------------------------------------------------

    /**
     * CA5 (no-regresión). Con PyR apagado sigue la llegada de hoy: dos mensajes (presentación y rubro, con la charla apagada), los
     * pasos `nuevo_3h` y `nuevo_22h` (ni rastro de `nuevo_30m`) y, si el primer mensaje pregunta, no sale ningún literal ni se encola la
     * presentación. Pasa ya.
     *
     * @return void
     */
    public function test_apagado_queda_como_hoy(): void
    {
        AdminSetting::set(self::$KEY_PYR, '0');
        AdminSetting::set(self::$KEY_CHARLA_PYR, '0');

        list($lead) = $this->escribir_el_primer_mensaje(self::SIN_PREGUNTA);
        $espia = $this->espiar_whatsapp();
        $this->correr_job($this->jobs_encolados(SendLeadPresentationMessageJob::class)->last());

        $this->assertSame([$this->texto_llegada_1(), $this->texto_llegada_2()], $this->cuerpos_enviados($espia), 'Apagado: salen los dos mensajes de hoy.');
        $this->assertSame(['nuevo_22h', 'nuevo_3h'], $this->claves_pendientes($lead), 'Apagado: nuevo_3h y nuevo_22h, sin nuevo_30m.');

        /* Con pregunta: no sale ningún literal (lo contesta la IA) y no se encola la presentación. */
        $cantidad_antes = $this->jobs_encolados(SendLeadPresentationMessageJob::class)->count();
        list($con_pregunta) = $this->escribir_el_primer_mensaje(self::CON_PREGUNTA);
        $this->assertSame(0, $this->mensajes_de_sistema($con_pregunta)->count(), 'Apagado: con pregunta no sale ningún mensaje literal.');
        $this->assertSame($cantidad_antes, $this->jobs_encolados(SendLeadPresentationMessageJob::class)->count(), 'Apagado: con pregunta no se encola la presentación.');
        $this->assertSame([], $this->pasos_de($con_pregunta)->pluck('paso_embudo')->all(), 'Apagado: con pregunta no hay pasos programados.');
    }
}
