<?php

namespace Tests\Feature\DiagnosticoEmbudoPropio;

use App\Jobs\ConfirmarReunionWebJob;
use App\Models\AdminSetting;
use App\Models\WhatsappWebEnvio;
use App\Services\Diagnostico\PrimerContactoService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Ronda 3 de U3 (misión diagnostico-embudo-propio): al editar la fecha de la reunión, la confirmación `programado` que todavía no salió tiene que
 * recalcular su `vence_at` con la regla del job (`min(programado_para + vigencia, inicio)`), porque la cola decide sólo por `vence_at`.
 *
 *  - Reunión adelantada a una hora entre `programado_para` y el `vence_at` viejo: `vence_at` pasa a ser el nuevo inicio (no sale con la reunión empezada).
 *  - Reunión postergada más allá del `vence_at` viejo: `vence_at` = `programado_para` + vigencia y sigue `programado` (no vence sin salir).
 *  - Reunión nueva anterior o igual a `programado_para`: `vencido`.
 */
class Ronda3DeU3Test extends BaseDelEmbudoPropio
{
    /** @var Carbon Momento (minuto exacto) en que sale la confirmación encolada. */
    private $programado_para;

    /**
     * Deja el calendario de Lucas como calendario de las reuniones y fija el momento de envío de la confirmación.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        AdminSetting::set('lead_reunion_admin_id', (string) $this->lucas->id);
        $this->conectar_calendario($this->lucas);

        $this->programado_para = Carbon::now(PrimerContactoService::ZONA)->addHours(8)->startOfMinute();
    }

    /**
     * Un diagnóstico con una reserva lejana (el `vence_at` viejo es el inicio viejo, cerca de `programado_para`) y su confirmación encolada `programado`.
     *
     * @return array{id: int, envio: WhatsappWebEnvio}
     */
    private function reserva_con_confirmacion_programada(): array
    {
        $enviado = $this->diagnostico('calificado', Carbon::now()->subDays(1));
        $id      = (int) $enviado['cuestionario']->id;

        DB::table('lead_cuestionarios')->where('id', $id)->update([
            'reunion_estado'       => 'agendada',
            'reunion_inicio'       => '2030-12-10 10:00:00',
            'reunion_texto'        => 'jueves 10/12 a las 10:00',
            'reunion_meet_url'     => 'https://meet.google.com/viejo-viejo-vie',
            'reunion_reservada_at' => Carbon::now()->toDateTimeString(),
        ]);

        (new ConfirmarReunionWebJob($id))->handle();

        $envio = WhatsappWebEnvio::query()->where('lead_cuestionario_id', $id)->where('origen', WhatsappWebEnvio::ORIGEN_CONFIRMACION_REUNION)->first();
        $this->assertNotNull($envio, 'Precondición: el job encoló la confirmación.');

        /* El vence_at viejo es el inicio viejo: a las 3 horas de programado_para. */
        $envio->estado          = WhatsappWebEnvio::ESTADO_PROGRAMADO;
        $envio->programado_para = $this->programado_para->copy();
        $envio->vence_at        = $this->programado_para->copy()->addHours(3);
        $envio->save();

        return ['id' => $id, 'envio' => $envio->fresh()];
    }

    /**
     * `PUT api/admin/cuestionarios/{id}/reunion` con el inicio dado en hora de Argentina.
     *
     * @param int    $id     Id del diagnóstico.
     * @param Carbon $inicio Nuevo inicio de la reunión.
     *
     * @return void
     */
    private function editar_inicio(int $id, Carbon $inicio): void
    {
        $this->putJson('/api/admin/cuestionarios/' . $id . '/reunion', [
            'inicio' => $inicio->copy()->setTimezone(PrimerContactoService::ZONA)->format('Y-m-d H:i'),
        ])->assertStatus(200);
    }

    /**
     * Adelantada a una hora entre programado_para y el vence_at viejo: vence_at = nuevo inicio, sigue programada.
     *
     * @return void
     */
    public function test_reunion_adelantada_vence_en_el_nuevo_inicio(): void
    {
        $reserva = $this->reserva_con_confirmacion_programada();
        $inicio  = $this->programado_para->copy()->addHour();

        $this->editar_inicio($reserva['id'], $inicio);

        $envio = $reserva['envio']->fresh();
        $this->assertSame(WhatsappWebEnvio::ESTADO_PROGRAMADO, $envio->estado);
        $this->assertSame($inicio->timestamp, $envio->vence_at->timestamp, 'No puede salir con la reunión ya empezada.');
    }

    /**
     * Postergada más allá del vence_at viejo: vence_at = programado_para + vigencia y sigue programada.
     *
     * @return void
     */
    public function test_reunion_postergada_vence_con_la_vigencia_del_job(): void
    {
        $reserva = $this->reserva_con_confirmacion_programada();

        $this->editar_inicio($reserva['id'], $this->programado_para->copy()->addDays(5));

        $envio = $reserva['envio']->fresh();
        $this->assertSame(WhatsappWebEnvio::ESTADO_PROGRAMADO, $envio->estado);
        $this->assertSame(
            $this->programado_para->copy()->addHours(PrimerContactoService::HORAS_DE_VIGENCIA)->timestamp,
            $envio->vence_at->timestamp,
            'No puede vencer con el vence_at del inicio viejo.'
        );
    }

    /**
     * Nueva reunión anterior o igual a programado_para: vencido.
     *
     * @return void
     */
    public function test_reunion_antes_o_igual_al_envio_queda_vencida(): void
    {
        foreach ([$this->programado_para->copy(), $this->programado_para->copy()->subHour()] as $inicio) {
            $reserva = $this->reserva_con_confirmacion_programada();

            $this->editar_inicio($reserva['id'], $inicio);

            $this->assertSame(WhatsappWebEnvio::ESTADO_VENCIDO, $reserva['envio']->fresh()->estado);
        }
    }
}
