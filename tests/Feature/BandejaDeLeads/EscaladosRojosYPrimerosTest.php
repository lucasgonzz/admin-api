<?php

namespace Tests\Feature\BandejaDeLeads;

use App\Models\Admin;
use App\Models\Lead;
use App\Models\LeadMessage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Misión simulacion-embudo-perfiles, unidad U3 (criterio CA18 del PLAN): un lead escalado a una persona aparece EN ROJO y
 * PRIMERO en la bandeja de Lucas (pedido literal de Lucas, 29/11/2026: «se me debe escalar el lead y aparecerme en rojo y
 * primero»).
 *
 * Contrato de `GET admin/lead/chats` que se agrega (compatible hacia atrás, PLAN §12.2):
 *  - el orden pone primero a los leads con `requiere_intervencion_humana = 1`, ANTES que los fijados;
 *  - su fila trae `atencion = rojo`, `atencion_motivo = escalado`, `escalado = true` e `intervencion_motivo`;
 *  - al quitar la marca (`POST lead/{id}/toggle-requiere-intervencion-humana`) vuelve a su lugar por el último mensaje y su
 *    `intervencion_motivo` queda en null.
 *
 * Tests de aceptación EN ROJO: hoy `requiere_intervencion_humana` no pinta ni ordena y no existe la columna del motivo.
 */
class EscaladosRojosYPrimerosTest extends TestCase
{
    use DatabaseTransactions;

    /** Motivo con el que se escala el lead B. */
    private const MOTIVO = 'Pidió hablar con una persona';

    /** @var Admin */
    private $admin;

    /**
     * Deja la base sin leads (el orden se mide sobre la tabla entera) y arma el admin autenticado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        LeadMessage::query()->delete();
        Lead::query()->delete();

        $this->admin = Admin::create(['name' => 'Lucas de prueba', 'email' => 'escalados-' . uniqid() . '@test.local', 'password' => bcrypt('secret')]);
    }

    /**
     * Arma los tres leads del caso: A fijado con mensaje de hoy, B escalado con mensaje de ayer, C con mensaje de hace 1 h.
     *
     * @return array{0: Lead, 1: Lead, 2: Lead} A, B y C.
     */
    private function armar_a_b_c(): array
    {
        $this->assertTrue(Schema::hasColumn('leads', 'intervencion_motivo'), 'Falta la columna leads.intervencion_motivo (migración de U3).');

        $ahora = Carbon::now();

        $a = $this->crear_lead('A fijado', ['pinned_at' => $ahora->copy()->subMinutes(10)]);
        $this->crear_mensaje($a, $ahora->copy()->subMinutes(5));

        $b = $this->crear_lead('B escalado', ['requiere_intervencion_humana' => true, 'intervencion_motivo' => self::MOTIVO]);
        $this->crear_mensaje($b, $ahora->copy()->subDay());

        $c = $this->crear_lead('C común', []);
        $this->crear_mensaje($c, $ahora->copy()->subHour());

        return [$a, $b, $c];
    }

    /**
     * Lead mínimo.
     *
     * @param string               $nombre
     * @param array<string, mixed> $campos
     *
     * @return Lead
     */
    private function crear_lead(string $nombre, array $campos): Lead
    {
        /* forceFill: la columna nueva `intervencion_motivo` puede no estar en `$fillable` y un create() la descartaría en silencio. */
        $lead = new Lead();
        $lead->forceFill(array_merge(['contact_name' => $nombre, 'phone' => '54911' . random_int(1000000, 9999999), 'status' => 'contactado'], $campos));
        $lead->save();

        return $lead->fresh();
    }

    /**
     * Mensaje entrante del lead, enviado en el momento dado.
     *
     * @param Lead   $lead
     * @param Carbon $cuando
     *
     * @return LeadMessage
     */
    private function crear_mensaje(Lead $lead, Carbon $cuando): LeadMessage
    {
        return LeadMessage::create([
            'lead_id' => $lead->id, 'sender' => 'lead', 'content' => 'Hola, quiero ver el sistema', 'status' => 'enviado', 'kind' => 'text',
            'is_status_event' => false, 'is_error' => false, 'sent_at' => $cuando,
        ]);
    }

    /**
     * Las filas de la lista, en el orden que devuelve el servidor.
     *
     * @return array<int, array<string, mixed>>
     */
    private function filas_en_orden(): array
    {
        $respuesta = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/lead/chats');
        $respuesta->assertStatus(200);

        return $respuesta->json('data');
    }

    /**
     * Los ids de las filas, en orden.
     *
     * @return array<int, int>
     */
    private function ids_en_orden(): array
    {
        return array_map(function ($fila) {
            return (int) $fila['id'];
        }, $this->filas_en_orden());
    }

    /**
     * CA18. Con A fijado (mensaje de hoy), B escalado (mensaje de ayer) y C (mensaje de hace 1 h) el orden es B, A, C, y B trae
     * `atencion = rojo`, `atencion_motivo = escalado`, `escalado = true` y su `intervencion_motivo`.
     *
     * @return void
     */
    public function test_escalado_primero_y_rojo(): void
    {
        list($a, $b, $c) = $this->armar_a_b_c();

        $this->assertSame([(int) $b->id, (int) $a->id, (int) $c->id], $this->ids_en_orden(), 'El escalado va primero, antes que el fijado.');

        $fila_b = $this->filas_en_orden()[0];
        $this->assertSame('rojo', $fila_b['atencion']);
        $this->assertSame('escalado', $fila_b['atencion_motivo']);
        $this->assertTrue($fila_b['escalado']);
        $this->assertSame(self::MOTIVO, $fila_b['intervencion_motivo']);
    }

    /**
     * CA18. Después de quitar la marca con el toggle existente, el orden vuelve a A, C, B (por último mensaje) y B ya no es
     * rojo ni trae motivo.
     *
     * @return void
     */
    public function test_al_quitar_la_marca_vuelve_al_orden(): void
    {
        list($a, $b, $c) = $this->armar_a_b_c();
        $this->assertSame((int) $b->id, $this->ids_en_orden()[0], 'Precondición: el escalado empieza primero.');

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/lead/' . $b->id . '/toggle-requiere-intervencion-humana')
            ->assertStatus(200);

        $this->assertSame([(int) $a->id, (int) $c->id, (int) $b->id], $this->ids_en_orden(), 'Sin la marca, B vuelve a su lugar por el último mensaje.');

        $fila_b = null;
        foreach ($this->filas_en_orden() as $fila) {
            if ((int) $fila['id'] === (int) $b->id) {
                $fila_b = $fila;
            }
        }
        $this->assertFalse($fila_b['escalado']);
        $this->assertNull($fila_b['intervencion_motivo'], 'Quitar la marca limpia el motivo.');
        $this->assertNotSame('escalado', $fila_b['atencion_motivo']);
    }
}
