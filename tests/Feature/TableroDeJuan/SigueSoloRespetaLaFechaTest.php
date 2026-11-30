<?php

namespace Tests\Feature\TableroDeJuan;

use App\Models\Lead;
use Carbon\Carbon;

/**
 * Misión simulacion-embudo-perfiles, unidad U9 (criterios CA42 y CA43 del PLAN): «Registrar llamada» con resultado `sigue_solo` no
 * pisa la fecha que cargó Juan y no dice «en prueba» si el lead no tiene prueba.
 *
 * Los casos de la simulación del 28/11:
 *  - Diego: Juan registró «sigue solo, lo llamo el 2/12 a las 15:00» y la tarjeta quedó con el «día 5» fijo (el 24/11), ignorando
 *    su fecha.
 *  - Un lead que todavía no creó su prueba quedaba en la columna «En prueba por su cuenta».
 *
 * Contrato (PLAN §2, U9): con `proxima_llamada_at` la próxima acción es esa fecha («Llamada 2»); sin ella, el día 5 de la prueba. La
 * columna `en_prueba_sola` es sólo para quien tiene un cliente en prueba (`prueba` o `prueba_vencida`); sin prueba la tarjeta va a
 * «Volver a llamar» (`esperando_llamada`) con la etiqueta «Sigue solo: todavía no creó su prueba».
 *
 * Tests de aceptación EN ROJO: hoy la fecha de Juan se ignora y todo `sigue_solo` va a `en_prueba_sola`.
 */
class SigueSoloRespetaLaFechaTest extends BaseDelTableroDeJuan
{
    /**
     * Siembra el tablero y loguea a un admin común (Lucas).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->sembrar_el_tablero();
        $this->loguear_a($this->crear_admin_del_tablero('Lucas'));
    }

    /**
     * Registra una llamada con el payload que manda la SPA.
     *
     * @param Lead                 $lead
     * @param array<string, mixed> $payload
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function llamar(Lead $lead, array $payload)
    {
        return $this->postJson('/api/admin/lead/' . $lead->id . '/llamadas', $payload);
    }

    /**
     * CA42 (Diego). «Registrar llamada» `sigue_solo` con `proxima_llamada_at` 2/12 15:00 y la prueba creada: la tarjeta queda en
     * `en_prueba_sola` y su próxima acción es el 2/12 a las 15:00 («Llamada 2»), no el día 5 de la prueba.
     *
     * @return void
     */
    public function test_fecha_de_juan_se_respeta(): void
    {
        $cliente = $this->crear_cliente_del_tablero([
            'estado'        => 'prueba',
            'trial_days'    => 7,
            'trial_ends_at' => Carbon::parse('2026-11-27 10:00:00', self::$ZONA_DEL_TABLERO),
        ]);
        $lead    = $this->crear_lead_del_tablero('prueba_activa', ['promoted_client_id' => $cliente->id]);
        $tarjeta = $this->dar_de_alta_en($lead, 'interesados');

        $this->llamar($lead, [
            'atendio' => true, 'resultado' => 'sigue_solo', 'proxima_llamada_at' => '2026-12-02 15:00', 'notas' => 'Lo llamo el martes a la tarde.',
        ])->assertStatus(201);

        $this->assertSame('en_prueba_sola', $this->clave_de_la_columna($tarjeta));
        $this->assertSame('2026-12-02 15:00:00', $this->proxima_accion_de($tarjeta), 'La fecha que cargó Juan manda sobre el día 5 de la prueba.');
        $this->assertStringContainsString('Llamada 2', (string) $tarjeta->fresh()->next_action_note);
    }

    /**
     * CA43. `sigue_solo` de un lead SIN prueba: la tarjeta va a «Volver a llamar» (`esperando_llamada`) con la etiqueta «Sigue solo:
     * todavía no creó su prueba», y no a «En prueba por su cuenta».
     *
     * @return void
     */
    public function test_sin_prueba_va_a_volver_a_llamar(): void
    {
        $lead    = $this->crear_lead_del_tablero('link_enviado');
        $tarjeta = $this->dar_de_alta_en($lead, 'interesados');

        $this->llamar($lead, ['atendio' => true, 'resultado' => 'sigue_solo', 'notas' => 'Dice que lo prueba solo.'])->assertStatus(201);

        $this->assertSame('esperando_llamada', $this->clave_de_la_columna($tarjeta), 'Sin prueba no está «en prueba por su cuenta».');
        $this->assertStringContainsString('Sigue solo: todavía no creó su prueba', (string) $tarjeta->fresh()->next_action_note);
    }
}
