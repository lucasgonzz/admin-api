<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Client;
use App\Models\Implementation;
use App\Models\ImplementationFollowup;
use App\Models\TrialInstance;
use App\Services\Prueba\PruebaCicloService;
use App\Services\Prueba\PruebaVpsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\PruebaVpsServiceFake;

/**
 * Alcance 3 de la misión `seguimiento-implementacion-contextual` (CA5 y CA12): la prueba con acompañamiento (Dany 94,
 * Gradom) sigue SIN reinstalar ni borrar, y entra al seguimiento contextual sólo si la implementación tiene el plan
 * contextual activado.
 *
 * - CA5: un cliente `prueba` con acompañamiento NO tiene seguimiento (ni el alta automática ni la manual) hasta que se activa
 *   el plan con `POST claude/implementations/{id}/plan`; activado, el comando lo crea `activo` y se ofrece en `pending`.
 * - CA12 (REVISADO el 1/12/2026 por la respuesta 4 de Lucas, D3): `pruebas:vencer` vence la prueba en su fecha como hoy (retenerla sería
 *   una pausa nueva automática), `instancias_por_borrar()` no incluye a quien tiene implementación en curso, y las puertas de
 *   `install` y `user-setup` siguen cerradas con el plan activo.
 *
 * Hoy fallan: la ruta del plan no existe (CA5 y puertas) y `pruebas:vencer` / `instancias_por_borrar()` no miran
 * implementaciones (CA12). Los controles («sin implementación sí vence / sí se borra») son de caracterización.
 */
class AcompanamientoSinRegresionTest extends BaseDelSeguimientoContextual
{
    /** @var PruebaVpsServiceFake El VPS de las pruebas, sin SSH. */
    private $vps;

    /**
     * VPS falso: nada de esto abre SSH.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->vps = new PruebaVpsServiceFake();
        $this->app->instance(PruebaVpsService::class, $this->vps);
    }

    /**
     * Un cliente en prueba (como Dany) que vence en `$vence`, con su implementación en acompañamiento en la etapa 3.
     *
     * @param string $vence Cuándo vence la prueba (hora de Argentina).
     * @param bool   $con_implementacion false = un cliente en prueba sin implementación (el control).
     *
     * @return array{0: Client, 1: Implementation|null}
     */
    private function cliente_en_prueba_con_acompanamiento(string $vence, bool $con_implementacion = true): array
    {
        $client = $this->crear_cliente('Dany Sintético ' . substr(md5(uniqid('', true)), 0, 4), [
            'estado'        => PruebaCicloService::CLIENTE_PRUEBA,
            'trial_ends_at' => Carbon::parse($vence, self::$ZONA_DEL_CASO),
        ]);

        return [$client, $con_implementacion ? $this->implementacion_sintetica($client, 3, 'acompanamiento') : null];
    }

    /**
     * La instancia de prueba asignada a un cliente (viva, sin dormir).
     *
     * @param Client $client El cliente.
     * @param string $nombre El nombre de la instancia (con la forma prueba-NN que exige el VPS).
     * @param int    $user   El `user_id` del dueño en esa instancia (único por test).
     *
     * @return TrialInstance
     */
    private function instancia_asignada(Client $client, string $nombre, int $user): TrialInstance
    {
        return TrialInstance::create([
            'nombre' => $nombre, 'estado' => TrialInstance::ESTADO_ASIGNADA, 'client_id' => $client->id, 'user_id' => $user,
            'erp_vps_path' => $nombre, 'ecommerce_vps_path' => 'tienda-' . $nombre, 'version' => '4.3.99', 'ecommerce_version' => '1.9.99',
            'etapa' => 'lista', 'progreso' => 100,
        ]);
    }

