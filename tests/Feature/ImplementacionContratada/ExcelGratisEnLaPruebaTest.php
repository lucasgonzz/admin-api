<?php

namespace Tests\Feature\ImplementacionContratada;

use App\Models\AdminTask;
use App\Models\Client;
use Illuminate\Support\Facades\Http;

/**
 * Misión retirar-implementacion-gratis (02/12/2026): ya NO hay Excel gratis en la prueba. Reemplaza a los tests de la unidad U8b de
 * simulacion-embudo-perfiles, que afirmaban lo contrario.
 *
 * En una prueba con implementación `no` la compuerta de importación aplica SIEMPRE: el primer Excel de artículos también es
 * `sin_implementacion`, no crea tarea para Lucas, no fija `prueba_excel_gratis_at` y no sale a la instancia. Lo que sí sigue igual:
 * quien contrató la implementación (`mitad`) conserva su camino «articulos_para_lucas».
 */
class ExcelGratisEnLaPruebaTest extends BaseDeLaImplementacion
{
    use ArmadoDeLaImportacion;

    /** @var Client */
    private $client;

    /** @var \App\Models\SupportTicket */
    private $ticket;

    /**
     * Una prueba sin implementación (`no`) con ticket abierto y el importador de la instancia simulado.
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
     * El primer Excel de artículos de una prueba sin implementación NO es gratis: `sin_implementacion`, sin tarea para Lucas, sin
     * fecha de Excel gratis y nada a la instancia.
     *
     * @return void
     */
    public function test_primer_excel_de_articulos_ya_no_es_gratis(): void
    {
        $tareas_antes = AdminTask::query()->count();
        $adjunto = $this->adjuntar_excel($this->ticket);

        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $adjunto->id]);

        $respuesta->assertStatus(200);
        $this->assertSame('sin_implementacion', $respuesta->json('estado'), 'La compuerta aplica también al primer Excel.');
        $this->assertSame($tareas_antes, AdminTask::query()->count(), 'No se crea ninguna tarea de importar artículos para Lucas.');
        $this->assertNull($this->client->fresh()->prueba_excel_gratis_at, 'Nada fija la fecha del Excel gratis.');
        $this->assertSame(0, $this->pedidos_al_importador(), 'Nada sale a la instancia.');
    }

    /**
     * Un segundo Excel (y los reintentos del mismo adjunto) tampoco pasan: el estado es el mismo `sin_implementacion` siempre.
     *
     * @return void
     */
    public function test_ningun_excel_de_la_prueba_pasa_ni_reenviado(): void
    {
        $primero = $this->adjuntar_excel($this->ticket, 'soporte/lista-1.xlsx');
        $this->assertSame('sin_implementacion', $this->importar_del_ticket($this->ticket, ['attachment_id' => $primero->id])->json('estado'));
        $this->assertSame('sin_implementacion', $this->importar_del_ticket($this->ticket, ['attachment_id' => $primero->id])->json('estado'), 'El reintento del mismo adjunto sigue cortado.');

        $segundo = $this->adjuntar_excel($this->ticket, 'soporte/lista-2.xlsx');
        $this->assertSame('sin_implementacion', $this->importar_del_ticket($this->ticket, ['attachment_id' => $segundo->id])->json('estado'));
        $this->assertSame(0, $this->pedidos_al_importador());
    }

    /**
     * Una prueba con la fecha vieja `prueba_excel_gratis_at` (de antes de la política) no cambia nada: la columna ya no otorga ni
     * reconoce un adjunto como «el gratis».
     *
     * @return void
     */
    public function test_la_fecha_vieja_del_excel_gratis_no_otorga_nada(): void
    {
        Client::query()->whereKey($this->client->id)->update(['prueba_excel_gratis_at' => now()->subDays(2)]);
        $adjunto = $this->adjuntar_excel($this->ticket, 'soporte/viejo.xlsx');

        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $adjunto->id]);

        $this->assertSame('sin_implementacion', $respuesta->json('estado'));
        $this->assertSame(0, AdminTask::query()->where('created_via', 'impl_articulos')->count());
    }

    /**
     * Un Excel de CLIENTES sigue en `sin_implementacion`, como siempre.
     *
     * @return void
     */
    public function test_clientes_sin_implementacion_no(): void
    {
        $clientes = $this->adjuntar_excel($this->ticket, 'soporte/clientes.xlsx');

        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $clientes->id, 'model' => 'client']);

        $respuesta->assertStatus(200);
        $this->assertSame('sin_implementacion', $respuesta->json('estado'));
        $this->assertNull($this->client->fresh()->prueba_excel_gratis_at);
    }

    /**
     * Quien contrató la implementación (`mitad`) conserva su camino: el Excel de artículos va a Lucas por la implementación pagada.
     *
     * @return void
     */
    public function test_con_la_implementacion_contratada_el_excel_va_a_lucas(): void
    {
        $this->fijar_implementacion($this->client, 'mitad', ['gestion'])->assertStatus(200);
        $adjunto = $this->adjuntar_excel($this->ticket, 'soporte/contratada.xlsx');

        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $adjunto->id]);

        $respuesta->assertStatus(200);
        $this->assertSame('articulos_para_lucas', $respuesta->json('estado'));
        $this->assertNull($this->client->fresh()->prueba_excel_gratis_at, 'Es la implementación, no el Excel gratis.');
        $this->assertSame(0, $this->pedidos_al_importador());
    }
}
