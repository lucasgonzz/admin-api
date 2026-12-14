<?php

namespace Tests\Feature\Cobranzas\PagoPorAgente;

use App\Models\Admin;
use App\Models\MensualidadInvoice;
use App\Models\MensualidadPago;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\ImportacionesDeMartin\BaseDeImportacionesDeMartin;

/**
 * Complemento de aceptación de pagos-mensualidades-martin: revisión humana, guard de factura, adjunto manual y
 * ACK del cliente. Rojo hasta que estén conectadas las rutas de la misión. Horario fijo en AppTime (Carbon).
 */
class PagoPorAgenteRevisionTest extends BaseDeImportacionesDeMartin
{
    use FixturesDelPagoPorAgente;

    const PERIODO = '2026-09';

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_fixtures_del_pago();
        Carbon::setTestNow(Carbon::parse('2026-09-15 10:00:00', 'America/Argentina/Buenos_Aires'));
        $this->responder_cliente_con_ack();

        $this->client->precio_plan        = 150000;
        $this->client->precio_por_cuenta  = 0;
        $this->client->cantidad_empleados = 1;
        $this->client->total_mensualidad  = 150000;
        $this->client->mensualidad_inicio = '2026-09-01';
        $this->client->payment_expired_at = '2026-09-10';
        $this->client->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** El cliente confirma lo que se le mandó: devuelve la misma fecha que recibió (ACK exitoso). */
    private function responder_cliente_con_ack(): void
    {
        $this->fakear_http(['*' => function ($request) {
            $d = $request->data();

            return Http::response([
                'ok'                        => true,
                'payment_expired_at'        => $d['payment_expired_at'] ?? null,
                'total_mensualidad'         => $d['total_mensualidad'] ?? 150000,
                'marcas_de_cobro_aplicadas' => true,
                'bloqueo_aplicado'          => false,
            ], 200);
        }]);
    }

    private function pago_del_agente(): MensualidadPago
    {
        $adj = (int) $this->adjuntar($this->ticket, 'comp/' . uniqid() . '.png', 'image/png', null, $this->png(uniqid()))->id;
        $this->postJson($this->ruta('mensualidad-pago'), [
            'lease_token'   => $this->reservar()['lease_token'],
            'operation_id'  => 'op-' . uniqid(),
            'attachment_id' => $adj,
            'importe'       => '150000.00',
            'periodo'       => self::PERIODO,
            'medio'         => 'Transferencia',
        ], $this->headers_de_claude())->assertStatus(201);

        return MensualidadPago::where('client_id', $this->client->id)->sole();
    }

    private function humano(): Admin
    {
        $admin = Admin::where('es_agente', false)->first() ?: new Admin();
        if (! $admin->exists) {
            $admin->name     = 'Humano';
            $admin->email    = uniqid() . '@test.local';
            $admin->password = bcrypt('x');
        }
        $admin->es_agente = false;
        $admin->save();
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function url_revision(MensualidadPago $pago): string
    {
        return '/api/admin/client/' . $this->client->id . '/mensualidad/pagos/' . $pago->id . '/revision';
    }

    /** ACK exitoso: el cliente confirma la fecha, el pago queda guardado y el cartel removible. */
    public function test_ack_del_cliente_confirma_y_el_cartel_es_removible(): void
    {
        $adj = (int) $this->adjuntar($this->ticket, 'comp/ack.png', 'image/png', null, $this->png('ack'))->id;
        $this->postJson($this->ruta('mensualidad-pago'), [
            'lease_token' => $this->reservar()['lease_token'], 'operation_id' => 'op-ack', 'attachment_id' => $adj,
            'importe' => '150000.00', 'periodo' => self::PERIODO, 'medio' => 'transferencia',
        ], $this->headers_de_claude())->assertStatus(201)
            ->assertJsonPath('pago_guardado', true)->assertJsonPath('cartel.removible', true)->assertJsonPath('cartel.motivo', 'ok');
    }

    /** CA12: listado, PUT humano, y el agente no puede revisar. */
    public function test_listado_y_revision_humana(): void
    {
        $pago = $this->pago_del_agente();

        $agente = new Admin();
        $agente->name = 'Agente'; $agente->email = uniqid() . '@test.local'; $agente->password = bcrypt('x'); $agente->es_agente = true;
        $agente->save();
        Sanctum::actingAs($agente);
        $this->putJson($this->url_revision($pago), ['estado' => 'verificado', 'nota' => 'ok'])
            ->assertStatus(403)->assertJsonPath('code', 'agente_excluida');
        $this->assertSame('pendiente', $pago->fresh()->revision_estado);

        $admin = $this->humano();
        $lista = $this->getJson('/api/admin/cobranzas/pagos-por-revisar?estado=pendiente')->assertOk();
        $item  = collect($lista->json('pagos'))->firstWhere('id', $pago->id);
        $this->assertNotNull($item);
        $this->assertTrue($item['tiene_comprobante']);
        $this->assertTrue($item['falta_facturar']);

        $this->putJson($this->url_revision($pago), ['estado' => 'verificado', 'nota' => 'vi la captura'])->assertOk();
        $pago = $pago->fresh();
        $this->assertSame('verificado', $pago->revision_estado);
        $this->assertSame((int) $admin->id, (int) $pago->revisado_por_admin_id);
        $this->assertNotNull($pago->revisado_at);
    }

    /** CA13: el guard bloquea la factura NUEVA mientras está pendiente; verificar no factura. */
    public function test_guard_de_factura_y_verificar_no_factura(): void
    {
        $pago     = $this->pago_del_agente();
        $facturas = MensualidadInvoice::count();
        $this->humano();

        $this->postJson('/api/admin/client/' . $this->client->id . '/emitir-factura', ['periodo' => self::PERIODO])
            ->assertStatus(409)->assertJsonPath('error', 'pago_del_agente_sin_revisar');
        $this->assertSame($facturas, MensualidadInvoice::count());

        $this->putJson($this->url_revision($pago), ['estado' => 'verificado'])->assertOk();
        $this->assertSame($facturas, MensualidadInvoice::count(), 'Verificar no factura.');
        $this->getJson('/api/admin/cobranzas/pagos-por-revisar?estado=verificado_sin_factura')->assertOk();
    }

    /** CA10: el pago manual adjunta el comprobante por multipart y queda como origen admin. */
    public function test_adjunto_manual_multipart(): void
    {
        $this->humano();
        $archivo = UploadedFile::fake()->createWithContent('comp.png', $this->png('manual'));

        $this->post('/api/admin/client/' . $this->client->id . '/mensualidad/pagos', [
            'periodo' => self::PERIODO, 'monto' => 150000, 'medio' => 'Transferencia', 'comprobante' => $archivo,
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $pago = MensualidadPago::where('client_id', $this->client->id)->sole();
        $this->assertSame('admin', $pago->origen);
        $this->assertSame('no_requiere', $pago->revision_estado);
        $this->assertNotEmpty($pago->comprobante_path);
        Storage::disk('local')->assertExists($pago->comprobante_path);
    }
}
