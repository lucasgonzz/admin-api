<?php

namespace Tests\Feature\SeguimientoContextual;

use App\Models\Client;
use App\Models\FollowupTemplate;
use App\Models\ImplementationFollowup;
use App\Models\Lead;
use App\Models\PruebaWhatsappEnvio;
use App\Services\Prueba\PruebaVpsService;
use App\Services\PruebaPlantillasService;
use App\Services\PruebaWhatsappService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\ImplementacionContratada\BaseDeLaImplementacion;
use Tests\Fakes\PruebaVpsServiceFake;

/**
 * Alcance 2 de la misión `seguimiento-implementacion-contextual` (CA6): el empujón genérico de la prueba
 * (`prueba:empujar`, también el recordatorio de archivos) NO sale si el cliente ya tiene seguimiento contextual o si el
 * equipo o el cliente hablaron en los últimos 2 días hábiles por la implementación.
 *
 * Hoy fallan (a) y (b): `empujar()` no mira ni el seguimiento ni los mensajes de la implementación. (c) y (d) son
 * controles de caracterización: nacen verdes y protegen lo que el empujón sigue haciendo cuando no hay nada que
 * evitar.
 *
 * Mismo andamiaje que `RecordatorioDeArchivosTest` y `EmpujonesDiariosTest` (prueba gratuita con el envío a Meta
 * espiado y nada contra la red).
 */
class SinEmpujonGenericoDuplicadoTest extends BaseDeLaImplementacion
{
    use ArmadoDelSeguimientoContextual;

    /** @var \App\Services\WhatsappSendService El espía de los envíos. */
    private $espia;

    /**
     * Sin colas ni mails, VPS falso, WhatsApp configurado, un closer y el espía de plantillas.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Mail::fake();
        $this->app->instance(PruebaVpsService::class, new PruebaVpsServiceFake());
        $this->crear_config_whatsapp();
        $this->admin(true);
        $this->espia = $this->espiar_sender();
    }

    /**
     * @return array<string, string>
     */
    protected function cabeceras_de_claude(): array
    {
        return $this->headers_de_claude();
    }

    /**
     * Una prueba en curso con su lead, la bienvenida ya enviada y todas las plantillas de la prueba aprobadas.
     *
     * @param bool $pausada true: el dueño pagó la mitad de la implementación (la prueba se pausa y sólo corre el
     *                      recordatorio de archivos).
     *
     * @return array{0: Client, 1: Lead}
     */
    private function negocio_en_prueba(bool $pausada): array
    {
        $this->plantillas_de_la_prueba(true);
        FollowupTemplate::create([
            'template_name' => PruebaPlantillasService::ARCHIVOS_RECORDATORIO, 'estado' => PruebaPlantillasService::ESTADO, 'dia_numero' => 1,
            'body_template' => 'Hola {{1}}, ¿cómo vas con los archivos para tu implementación?', 'language_code' => 'es_AR',
            'activa' => true, 'meta_status' => 'APPROVED', 'meta_category' => 'UTILITY', 'uso' => 'Recordatorio de archivos (test).',
            'solo_si_ingreso_confirmado' => false, 'no_marca_error_de_entrega' => false,
        ]);

        [$client, $lead] = $this->prueba_con_lead('+5493415550697');
        PruebaWhatsappEnvio::create([
            'client_id' => $client->id, 'lead_id' => $lead->id, 'plantilla' => PruebaPlantillasService::BIENVENIDA, 'hito' => null,
            'estado' => PruebaWhatsappEnvio::ESTADO_ENVIADO, 'dia' => '2026-11-20', 'enviado_at' => Carbon::parse('2026-11-20 11:00', self::$ZONA_DEL_CASO),
        ]);

        if ($pausada) {
            $this->fijar_implementacion($client, 'mitad', ['gestion'])->assertStatus(200);
        }

        return [$client->fresh(), $lead];
    }

