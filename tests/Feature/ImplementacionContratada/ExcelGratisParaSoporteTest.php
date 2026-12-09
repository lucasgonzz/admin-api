<?php

namespace Tests\Feature\ImplementacionContratada;

use App\Models\Client;
use Illuminate\Support\Facades\Http;

/**
 * Misión retirar-implementacion-gratis (02/12/2026): el contrato con `soporte.py` ya no anuncia el Excel gratis.
 *
 * El bloque `implementacion_contratada` del contexto conserva la clave `excel_gratis_disponible` (por compatibilidad con un Soporte
 * que la lea) pero va SIEMPRE en false, y `capabilities.prueba_import` es false en una prueba sin implementación (el endpoint rechaza
 * con `sin_implementacion`): contexto y endpoint dicen lo mismo.
 */
class ExcelGratisParaSoporteTest extends BaseDeLaImplementacion
{
    use ArmadoDeLaImportacion;

    /** @var Client */
    private $client;

    /** @var \App\Models\SupportTicket */
    private $ticket;

    /**
     * Una prueba sin implementación (`no`) con ticket abierto y el importador simulado.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        list($this->client) = $this->prueba_con_lead();
        $this->ticket = $this->ticket_del_cliente($this->client);
        $this->fakear_http(['*/admin-sync/ai-excel-import/analyze' => Http::response(['analysis_uuid' => 'uuid', 'automatizar_prueba' => true], 202)]);
    }

    /**
     * Prueba sin implementación: el contexto trae `excel_gratis_disponible` false, `importa_soporte` false y
     * `capabilities.prueba_import` false; el endpoint rechaza el primer Excel (`sin_implementacion`) y el contexto no cambia después.
     *
     * @return void
     */
    public function test_del_contexto_al_endpoint_no_hay_excel_gratis(): void
    {
        $contexto = $this->contexto_de_soporte($this->client)->assertStatus(200);
        $this->assertFalse($contexto->json('ticket.implementacion_contratada.excel_gratis_disponible'), 'Ya no se anuncia el Excel gratis.');
        $this->assertFalse($contexto->json('ticket.implementacion_contratada.importa_soporte'), 'importa_soporte no cambia.');
        $this->assertFalse($contexto->json('ticket.capabilities.prueba_import'), 'Sin implementación la capacidad de importar de la prueba va en false.');

        $adjunto   = $this->adjuntar_excel($this->ticket);
        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $adjunto->id]);
        $this->assertSame('sin_implementacion', $respuesta->json('estado'), 'El endpoint rechaza el primer Excel de artículos.');

        $despues = $this->contexto_de_soporte($this->client->fresh())->assertStatus(200);
        $this->assertFalse($despues->json('ticket.implementacion_contratada.excel_gratis_disponible'));
        $this->assertFalse($despues->json('ticket.capabilities.prueba_import'));
        $this->assertFalse($despues->json('ticket.implementacion_contratada.importa_soporte'));
    }

    /**
     * Con implementación contratada (`mitad`), la clave es false (los artículos los importa Lucas por la implementación, no por el gratis).
     *
     * @return void
     */
    public function test_con_implementacion_contratada_no_hay_excel_gratis(): void
    {
        $this->fijar_implementacion($this->client, 'mitad', ['gestion'])->assertStatus(200);

        $contexto = $this->contexto_de_soporte($this->client->fresh())->assertStatus(200);

        $this->assertFalse($contexto->json('ticket.implementacion_contratada.excel_gratis_disponible'));
        $this->assertTrue($contexto->json('ticket.implementacion_contratada.importa_soporte'));
    }

    /**
     * Un cliente que no está en prueba (activo, `no`, sin Excel gastado) no tiene Excel gratis: la clave es false.
     *
     * @return void
     */
    public function test_un_cliente_fuera_de_la_prueba_no_tiene_excel_gratis(): void
    {
        $bloque = app(\App\Services\ImplementacionContratadaService::class)->bloque_para_soporte($this->client);
        $this->assertFalse($bloque['excel_gratis_disponible'], 'Tampoco en prueba hay Excel gratis.');

        Client::query()->whereKey($this->client->id)->update(['estado' => 'activo']);
        $bloque = app(\App\Services\ImplementacionContratadaService::class)->bloque_para_soporte($this->client->fresh());

        $this->assertFalse($bloque['excel_gratis_disponible'], 'Fuera de la prueba no hay Excel gratis.');
    }
}
