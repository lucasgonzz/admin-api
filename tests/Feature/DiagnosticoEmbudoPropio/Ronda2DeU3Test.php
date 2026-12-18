<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Jobs\ConfirmarReunionWebJob;
use App\Models\AdminSetting;
use App\Models\LeadCuestionario;
use App\Models\WhatsappWebEnvio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ronda 2 de U3 (misión diagnostico-embudo-propio): al editar la fecha de la reunión del diagnóstico, la confirmación por WhatsApp Web que todavía
 * no salió (`programado`, p. ej. una reserva de noche que espera la apertura de las 08:30) no puede llevar la fecha ni el link viejos.
 *
 *  - Con fecha nueva: las burbujas se rearman con el mismo texto que arma el job, con la fecha y el link nuevos.
 *  - «Dejar sin fecha»: la confirmación se cancela y no sale.
 *  - Una confirmación ya `enviada` (o en curso) no se toca.
 */
class Ronda2DeU3Test extends BaseDelEmbudoPropio
{
    /**
     * Deja el calendario de Lucas como calendario de las reuniones (la edición lo consulta).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::set('lead_reunion_admin_id', (string) $this->lucas->id);
        $this->conectar_calendario($this->lucas);
    }

    /**
     * Un diagnóstico con la reserva vieja (jueves 10/12 10:00 y link viejo) y su confirmación encolada por el job real, con el estado pedido.
     *
     * @param string $estado Estado en el que queda el envío de la confirmación.
     *
     * @return array{id: int, envio: WhatsappWebEnvio}
     */
    private function reserva_con_confirmacion(string $estado): array
    {
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDays(1));
        $id      = (int) $enviado['cuestionario']->id;

        DB::table('lead_cuestionarios')->where('id', $id)->update([
            'reunion_estado'          => 'agendada',
            'reunion_inicio'          => '2030-12-10 10:00:00',
            'reunion_texto'           => 'jueves 10/12 a las 10:00',
            'reunion_meet_url'        => 'https://meet.google.com/viejo-viejo-vie',
            'reunion_reservada_at'    => Carbon::now()->toDateTimeString(),
        ]);

        (new ConfirmarReunionWebJob($id))->handle();

        $envio = WhatsappWebEnvio::query()->where('lead_cuestionario_id', $id)->where('origen', WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION)->first();
        $this->assertNotNull($envio, 'Precondición: el job encoló la confirmación.');
        $this->assertStringContainsString('jueves 10/12 a las 10:00', $envio->burbujas[0]);
        $this->assertStringContainsString('viejo-viejo-vie', $envio->burbujas[0]);

        $envio->estado          = $estado;
        $envio->programado_para = Carbon::now()->addHours(8);
        $envio->vence_at        = Carbon::now()->addHours(30);
        $envio->save();

        return ['id' => $id, 'envio' => $envio->fresh()];
    }

    /**
     * `PUT api/admin/cuestionarios/{id}/reunion`.
     *
     * @param int                  $id     Id del diagnóstico.
     * @param array<string, mixed> $cuerpo Cuerpo del pedido.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function editar_reunion(int $id, array $cuerpo)
    {
        return $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', $cuerpo);
    }

    /**
     * Confirmación programada + fecha nueva: las burbujas llevan la fecha y el link nuevos y no los viejos; sigue programada.
     *
     * @return void
     */
    public function test_confirmacion_programada_toma_la_fecha_y_el_link_nuevos(): void
    {
        $reserva = $this->reserva_con_confirmacion(WhatsappWebEnvio::ESTADO_PROGRAMADO);

        $this->editar_reunion($reserva['id'], ['inicio' => '2030-12-23 15:00', 'meet_url' => 'https://meet.google.com/nuevo-nuevo-nue'])->assertStatus(200);

        $envio = $reserva['envio']->fresh();
        $texto = implode("\n", $envio->burbujas);
        $this->assertSame(WhatsappWebEnvio::ESTADO_PROGRAMADO, $envio->estado);
        $this->assertStringContainsString('23/12', $texto);
        $this->assertStringContainsString('15:00', $texto);
        $this->assertStringContainsString('nuevo-nuevo-nue', $texto);
        $this->assertStringNotContainsString('jueves 10/12 a las 10:00', $texto, 'La fecha vieja no puede quedar en la confirmación.');
        $this->assertStringNotContainsString('viejo-viejo-vie', $texto, 'El link viejo no puede quedar en la confirmación.');
    }

    /**
     * Confirmación programada + «Dejar sin fecha»: se cancela y no sale.
     *
     * @return void
     */
    public function test_dejar_sin_fecha_cancela_la_confirmacion_programada(): void
    {
        $reserva = $this->reserva_con_confirmacion(WhatsappWebEnvio::ESTADO_PROGRAMADO);

        $this->editar_reunion($reserva['id'], ['inicio' => null])->assertStatus(200);

        $this->assertSame(WhatsappWebEnvio::ESTADO_CANCELADO, $reserva['envio']->fresh()->estado);
    }

    /**
     * Una confirmación ya enviada no se toca, ni con fecha nueva ni al dejar sin fecha.
     *
     * @return void
     */
    public function test_confirmacion_ya_enviada_no_se_toca(): void
    {
        $reserva = $this->reserva_con_confirmacion(WhatsappWebEnvio::ESTADO_ENVIADO);
        $antes   = $reserva['envio']->burbujas;

        $this->editar_reunion($reserva['id'], ['inicio' => '2030-12-23 15:00', 'meet_url' => 'https://meet.google.com/nuevo-nuevo-nue'])->assertStatus(200);
        $this->editar_reunion($reserva['id'], ['inicio' => null])->assertStatus(200);

        $envio = $reserva['envio']->fresh();
        $this->assertSame(WhatsappWebEnvio::ESTADO_ENVIADO, $envio->estado);
        $this->assertSame($antes, $envio->burbujas);
    }
}
