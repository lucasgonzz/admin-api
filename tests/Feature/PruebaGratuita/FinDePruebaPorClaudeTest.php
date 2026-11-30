<?php

namespace Tests\Feature\PruebaGratuita;

use App\Models\Client;
use App\Models\Lead;
use App\Models\TrialInstance;
use App\Services\Prueba\PruebaCicloService;
use Tests\Feature\Prueba\BaseDePruebaGratuita;

/**
 * Misión simulacion-embudo-perfiles, unidad U10 (criterios CA45 a CA47 del PLAN): la fecha de fin de la prueba gratuita se cambia
 * también por la API de Claude (Claude Code u OpenClaw), no sólo desde el panel (pedido literal de Lucas, 29/11/2026: «se debe
 * poder cambiar esa fecha de prueba desde el admin y desde Claude Code u OpenClaw vía API»).
 *
 * Rutas nuevas con `X-Claude-Task-Key`, que DELEGAN en los métodos del panel (no hay dos formas de cambiar una prueba):
 *  - `GET|PUT claude/clients/{id}/prueba` y `GET|PUT claude/leads/{id}/prueba`;
 *  - el `PUT` acepta `trial_days` (1..365) o `vence_el` (AAAA-MM-DD, hora de Argentina): `trial_days` = días desde el alta hasta esa
 *    fecha. Mismos efectos que el panel: C3 al ERP (con su resultado en `c3`), reactivación de una prueba vencida y despertar de la
 *    instancia. Sin clave 401; lead sin cliente en prueba o fuera de rango 422.
 *
 * El aviso de «prueba vencida» ya existe en empresa (middleware `PruebaVencida`, cubierto por `VencimientoDePruebaTest` de
 * empresa-api): acá sólo se prueba la API del admin.
 *
 * Tests de aceptación EN ROJO: hoy las rutas `claude/…/prueba` no existen (404).
 */
class FinDePruebaPorClaudeTest extends BaseDePruebaGratuita
{
    /** Clave de ingesta de Claude en estos tests. */
    private const CLAVE = 'clave-de-prueba-fin-de-prueba';

    /**
     * La clave de ingesta (en el .env del slot está vacía y el middleware es fail-closed).
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);
    }

    /**
     * Headers con la clave de Claude.
     *
     * @return array<string, string>
     */
    private function headers(): array
    {
        return ['X-Claude-Task-Key' => self::CLAVE, 'Accept' => 'application/json'];
    }

    /**
     * Una prueba lista: el alta real de la landing, con su instancia asignada y el cliente en prueba (7 días).
     *
     * @return array{0: TrialInstance, 1: Lead, 2: Client}
     */
    private function prueba_lista(): array
    {
        $instancia = $this->crear_instancia_libre('prueba-01', 900100);
        /* Teléfono y mail propios: el del `cuerpo()` de la base es el de un admin sembrado en la base de testing y el alta contesta
           409 `ya_es_cliente` (por eso `Prueba\DiasDePruebaTest`, que lo usa, está en rojo en esta base). */
        $uuid      = $this->postear_alta(['telefono' => '+5493515559911', 'email' => 'fin-de-prueba@example.test'])->json('uuid');
        $lead      = $this->lead_del_alta($uuid);
        $client    = Client::find($lead->promoted_client_id);
        $instancia->refresh();
        $instancia->update(['estado' => TrialInstance::ESTADO_ASIGNADA, 'etapa' => 'lista', 'progreso' => 100]);

        return [$instancia->fresh(), $lead, $client];
    }

    /**
     * La fecha (AAAA-MM-DD, hora de Argentina) que cae `$dias` días después del alta del cliente.
     *
     * @param Client $client
     * @param int    $dias
     *
     * @return string
     */
    private function fecha_a_los_dias_del_alta(Client $client, int $dias): string
    {
        return $client->created_at->copy()->setTimezone('America/Argentina/Buenos_Aires')->addDays($dias)->toDateString();
    }

