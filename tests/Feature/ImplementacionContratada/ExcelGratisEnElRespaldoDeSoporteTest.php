<?php

namespace Tests\Feature\ImplementacionContratada;

use App\Models\Client;
use App\Services\DemoChatAiService;
use App\Services\Prueba\PruebaRespaldoSoporteService;

/**
 * Misión retirar-implementacion-gratis (02/12/2026): el respaldo automático de Soporte y su prompt NO ofrecen ningún Excel gratis a una
 * prueba sin implementación: dicen que cargar sus datos es la implementación (pago único). Con `importa_soporte` true, se lo cargamos.
 */
class ExcelGratisEnElRespaldoDeSoporteTest extends BaseDeLaImplementacion
{
    use ArmadoDeLaImportacion;

    /** @var Client */
    private $client;

    /** @var \App\Models\SupportTicket */
    private $ticket;

    /**
     * Una prueba sin implementación y con su ticket.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        list($this->client) = $this->prueba_con_lead();
        $this->ticket = $this->ticket_del_cliente($this->client);
    }

    /**
     * Los textos del respaldo para el cliente actual.
     *
     * @return array{acuse: string, carga: string, regla: string}
     */
    private function textos(): array
    {
        $servicio = app(PruebaRespaldoSoporteService::class);
        $cliente  = $this->client->fresh();
        $ticket   = $this->ticket->fresh(['client']);
        $gestion  = app(\App\Services\ImplementacionContratadaService::class);

        return [
            'acuse' => $servicio->texto_del_acuse($cliente),
            'carga' => (string) $servicio->respuesta_de_carga_de_archivo($ticket)['contenido'],
            'regla' => DemoChatAiService::regla_de_importar($gestion->importa_soporte($cliente)),
        ];
    }

    /**
     * Sin implementación (02/12/2026) los tres textos ya NO lo ofrecen gratis: dicen que cargar sus datos es la implementación.
     *
     * @return void
     */
    public function test_sin_implementacion_los_textos_no_ofrecen_nada_gratis(): void
    {
        $textos = $this->textos();

        $this->assertStringContainsString('Martín lo mira desde las', $textos['acuse']);
        $this->assertStringNotContainsString('gratis', $textos['acuse']);
        $this->assertStringContainsString('servicio de implementación', $textos['carga']);
        $this->assertStringNotContainsString('gratis', $textos['carga']);
        $this->assertStringNotContainsString('persona del equipo', $textos['carga']);
        $this->assertStringNotContainsString('Lo podés subir vos mismo', $textos['carga'], 'No ofrece la carga por su cuenta.');
        $this->assertStringContainsString('servicio de implementación, que hacemos nosotros con un pago único', $textos['regla']);
        $this->assertStringNotContainsString('UN Excel de artículos gratis', $textos['regla']);
    }

    /**
     * Con el Excel gastado, o con la implementación contratada, los textos quedan como hoy.
     *
     * @return void
     */
    public function test_sin_la_clave_o_con_implementacion_queda_como_hoy(): void
    {
        Client::query()->whereKey($this->client->id)->update(['prueba_excel_gratis_at' => now()]);
        $textos = $this->textos();
        $this->assertStringContainsString('servicio de implementación', $textos['carga']);
        $this->assertStringNotContainsString('Lo podés subir vos mismo', $textos['carga']);
        $this->assertStringContainsString('no prometas cargarlo ni digas que es gratis', $textos['regla']);
        $this->assertStringContainsString('Martín lo mira desde las', $textos['acuse']);

        Client::query()->whereKey($this->client->id)->update(['prueba_excel_gratis_at' => null]);
        $this->fijar_implementacion($this->client, 'mitad', ['gestion'])->assertStatus(200);
        $textos = $this->textos();
        $this->assertStringContainsString('Eso te lo cargamos nosotros', $textos['carga']);
        $this->assertStringContainsString('se lo cargamos', $textos['regla']);
        $this->assertStringContainsString('Martín lo revisa y te lo carga', $textos['acuse']);
    }
}
