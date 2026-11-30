<?php

namespace Tests\Feature\ImplementacionContratada;

use App\Models\AdminTask;
use App\Models\Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Misión simulacion-embudo-perfiles, unidad U8b (criterio CA41 del PLAN): el Excel gratis de la prueba es IGUAL en ventas y en
 * Soporte (decisión P4 de la misión: opción A).
 *
 * Martín promete «te importamos gratis un Excel y 30 imágenes», pero la compuerta de importación de Soporte cortaba TODA
 * importación de una prueba sin implementación contratada (`sin_implementacion`). Ahora, en una prueba con implementación `no`:
 *  - el PRIMER Excel de ARTÍCULOS pasa la compuerta y cae en el camino «articulos_para_lucas» (tarea para Lucas); queda fijada la
 *    fecha `clients.prueba_excel_gratis_at` (columna nueva);
 *  - el segundo Excel de artículos, y los de clientes o proveedores, siguen en `sin_implementacion`.
 *
 * Los demás casos de la compuerta (`CompuertaDeImportacionTest`) no cambian: acá sólo se prueba lo nuevo. Los de este archivo
 * arrancan de una prueba sin implementación, como nacen todas las pruebas.
 *
 * Tests de aceptación EN ROJO: hoy la compuerta corta el primer Excel.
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
     * Falla con un mensaje claro si la migración de U8b todavía no existe.
     *
     * @return void
     */
    private function exigir_la_columna(): void
    {
        $this->assertTrue(Schema::hasColumn('clients', 'prueba_excel_gratis_at'), 'Falta la columna clients.prueba_excel_gratis_at (migración de U8b).');
    }

    /**
     * CA41. Prueba sin implementación, primer Excel de artículos: estado `articulos_para_lucas` con su tarea, y la fecha
     * `prueba_excel_gratis_at` queda fijada. Nada sale a la instancia.
     *
     * @return void
     */
    public function test_primer_excel_de_articulos_va_a_lucas(): void
    {
        $this->exigir_la_columna();
        $adjunto = $this->adjuntar_excel($this->ticket);

        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $adjunto->id]);

        $respuesta->assertStatus(200);
        $this->assertSame('articulos_para_lucas', $respuesta->json('estado'), 'El primer Excel de artículos es gratis: va a Lucas.');
        $tarea = AdminTask::query()->findOrFail((int) $respuesta->json('task_id'));
        $this->assertStringContainsString('Importar artículos de', (string) $tarea->title);
        $this->assertNotNull($this->client->fresh()->prueba_excel_gratis_at, 'Queda fijada la fecha del Excel gratis.');
        $this->assertSame(0, $this->pedidos_al_importador(), 'Nada a la instancia: lo importa Lucas.');
    }

    /**
     * CA41. El segundo Excel de artículos de la misma prueba NO es gratis: `sin_implementacion`.
     *
     * @return void
     */
    public function test_segundo_excel_no(): void
    {
        $this->exigir_la_columna();
        $primero = $this->adjuntar_excel($this->ticket, 'soporte/lista-1.xlsx');
        $this->assertSame('articulos_para_lucas', $this->importar_del_ticket($this->ticket, ['attachment_id' => $primero->id])->json('estado'), 'Precondición: el primero fue gratis.');

        $segundo = $this->adjuntar_excel($this->ticket, 'soporte/lista-2.xlsx');
        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $segundo->id]);

        $respuesta->assertStatus(200);
        $this->assertSame('sin_implementacion', $respuesta->json('estado'), 'Un solo Excel gratis por prueba.');
    }

    /**
     * CA41. Un Excel de CLIENTES en la misma prueba sigue en `sin_implementacion` y no gasta el Excel gratis: el de artículos que
     * llega después sí es gratis.
     *
     * @return void
     */
    public function test_clientes_sin_implementacion_no(): void
    {
        $this->exigir_la_columna();
        $clientes = $this->adjuntar_excel($this->ticket, 'soporte/clientes.xlsx');

        $respuesta = $this->importar_del_ticket($this->ticket, ['attachment_id' => $clientes->id, 'model' => 'client']);

        $respuesta->assertStatus(200);
        $this->assertSame('sin_implementacion', $respuesta->json('estado'), 'El Excel gratis es sólo de artículos.');
        $this->assertNull($this->client->fresh()->prueba_excel_gratis_at, 'Un Excel de clientes no gasta el gratis.');

        $articulos = $this->adjuntar_excel($this->ticket, 'soporte/articulos.xlsx');
        $this->assertSame('articulos_para_lucas', $this->importar_del_ticket($this->ticket, ['attachment_id' => $articulos->id])->json('estado'), 'El de artículos, después, sí es gratis.');
    }
}