    /**
     * CA5. Sin el plan activo, el cliente en prueba con acompañamiento no tiene seguimiento (el alta automática no lo crea
     * y la manual da 422 `cliente_en_prueba`, como hoy). Con el plan activo, el comando lo crea `activo`, el vencido se
     * ofrece en `pending` y el alta manual de otro cliente igual da 201.
     *
     * @return void
     */
    public function test_la_prueba_entra_al_seguimiento_solo_con_plan_activo(): void
    {
        [$client, $implementation] = $this->cliente_en_prueba_con_acompanamiento('2026-12-03 10:00:00');

        /* Sin el plan: igual que hoy. */
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $this->assertFalse(ImplementationFollowup::where('client_id', $client->id)->exists(), 'Creó un seguimiento sin el plan activo.');
        $this->postJson('/api/claude/implementation-followups', ['client_id' => $client->id], $this->headers())
            ->assertStatus(422)->assertJson(['error' => 'cliente_en_prueba']);

        /* Con el plan activo: el alta automática lo crea y no nace frenado. */
        $this->activar_el_plan($implementation)->assertStatus(200);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);

        $seguimiento = ImplementationFollowup::where('client_id', $client->id)->first();
        $this->assertNotNull($seguimiento, 'Con el plan activo no se creó el seguimiento de la prueba.');
        $this->assertSame(ImplementationFollowup::STATUS_ACTIVO, $seguimiento->status);

        /* Vencido, se ofrece a Martín. */
        $seguimiento->next_due_at = now()->subHour();
        $seguimiento->save();
        $ids = array_column($this->getJson('/api/claude/support-codex/implementation-followups/pending', $this->headers())->assertOk()->json('followups'), 'id');
        $this->assertContains((int) $seguimiento->id, $ids);