    /**
     * CA45. `PUT claude/clients/{id}/prueba {vence_el: alta + 10 días}`: 200, `trial_days = 10`, `trial_ends_at` = alta + 10 días,
     * un POST al ERP (`admin-sync/prueba/vencimiento`) con ese vencimiento y `c3` en la respuesta. El GET describe la prueba.
     *
     * @return void
     */
    public function test_cliente_por_fecha_avisa_al_erp(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();

        $this->getJson('/api/claude/clients/' . $client->id . '/prueba', $this->headers())
            ->assertStatus(200)->assertJson(['en_prueba' => true, 'estado' => 'prueba', 'trial_days' => 7]);

        $respuesta = $this->putJson('/api/claude/clients/' . $client->id . '/prueba', ['vence_el' => $this->fecha_a_los_dias_del_alta($client, 10)], $this->headers());

        $respuesta->assertStatus(200)->assertJson(['trial_days' => 10])->assertJsonPath('c3.estado', 'ok');

        $client->refresh();
        $this->assertSame(10, (int) $client->trial_days);
        $this->assertSame($client->created_at->copy()->addDays(10)->format('Y-m-d H:i:s'), (string) $client->trial_ends_at, 'El vencimiento es el alta más 10 días.');

        $c3 = $this->pedidos_al_erp_con('admin-sync/prueba/vencimiento');
        $this->assertCount(1, $c3, 'Se avisa al ERP una vez.');
        $this->assertSame('POST', $c3[0]['metodo']);
        $this->assertSame(\Carbon\Carbon::parse($client->trial_ends_at)->toIso8601String(), $c3[0]['body']['vence_at'], 'Con el vencimiento nuevo.');
    }

    /**
     * CA46. `PUT claude/leads/{id}/prueba {trial_days: 14}` hace lo mismo que el panel (C3 incluido); un lead sin cliente da 422; sin
     * clave 401; `trial_days: 0` 422 y no se toca nada.
     *
     * @return void
     */
    public function test_lead_por_dias_y_sus_errores(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();

        $this->getJson('/api/claude/leads/' . $lead->id . '/prueba', $this->headers())
            ->assertStatus(200)->assertJson(['en_prueba' => true, 'client_id' => (int) $client->id]);

        $this->putJson('/api/claude/leads/' . $lead->id . '/prueba', ['trial_days' => 14], $this->headers())
            ->assertStatus(200)->assertJson(['trial_days' => 14])->assertJsonPath('c3.estado', 'ok');
        $this->assertSame(14, (int) $client->fresh()->trial_days);
        $this->assertCount(1, $this->pedidos_al_erp_con('admin-sync/prueba/vencimiento'), 'Se avisa al ERP.');

        /* Sin la clave de Claude. */
        $this->putJson('/api/claude/leads/' . $lead->id . '/prueba', ['trial_days' => 20], ['Accept' => 'application/json'])->assertStatus(401);
        $this->assertSame(14, (int) $client->fresh()->trial_days, 'Sin clave no se cambia nada.');

        /* Fuera de rango. */
        $this->putJson('/api/claude/leads/' . $lead->id . '/prueba', ['trial_days' => 0], $this->headers())->assertStatus(422);
        $this->assertSame(14, (int) $client->fresh()->trial_days);

        /* Un lead que no tiene un cliente en prueba. */
        $suelto = Lead::create(['contact_name' => 'Lead sin prueba', 'phone' => '549351' . random_int(1000000, 9999999), 'status' => 'contactado']);
        $this->putJson('/api/claude/leads/' . $suelto->id . '/prueba', ['trial_days' => 7], $this->headers())->assertStatus(422);
    }

    /**
     * CA47. Un cliente en `prueba_vencida` con `vence_el` en el futuro vuelve a `prueba` y su instancia se despierta (mismos efectos
     * que el panel).
     *
     * @return void
     */
    public function test_fecha_futura_reactiva_la_vencida(): void
    {
        [$instancia, $lead, $client] = $this->prueba_lista();
        $client->update(['estado' => PruebaCicloService::CLIENTE_PRUEBA_VENCIDA, 'trial_ends_at' => '2026-11-02 10:00:00']);
        $instancia->update(['dormida_at' => now()]);

        $this->putJson('/api/claude/clients/' . $client->id . '/prueba', ['vence_el' => $this->fecha_a_los_dias_del_alta($client, 30)], $this->headers())
            ->assertStatus(200)->assertJson(['estado' => 'prueba']);

        $this->assertSame(PruebaCicloService::CLIENTE_PRUEBA, $client->fresh()->estado);
        $this->assertNull($instancia->fresh()->dormida_at, 'La instancia se despierta.');
    }
}
