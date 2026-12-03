<?php

namespace Tests\Feature\PruebaYReunion;

use App\Models\AdminSetting;
use App\Models\LeadScheduledMessage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * El quinto mensaje del modo «prueba y reunión»: la página de ComercioCity a los 30 minutos (misión
 * embudo-prueba-y-reunion-lucas, criterios CA3 y CA4 del PLAN; §2.1).
 *
 * Lo pedido por Lucas: «en caso de que el lead no conteste esos 4 mensajes en los próximos 30 minutos, que le mande el 5.º
 * mostrándole la landing». El quinto es un paso programado del embudo (`nuevo_30m`) que sale a los 30 minutos de la cuarta burbuja,
 * dentro de la franja 09–21, y que se cancela si el lead escribe o si ya recibió la página por otro camino.
 *
 * Se despacha con el comando real de cada minuto (`leads:send-scheduled-messages`) y el espía de WhatsApp.
 *
 * Hoy están EN ROJO: el paso `nuevo_30m` no existe.
 */
class LandingALosTreintaMinutosTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDePruebaYReunion;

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

    /**
     * CA3. El quinto, despachado un minuto pasada su hora y sin respuesta del lead, sale con el texto de la página exacto, y la fila
     * queda enviada.
     *
     * @return void
     */
    public function test_sale_a_los_30_sin_respuesta(): void
    {
        list($lead) = $this->llegar_y_recibir_la_bienvenida();
        $paso = $this->unico_paso($lead, 'nuevo_30m');

        $espia = $this->espiar_envios();
        $this->despachar_cuando_vence($paso);

        $this->assertSame(
            [$this->textos_pyr()[5]],
            array_column($espia->textos, 'body'),
            'A los 30 minutos y sin respuesta sale el quinto mensaje, el de la página.'
        );
        $this->assertSame(LeadScheduledMessage::STATUS_ENVIADO, (string) $paso->fresh()->status);
    }

    /**
     * CA3. Si el lead escribe después de los cuatro mensajes, el paso de los 30 minutos no sale: queda cancelado.
     *
     * @return void
     */
    public function test_se_cancela_si_el_lead_escribe(): void
    {
        list($lead, $telefono) = $this->llegar_y_recibir_la_bienvenida();
        $paso = $this->unico_paso($lead, 'nuevo_30m');

        $this->avanzar(300);
        $this->postear_kapso($telefono, 'Soy una ferretería de Rosario')->assertStatus(200);

        $espia = $this->espiar_envios();
        $this->despachar_cuando_vence($paso);

        $this->assertSame(LeadScheduledMessage::STATUS_CANCELADO, (string) $paso->fresh()->status, 'Si el lead contestó, el quinto se cancela.');
        $this->assertNotContains($this->textos_pyr()[5], array_column($espia->textos, 'body'), 'Y no sale.');
    }

    /**
     * CA3. Si después del ancla ya salió un mensaje del sistema con `comerciocity.com` (la página ya se la dimos), el paso se cancela con
     * el motivo `ya_tiene_la_pagina`: no hace falta mandarla dos veces.
     *
     * @return void
     */
    public function test_se_cancela_si_ya_tiene_la_pagina(): void
    {
        list($lead) = $this->llegar_y_recibir_la_bienvenida();
        $paso = $this->unico_paso($lead, 'nuevo_30m');

        $this->avanzar(600);
        $this->mensaje_de_sistema($lead, 'Mirá nuestra página, comerciocity.com, ahí están los casos de éxito.', null, 'enviado');

        $espia = $this->espiar_envios();
        $this->despachar_cuando_vence($paso);

        $paso = $paso->fresh();
        $this->assertSame(LeadScheduledMessage::STATUS_CANCELADO, (string) $paso->status);
        $this->assertSame('ya_tiene_la_pagina', (string) $paso->canceled_reason, 'El motivo de la cancelación es que ya tiene la página.');
        $this->assertSame([], array_column($espia->textos, 'body'), 'No sale nada.');
    }

    /**
     * CA3. Un lead que escribe a las 20:50: los cuatro salen en el momento y el quinto, que caería a las 21:20 (fuera de la franja
     * 09–21), se corre a las 09:00 del día siguiente.
     *
     * @return void
     */
    public function test_fuera_de_franja_se_corre_a_las_9(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 20:50:00', 'America/Argentina/Buenos_Aires'));

        list($lead) = $this->llegar_y_recibir_la_bienvenida();
        $this->assertCount(4, $this->mensajes_de_sistema($lead), 'Los cuatro salen en el momento, a las 20:50.');

        $paso = $this->unico_paso($lead, 'nuevo_30m');
        $cuando = Carbon::instance($paso->scheduled_send_at)->setTimezone('America/Argentina/Buenos_Aires');
        $this->assertSame('2026-12-02', $cuando->format('Y-m-d'), 'El quinto se corre al día siguiente.');
        $this->assertSame(9, (int) $cuando->format('G'), 'Y a las 09:00 (la franja de los seguimientos).');
    }

    /**
     * CA4. La clave `lead_embudo_paso_pyr_nuevo_30m` pisa el texto del quinto; vacía, rige el default.
     *
     * @return void
     */
    public function test_texto_del_30m_se_pisa(): void
    {
        AdminSetting::set('lead_embudo_paso_pyr_nuevo_30m', 'Mirá comerciocity.com y contame qué te parece.');

        list($lead) = $this->llegar_y_recibir_la_bienvenida();
        $this->assertSame('Mirá comerciocity.com y contame qué te parece.', (string) $this->unico_paso($lead, 'nuevo_30m')->content, 'La clave pisa el texto.');

        AdminSetting::set('lead_embudo_paso_pyr_nuevo_30m', '');
        list($otro) = $this->llegar_y_recibir_la_bienvenida();
        $this->assertSame($this->textos_pyr()[5], (string) $this->unico_paso($otro, 'nuevo_30m')->content, 'Vacía, vuelve al default.');
    }
}