        /* El alta manual de otro cliente en prueba con el plan activo. */
        [$otro, $otra_impl] = $this->cliente_en_prueba_con_acompanamiento('2026-12-03 10:00:00');
        $this->activar_el_plan($otra_impl)->assertStatus(200);
        $this->postJson('/api/claude/implementation-followups', ['client_id' => $otro->id], $this->headers())->assertStatus(201);
    }

    /**
     * CA12 (a), REVISADO el 1/12/2026. El 3/12 a las 12:00, `pruebas:vencer` vence la prueba de un cliente en acompañamiento IGUAL QUE
     * HOY: pasa a `prueba_vencida` con la instancia dormida y `trial_ends_at` sin cambio (el vencimiento actual se mantiene), sin
     * ninguna pausa nueva (`prueba_pausada_at` sigue null). La lectura del seguimiento dice la verdad sobre ese vencimiento
     * (`pausas.prueba.vence_at` = 3/12 10:00 y `vence_en_horas` = 0) y ya no existe `vencimiento_retenido`. Control: el mismo cliente
     * sin implementación vence igual.
     *
     * Superado por seguimiento-implementacion-contextual (1/12/2026): la respuesta 4 de Lucas dice que se MANTIENEN los vencimientos y
     * pausas actuales y que no hay pausas nuevas automáticas; el test original exigía lo contrario (que el vencimiento quedara retenido).
     *
     * @return void
     */
    public function test_vencer_mantiene_el_vencimiento_en_acompanamiento(): void
    {
        [$client, $implementation] = $this->cliente_en_prueba_con_acompanamiento('2026-12-03 10:00:00');
        $instancia = $this->instancia_asignada($client, 'prueba-12', 900301);
        $this->activar_el_plan($implementation)->assertStatus(200);
        $this->artisan('implementaciones:seguimientos')->assertExitCode(0);
        $seguimiento = ImplementationFollowup::where('client_id', $client->id)->first();
        $this->assertNotNull($seguimiento, 'El seguimiento de la prueba no se creó con el plan activo.');

        [$sin_impl] = $this->cliente_en_prueba_con_acompanamiento('2026-12-03 10:00:00', false);
        $instancia_sin_impl = $this->instancia_asignada($sin_impl, 'prueba-13', 900302);

        $vencia = (string) $client->fresh()->trial_ends_at;

        $this->clavar_el_instante('2026-12-03 12:00:00');
        $this->artisan('pruebas:vencer')->assertExitCode(0);

        /* Vence en su fecha, como hoy, y SIN una pausa nueva. */
        $client->refresh();
        $this->assertSame(PruebaCicloService::CLIENTE_PRUEBA_VENCIDA, $client->estado, 'La prueba con acompañamiento no venció en su fecha.');
        $this->assertNotNull($instancia->fresh()->dormida_at, 'La instancia no se durmió al vencer, como hoy.');
        $this->assertSame($vencia, (string) $client->trial_ends_at, 'Cambió trial_ends_at.');
        $this->assertNull($client->prueba_pausada_at, 'Se creó una pausa nueva automática.');

        /* Control: sin implementación vence y duerme igual. */
        $this->assertSame(PruebaCicloService::CLIENTE_PRUEBA_VENCIDA, $sin_impl->fresh()->estado);
        $this->assertNotNull($instancia_sin_impl->fresh()->dormida_at);

        /* La lectura dice cuándo vence, sin «vencimiento retenido». */
        $seguimiento->next_due_at = now()->subHour();
        $seguimiento->save();
        $pausas = $this->claim($seguimiento)->assertOk()->json('context.lectura.pausas.prueba');
        $this->assertStringStartsWith('2026-12-03T10:00', (string) $pausas['vence_at']);
        $this->assertSame(0, (int) $pausas['vence_en_horas']);
        $this->assertArrayNotHasKey('vencimiento_retenido', $pausas, 'La lectura todavía habla de un vencimiento retenido.');
    }

    /**
     * CA12 (b). A los 31 días del vencimiento, `instancias_por_borrar()` no incluye la instancia de un cliente con
     * implementación en curso y sí la de uno sin implementación (control).
     *
     * @return void
     */
    public function test_borrar_no_toca_implementaciones(): void
    {
        [$con, $implementacion] = $this->cliente_en_prueba_con_acompanamiento('2026-12-03 10:00:00');
        [$sin]                  = $this->cliente_en_prueba_con_acompanamiento('2026-12-03 10:00:00', false);
        $con->estado = PruebaCicloService::CLIENTE_PRUEBA_VENCIDA;
        $con->save();
        $sin->estado = PruebaCicloService::CLIENTE_PRUEBA_VENCIDA;
        $sin->save();
        $instancia_con = $this->instancia_asignada($con, 'prueba-21', 900311);
        $instancia_sin = $this->instancia_asignada($sin, 'prueba-22', 900312);

        $a_borrar = PruebaCicloService::instancias_por_borrar(Carbon::parse('2027-01-03 12:00:00', self::$ZONA_DEL_CASO))->pluck('id')->map(function ($id) {
            return (int) $id;
        })->all();

        $this->assertContains((int) $instancia_sin->id, $a_borrar, 'El control (sin implementación) dejó de borrarse.');
        $this->assertNotContains((int) $instancia_con->id, $a_borrar, 'Se borraría la instancia de un cliente con implementación en curso.');
    }

    /**
     * CA12 (c). Con el plan activo, `install` y `user-setup` siguen en 422 por `modo_acompanamiento` y la etapa 2 sigue
     * `skipped`: el plan no abre ninguna puerta de instalación.
     *
     * @return void
     */
    public function test_puertas_de_install_siguen_cerradas(): void
    {
        [$client, $implementation] = $this->cliente_en_prueba_con_acompanamiento('2026-12-03 10:00:00');
        $this->activar_el_plan($implementation)->assertStatus(200);

        foreach (['install', 'user-setup'] as $ruta) {
            $respuesta = $this->postJson('/api/claude/implementations/' . $implementation->id . '/' . $ruta,
                ['dry_run' => false, 'confirm_client_name' => $client->name], $this->headers());

            $respuesta->assertStatus(422);
            $this->assertCodigoDeError($respuesta, 'modo_acompanamiento');
        }

        $this->assertSame('skipped', \App\Models\ImplementationStage::where('implementation_id', $implementation->id)->where('stage_number', 2)->value('status'));
    }
}