    /**
     * Cuántas plantillas de un nombre salieron en total por el espía.
     *
     * @param string $plantilla El nombre.
     *
     * @return int
     */
    private function plantillas_enviadas(string $plantilla): int
    {
        $cantidad = 0;
        foreach ($this->espia->plantillas as $envio) {
            if ($envio['template_name'] === $plantilla) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /**
     * CA6 (a). Con un seguimiento contextual `activo`, `pausado` o `frenado`, el empujón de la prueba no sale: resultado
     * `seguimiento_contextual`, ningún envío al negocio y ninguna fila nueva en `prueba_whatsapp_envios`.
     *
     * @return void
     */
    public function test_con_seguimiento_no_sale_el_empujon(): void
    {
        [$client, $lead] = $this->negocio_en_prueba(false);
        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response($this->estado_de_la_instancia(['ingreso', 'importo']), 200)]);
        $implementation = $this->implementacion_sintetica($client, 3, 'manual');
        $filas_antes    = PruebaWhatsappEnvio::where('client_id', $client->id)->count();

        $seguimiento = $this->seguimiento_sintetico($client, $implementation, ['next_due_at' => now()->addDay()]);

        foreach ([ImplementationFollowup::STATUS_ACTIVO, ImplementationFollowup::STATUS_PAUSADO, ImplementationFollowup::STATUS_FRENADO] as $estado) {
            $seguimiento->status = $estado;
            $seguimiento->save();

            $resultado = app(PruebaWhatsappService::class)->empujar($client, $lead);

            $this->assertSame('seguimiento_contextual', $resultado['estado'], 'Con el seguimiento ' . $estado . ' salió el empujón genérico: ' . $resultado['estado']);
            $this->assertCount(0, $this->espia->plantillas, 'Salió una plantilla con el seguimiento ' . $estado . '.');
            $this->assertCount(0, $this->espia->textos);
            $this->assertSame($filas_antes, PruebaWhatsappEnvio::where('client_id', $client->id)->count(), 'Quedó una fila de envío con el seguimiento ' . $estado . '.');
        }
    }

    /**
     * CA6 (b). Prueba pausada con implementación en curso, día 3 del recordatorio de archivos y un saliente del equipo
     * por la implementación AYER: no sale el recordatorio (resultado `contacto_reciente`).
     *
     * @return void
     */
    public function test_con_contacto_reciente_no_sale_el_recordatorio(): void
    {
        [$client, $lead] = $this->negocio_en_prueba(true);
        $implementation  = $this->implementacion_sintetica($client, 3, 'manual');

        /* Jueves 26/11 a las 13:00: día 3 desde el pago (23/11). El equipo escribió ayer a las 15:00. */
        $this->clavar_el_reloj('2026-11-26 13:00:00');
        $this->mensaje_de_implementacion($implementation, 'outbound', Carbon::parse('2026-11-25 15:00:00', self::$ZONA_DEL_CASO), 'Te escribí por WhatsApp Web por los archivos.');

        $resultado = app(PruebaWhatsappService::class)->empujar($client, $lead);

        $this->assertSame('contacto_reciente', $resultado['estado'], 'El recordatorio salió pese al contacto de ayer: ' . $resultado['estado']);
        $this->assertSame(0, $this->plantillas_enviadas(PruebaPlantillasService::ARCHIVOS_RECORDATORIO));
    }

    /**
     * CA6 (c, control). El mismo cliente, sin seguimiento y sin contacto reciente (el último saliente es de hace seis
     * días), recibe el recordatorio de archivos como hoy.
     *
     * @return void
     */
    public function test_sin_seguimiento_ni_contacto_sale_como_hoy(): void
    {
        [$client, $lead] = $this->negocio_en_prueba(true);
        $implementation  = $this->implementacion_sintetica($client, 3, 'manual');

        $this->clavar_el_reloj('2026-11-26 13:00:00');
        $this->mensaje_de_implementacion($implementation, 'outbound', Carbon::parse('2026-11-20 15:00:00', self::$ZONA_DEL_CASO), 'Un saludo de la semana pasada.');

        app(PruebaWhatsappService::class)->empujar($client, $lead);

        $this->assertSame(1, $this->plantillas_enviadas(PruebaPlantillasService::ARCHIVOS_RECORDATORIO));
    }

    /**
     * CA6 (d, control). Un cliente en prueba SIN implementación recibe el paso de la prueba como hoy.
     *
     * @return void
     */
    public function test_prueba_sin_implementacion_sigue_igual(): void
    {
        [$client, $lead] = $this->negocio_en_prueba(false);
        /* Superado por la ampliación del 1/12/2026 (CA19 c): con la importación hecha pedir «cargá un artículo» está superado, así que el
           control del paso se prueba con `articulo_creado` también hecho y el paso que sale es el siguiente, la venta. */
        $this->fakear_http(['*/admin-sync/prueba/estado' => Http::response($this->estado_de_la_instancia(['ingreso', 'importo', 'articulo_creado']), 200)]);

        $resultado = app(PruebaWhatsappService::class)->empujar($client, $lead);

        $this->assertSame('enviado', $resultado['estado'], (string) $resultado['detalle']);
        $this->assertSame(1, $this->plantillas_enviadas('cc_prueba_paso_venta'));
    }
}
