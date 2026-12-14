<?php

namespace Tests\Feature\Cobranzas\PagoPorAgente;

use App\Models\Admin;
use App\Models\MensualidadInvoice;
use App\Models\MensualidadPago;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use App\Models\SupportTicket;
use Tests\Feature\ImportacionesDeMartin\BaseDeImportacionesDeMartin;

/**
 * Aceptación de la misión pagos-mensualidades-martin (CA1-CA14), contra las rutas HTTP: hoy no existen
 * (404), ese es el rojo esperado. Nada usa clases de la implementación.
 *
 * Un cliente activo cuyo único mes adeudado es 2026-09 con mensualidad esperada de 150.000,00.
 */
class PagoPorAgenteAceptacionTest extends BaseDeImportacionesDeMartin
{
    use FixturesDelPagoPorAgente;

    const PERIODO = '2026-09';

    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_fixtures_del_pago();
        Carbon::setTestNow(Carbon::parse('2026-09-15 10:00:00', 'America/Argentina/Buenos_Aires'));
        $this->fakear_http(['*' => Http::response(['ok' => true], 200)]);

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

    private ?array $reserva_propia = null;

    /** Una única reserva activa por ticket propio: re-pedirla daría 423. Otros tickets reservan normal. */
    protected function reservar(?SupportTicket $ticket = null): array
    {
        if ($ticket !== null && (int) $ticket->id !== (int) $this->ticket->id) {
            return parent::reservar($ticket);
        }

        return $this->reserva_propia ??= parent::reservar($ticket);
    }

    private function pagar(string $importe, array $extra = [], ?string $lease = null, ?int $attachment = null)
    {
        $lease = $lease ?? $this->reservar()['lease_token'];
        if ($attachment === null) {
            $attachment = (int) $this->adjuntar($this->ticket, 'comp/' . uniqid() . '.png', 'image/png', null, $this->png(uniqid()))->id;
        }

        return $this->postJson($this->ruta('mensualidad-pago'), $extra + [
            'lease_token'   => $lease,
            'operation_id'  => 'op-' . uniqid(),
            'attachment_id' => $attachment,
            'importe'       => $importe,
            'periodo'       => self::PERIODO,
            'medio'         => 'Transferencia',
        ], $this->headers_de_claude());
    }

    private function nada_escrito(): void
    {
        $this->assertSame(0, MensualidadPago::where('client_id', $this->client->id)->count());
        $this->assertSame([], Storage::disk('local')->allFiles('mensualidad_comprobantes'));
        $this->assertSame('2026-09-10', $this->client->fresh()->payment_expired_at->toDateString());
    }

    /** CA1 */
    public function test_solo_el_importe_exacto_registra(): void
    {
        $this->getJson($this->ruta('mensualidad-a-pagar'), $this->headers_de_claude())
            ->assertOk()->assertJsonPath('importe_esperado_centavos', 15000000);

        foreach (['149999.99', '150000.01', '150000.001', '0', 'abc', '-150000.00'] as $malo) {
            $this->assertContains($this->pagar($malo)->status(), [422], $malo);
        }
        $this->nada_escrito();

        $this->pagar('150000,00')->assertStatus(201);
    }

    /** CA2, CA3, CA7 y CA13: alcance, autorización y no se factura */
    public function test_alcance_y_autorizacion(): void
    {
        $facturas = MensualidadInvoice::count();
        $otro     = $this->cliente_activo('+5493411230000');

        // el cliente sale del ticket, no del body
        $r = $this->pagar('150000.00', ['client_id' => $otro->id, 'cliente' => $otro->id])->assertStatus(201)
            ->assertJsonPath('registrada', true)->assertJsonPath('pago_guardado', true);
        $pago = MensualidadPago::where('client_id', $this->client->id)->sole();
        $this->assertSame('agente', $pago->origen);
        $this->assertSame('pendiente', $pago->revision_estado);
        $this->assertSame((int) $this->ticket->id, (int) $pago->support_ticket_id);
        $this->assertNull($pago->admin_id);
        $this->assertSame(0, MensualidadPago::where('client_id', $otro->id)->count());
        $this->assertSame($facturas, MensualidadInvoice::count(), 'Martín no factura.');

        // reserva inválida, adjunto de otro ticket y período que no corresponde
        $this->pagar('150000.00', [], str_repeat('x', 64))->assertStatus(423)->assertJsonPath('error', 'invalid_lease');
        $this->pagar('150000.00', ['periodo' => '2026-10'])->assertStatus(422);
        $ajeno = $this->ticket_del_cliente($otro);
        $adj   = $this->adjuntar($ajeno, 'comp/ajeno.png', 'image/png', $this->ultimo_mensaje($ajeno), $this->png('ajeno'));
        $this->pagar('150000.00', [], null, (int) $adj->id)->assertStatus(404);
    }

    /** CA3: empleados no */
    public function test_ticket_de_empleado_no_escribe(): void
    {
        $this->acreditar($this->ultimo_mensaje($this->ticket), '+5493410000999');
        $reserva = $this->reservar();
        $this->pagar('150000.00', [], $reserva['lease_token'])->assertStatus(403);
        $this->nada_escrito();
    }

    /** CA4 y CA5: idempotencia y duplicados */
    public function test_idempotencia_y_duplicados(): void
    {
        $lease = $this->reservar()['lease_token'];
        $adj   = (int) $this->adjuntar($this->ticket, 'comp/uno.png', 'image/png', null, $this->png('uno'))->id;
        $this->pagar('150000.00', ['operation_id' => 'op-fijo'], $lease, $adj)->assertStatus(201);
        $this->pagar('150000.00', ['operation_id' => 'op-fijo'], $lease, $adj)->assertStatus(200)->assertJsonPath('registrada', false);
        $this->assertSame(1, MensualidadPago::where('client_id', $this->client->id)->count());

        $this->pagar('150000.00')->assertStatus(409);
    }

    /** CA8: pago guardado no es cartel removible */
    public function test_cliente_caido_guarda_el_pago_sin_prometer_el_cartel(): void
    {
        $this->fakear_http(['*' => Http::response([], 500)]);

        $this->pagar('150000.00')->assertStatus(201)
            ->assertJsonPath('pago_guardado', true)->assertJsonPath('cartel.removible', false)
            ->assertJsonPath('cartel.motivo', 'cliente_no_respondio');
        $this->assertSame(1, MensualidadPago::where('client_id', $this->client->id)->count());
    }

    /** CA9 y CA10: comprobante privado y en pago manual */
    public function test_comprobante_privado_y_manual(): void
    {
        $this->pagar('150000.00')->assertStatus(201)->assertDontSee('storage/');
        $pago = MensualidadPago::where('client_id', $this->client->id)->sole();
        $ruta = '/api/admin/client/' . $this->client->id . '/mensualidad/pagos/' . $pago->id . '/comprobante';

        $this->getJson($ruta)->assertStatus(401);
        Sanctum::actingAs(Admin::first() ?: factory_admin());
        $this->get($ruta)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}

function factory_admin(): Admin
{
    $a = new Admin();
    $a->name = 'Admin';
    $a->email = uniqid() . '@test.local';
    $a->password = bcrypt('x');
    $a->save();

    return $a;
}
