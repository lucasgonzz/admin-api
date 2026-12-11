<?php

namespace Tests\Feature\Calificados;

use App\Models\Lead;
use App\Models\LeadCuestionario;
use App\Services\LeadFlujoEntradaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Misión diagnostico-sin-oferta-de-prueba (Lucas, 11/12/2026): el lead que completó el diagnóstico web y después califica chateando no
 * recibe el aviso de la prueba gratuita sino «Te vamos a escribir por WhatsApp lo antes posible para ver tu caso.».
 */
class AvisoConDiagnosticoWebTest extends TestCase
{
    use DatabaseTransactions;
    use BaseDeCalificados;

    /** El aviso, textual. */
    const AVISO = 'Te vamos a escribir por WhatsApp lo antes posible para ver tu caso.';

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
     * Lead `contactado` con una fila del diagnóstico web.
     *
     * @param string $resultado `tibio` o `descalificado`.
     *
     * @return Lead
     */
    private function lead_con_diagnostico(string $resultado = 'tibio'): Lead
    {
        $lead = $this->lead_con_la_bienvenida('contactado');
        LeadCuestionario::create([
            'uuid'       => (string) Str::uuid(),
            'lead_id'    => (int) $lead->id,
            'version'    => 'v1',
            'respuestas' => [],
            'resultado'  => $resultado,
            'nombre'     => 'Raúl Benítez',
            'negocio'    => 'Ferretería Benítez',
            'telefono'   => (string) $lead->phone,
            'ensayo'     => false,
        ]);

        return $lead;
    }

    /**
     * El mensaje que sale de un turno en el que el lead califica.
     *
     * @param Lead   $lead
     * @param string $texto     Lo que escribió Martín.
     * @param array  $calificado Cambios al objeto `calificado`.
     *
     * @return string
     */
    private function mensaje_al_calificar(Lead $lead, string $texto = 'Buenísimo, con eso controlás el stock.', array $calificado = []): string
    {
        $paquete = LeadFlujoEntradaService::completar_paquete($lead, $this->paquete_de_calificado($calificado, [], $texto), false);

        return (string) $paquete['mensaje_sugerido'];
    }

    /**
     * @return void
     */
    public function test_con_diagnostico_el_aviso_no_habla_de_la_prueba(): void
    {
        $mensaje = $this->mensaje_al_calificar($this->lead_con_diagnostico());

        $this->assertSame("Buenísimo, con eso controlás el stock.\n---\n" . self::AVISO, $mensaje);
    }

    /**
     * La promesa de contacto que haya escrito Martín (con la prueba, o ya con la frase nueva) se reemplaza: sale un solo aviso.
     *
     * @return void
     */
    public function test_con_diagnostico_la_promesa_de_martin_se_reemplaza_por_un_solo_aviso(): void
    {
        $con_prueba = 'Te vamos a contactar lo antes posible para pasarte el acceso a una prueba gratuita.';
        foreach ([$con_prueba, self::AVISO] as $promesa) {
            $mensaje = $this->mensaje_al_calificar($this->lead_con_diagnostico(), "Buenísimo.\n---\n" . $promesa);

            $this->assertSame("Buenísimo.\n---\n" . self::AVISO, $mensaje);
        }

        $this->assertSame(self::AVISO, $this->mensaje_al_calificar($this->lead_con_diagnostico(), $con_prueba), 'Sin relleno si sólo había promesa.');
    }

    /**
     * @return void
     */
    public function test_con_diagnostico_el_aviso_de_la_demo_no_cambia(): void
    {
        $mensaje = $this->mensaje_al_calificar($this->lead_con_diagnostico(), 'Dale.', ['pidio_demo' => true]);

        $this->assertStringEndsWith("\n---\n" . self::$AVISO_DEMO, $mensaje);
    }

    /**
     * @return void
     */
    public function test_un_diagnostico_descalificado_conserva_el_aviso_de_la_prueba(): void
    {
        $mensaje = $this->mensaje_al_calificar($this->lead_con_diagnostico('descalificado'));

        $this->assertStringEndsWith("\n---\n" . self::$AVISO_PRUEBA, $mensaje);
    }

    /**
     * Sin calificar, la frase nueva escrita por Martín se saca como cualquier promesa de contacto.
     *
     * @return void
     */
    public function test_sin_calificar_la_frase_nueva_se_saca(): void
    {
        $mensaje = $this->mensaje_al_calificar($this->lead_con_diagnostico(), "Entiendo.\n---\n" . self::AVISO, ['plazo_semanas' => 20]);

        $this->assertSame('Entiendo.', $mensaje);
    }
}
