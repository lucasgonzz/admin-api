<?php

namespace Tests\Feature\Calificados;

use App\Models\AdminTask;
use App\Models\LeadMessage;
use App\Models\LeadMessageAttachment;
use App\Services\LeadFlujoEntradaService;
use App\Services\LeadOfertaDePruebaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Martín ya no pasa el link de la prueba ni propone reuniones (misión embudo-prueba-y-reunion-lucas, ronda 2; criterios CA7 y CA8; §2.2).
 *
 * Lo pedido por Lucas (3/12/2026): «La reunión me encargo yo de agendarla». Martín califica; cuando el lead cumple los tres criterios le dice
 * que lo vamos a contactar para pasarle el acceso a la prueba (o a la demo) y Lucas lo trabaja a mano desde el pipeline. Por eso el bloque
 * que lee Martín deja de traer el link y la reunión, y las guardas sacan del paquete cualquier link, `link_enviado` o `reunion_lucas`.
 *
 * Hoy están EN ROJO: el bloque de la ronda 1 trae el link, `link_enviado` y la sección «REUNIÓN CON LUCAS», y las guardas aplican la reunión.
 */
class SinLinkNiReunionTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->preparar_calificados(true);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->desarmar_pyr();

        parent::tearDown();
    }

    /**
     * CA7. Para `nuevo`, `contactado`, `calificado` y `en_pausa` el bloque dice qué es un lead calificado (al menos 1 empleado, 1 problema,
     * 1 a 6 semanas), cómo devolverlo (`calificado`, `plazo_semanas`, `pidio_demo`) y NO trae el link de la prueba, `reunion_lucas`,
     * «REUNIÓN CON» ni a Juan.
     *
     * @return void
     */
    public function test_bloque_con_tres_criterios_sin_link_ni_reunion(): void
    {
        foreach (['nuevo', 'contactado', 'calificado', 'en_pausa'] as $estado) {
            $lead   = $this->lead_con_la_bienvenida($estado);
            $bloque = LeadFlujoEntradaService::bloque_para_el_agente($lead);

            $this->assertTextoContiene('PRUEBA Y REUNIÓN', $bloque, "«{$estado}»: sigue siendo el bloque PRUEBA Y REUNIÓN.");
            $this->assertTextoContieneSinMayusculas('al menos 1 empleado', $bloque, "«{$estado}»: primer criterio.");
            $this->assertTextoContieneSinMayusculas('1 a 6 semanas', $bloque, "«{$estado}»: tercer criterio.");
            $this->assertTextoContiene('"calificado"', $bloque, "«{$estado}»: le dice qué estado devolver.");
            $this->assertTextoContiene('plazo_semanas', $bloque, "«{$estado}»: el plazo en semanas.");
            $this->assertTextoContiene('pidio_demo', $bloque, "«{$estado}»: si pidió la demo.");
            $this->assertTextoNoContiene(LeadOfertaDePruebaService::link(), $bloque, "«{$estado}»: sin el link de la prueba.");
            $this->assertTextoNoContiene('reunion_lucas', $bloque, "«{$estado}»: sin la clave de la reunión.");
            $this->assertTextoNoContiene('REUNIÓN CON', $bloque, "«{$estado}»: sin la sección de la reunión.");
            $this->assertTextoNoContiene('Juan', $bloque, "«{$estado}»: sin Juan.");
        }
    }

    /**
     * CA7. Un lead en `link_enviado` (recibió el link antes): el bloque le dice que no se lo reenvíe, sin la reunión.
     *
     * @return void
     */
    public function test_bloque_link_enviado(): void
    {
        $lead   = $this->lead_con_la_bienvenida('link_enviado');
        $bloque = LeadFlujoEntradaService::bloque_para_el_agente($lead);

        $this->assertTextoContieneSinMayusculas('no se lo reenvíes', $bloque, 'Ya recibió el link: no se lo reenvíes.');
        $this->assertTextoNoContiene(LeadOfertaDePruebaService::link(), $bloque, 'Y el bloque no trae el link.');
        $this->assertTextoNoContiene('REUNIÓN CON', $bloque, 'Sin la sección de la reunión.');
        $this->assertTextoNoContiene('reunion_lucas', $bloque);
        $this->assertTextoNoContiene('Juan', $bloque);
    }

    /**
     * CA7. Un lead que ya fue calificado (la ficha tiene `calificado_at`): variante corta, «no repitas el aviso».
     *
     * @return void
     */
    public function test_bloque_ya_calificado(): void
    {
        $lead                = $this->lead_con_la_bienvenida('calificado');
        $lead->ficha_vendedor = ['calificado_at' => '2026-12-01T10:00:00-03:00', 'dolor' => 'stock', 'plazo_semanas' => 2];
        $lead->save();

        $bloque = LeadFlujoEntradaService::bloque_para_el_agente($lead->fresh());

        $this->assertTextoContieneSinMayusculas('no repitas el aviso', $bloque, 'Ya le avisaste que lo contactamos.');
        $this->assertTextoContiene('pidio_demo', $bloque, 'Si ahora pide la demo, la devuelve.');
        $this->assertTextoNoContiene('REUNIÓN CON', $bloque);
        $this->assertTextoNoContiene(LeadOfertaDePruebaService::link(), $bloque);
    }

    /**
     * CA7. Un lead que ya tiene su prueba: el bloque no trae la sección de la reunión (ni en el pool sin lugar).
     *
     * @return void
     */
    public function test_bloque_con_prueba_sin_reunion(): void
    {
        $lead = $this->lead_con_la_bienvenida('prueba_activa');

        $bloque = LeadFlujoEntradaService::bloque_para_el_agente($lead);

        $this->assertTextoNoContiene('REUNIÓN CON', $bloque, 'El lead con prueba no recibe la sección de la reunión.');
        $this->assertTextoNoContiene('reunion_lucas', $bloque);
    }

    /**
     * CA8. Un paquete con `reunion_lucas` (día y franja) se descarta: la clave sale del paquete, no se crea ninguna tarea de la reunión y no
     * sale ningún pedido a Google.
     *
     * @return void
     */
    public function test_reunion_lucas_se_descarta_sin_google(): void
    {
        $this->crear_a_lucas_para_la_reunion(true);
        $this->fakear_google();
        $lead = $this->lead_con_la_bienvenida('contactado');

        $this->turno($lead, $this->paquete_ia('Dale, coordinamos.', 'contactado', 'conversacional', [], ['reunion_lucas' => ['dia' => 'jueves', 'franja' => 'tarde']]));

        $this->assertSame(0, AdminTask::query()->where('lead_id', $lead->id)->where('created_via', 'reunion_lucas')->count(), 'Ninguna tarea de la reunión.');
        $this->assertSame([], $this->llamadas_a_google(), 'Ningún pedido a Google.');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_ia('Dale, coordinamos.', 'contactado', 'conversacional', [], ['reunion_lucas' => ['dia' => 'jueves', 'franja' => 'tarde']]), false);
        $this->assertArrayNotHasKey('reunion_lucas', $paquete, 'La clave sale del paquete.');
        $this->assertStringContainsString('reunión', mb_strtolower((string) $paquete['razonamiento']), 'Y queda la nota en el razonamiento.');
    }

    /**
     * CA8. `estado_sugerido: link_enviado` de un lead `contactado` se descarta: queda `contactado` (en este modo Martín no pasa el link).
     *
     * @return void
     */
    public function test_link_enviado_sugerido_se_descarta(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_ia('Mirá, probalo.', 'link_enviado'), false);

        $this->assertSame('contactado', $paquete['estado_sugerido'], 'El estado queda como estaba.');
    }

    /**
     * CA8. Un link de la prueba en el mensaje se saca: «Probalo acá: <link>» + «¿Qué vendés?» deja sólo «¿Qué vendés?».
     *
     * @return void
     */
    public function test_link_en_el_mensaje_se_saca(): void
    {
        $lead = $this->lead_con_la_bienvenida('contactado');

        $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_ia("Probalo acá: " . LeadOfertaDePruebaService::link() . "\n---\n¿Qué vendés?", 'contactado'), false);

        $mensaje = (string) $paquete['mensaje_sugerido'];
        $this->assertStringNotContainsString(LeadOfertaDePruebaService::link(), $mensaje, 'El link no sale.');
        $this->assertStringContainsString('¿Qué vendés?', $mensaje, 'Lo demás queda.');
    }

    /**
     * CA8. Un lead que mandó una planilla ya no recibe el link agregado al mensaje (lo agregaba la ronda 8 del flujo).
     *
     * @return void
     */
    public function test_planilla_no_agrega_el_link(): void
    {
        $lead    = $this->lead_con_la_bienvenida('contactado');
        $mensaje = LeadMessage::query()->where('lead_id', $lead->id)->where('sender', 'lead')->orderByDesc('id')->first();
        LeadMessageAttachment::create(['lead_message_id' => $mensaje->id, 'path' => 'adjuntos/articulos.xlsx', 'original_filename' => 'articulos.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);

        $paquete = LeadFlujoEntradaService::completar_paquete($lead->fresh(), $this->paquete_ia('Recibí tu planilla, la miramos.', 'contactado'), false);

        $this->assertStringNotContainsString(LeadOfertaDePruebaService::link(), (string) $paquete['mensaje_sugerido'], 'No se le agrega el link.');
    }
}
