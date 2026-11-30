<?php

namespace Tests\Feature\ImplementacionContratada;

use App\Models\Client;
use Illuminate\Support\Facades\Http;

/**
 * Misión simulacion-embudo-perfiles, ronda 2 de revisión, punto 5: el contrato con `soporte.py` del Excel gratis de la prueba.
 *
 * Soporte tiene que poder saber que el cliente todavía tiene su Excel gratis: el bloque `implementacion_contratada` del contexto
 * trae la clave NUEVA y opcional `excel_gratis_disponible` (true sólo en prueba, sin implementación contratada y con el Excel sin
 * gastar). `importa_soporte` NO cambia (compatibilidad). Y mientras sea true, `capabilities.prueba_import` también (si no, Soporte
 * manda el Excel y el admin lo rechaza): se recorre de punta a punta, del contexto al endpoint de importación.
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
     * Prueba con el Excel sin gastar: el contexto trae `excel_gratis_disponible` true, `importa_soporte` sigue false y
     * `capabilities.prueba_import` es true; el endpoint acepta el primer Excel (`articulos_para_lucas`) y después todo pasa a false.
     *
     * @return void
     */
    public function test_del_contexto_al_endpoint_el_primer_excel_gratis(): void
    {
        $contexto = $this->contexto_de_soporte($this->client)->assertStatus(200);
        $this->assertTrue($contexto->json('ticket.implementacion_contratada.excel_gratis_disponible'), 'La clave nueva dice que el Excel gratis está disponible.');
        $this->assertFalse($contexto->json('ticket.implementacion_contratada.importa_soporte'), 'importa_soporte no cambia.');
        $this->assertTrue($contexto->json('ticket.capabilities.prueba_import'), 'Con el Excel gratis disponible la capacidad de importar de la prueba va en true.');

        $adjunto   = $this->adjuntar_excel($this->ticket);
        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $adjunto->id]);
        $this->assertSame('articulos_para_lucas', $respuesta->json('estado'), 'El endpoint acepta el primer Excel de artículos.');

        $despues = $this->contexto_de_soporte($this->client->fresh())->assertStatus(200);
        $this->assertFalse($despues->json('ticket.implementacion_contratada.excel_gratis_disponible'), 'Gastado: ya no está disponible.');
        $this->assertFalse($despues->json('ticket.capabilities.prueba_import'), 'Gastado: la capacidad vuelve a false.');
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
        $this->assertTrue($bloque['excel_gratis_disponible'], 'Precondición: en prueba, disponible.');

        Client::query()->whereKey($this->client->id)->update(['estado' => 'activo']);
        $bloque = app(\App\Services\ImplementacionContratadaService::class)->bloque_para_soporte($this->client->fresh());

        $this->assertFalse($bloque['excel_gratis_disponible'], 'Fuera de la prueba no hay Excel gratis.');
    }
}
