<?php

namespace Tests\Feature;

use App\Models\AgentImplementation;
use App\Models\PruebaEncuesta;
use App\Services\AsistenteDemoLeadService;
use App\Services\Prueba\PruebaCorreoService;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Misión nombres-agente-personal-whatsapp (11/12/2026): los paquetes de agentes se nombran
 * «agente personal» (lo usa el equipo del negocio) y «agente de WhatsApp» (atiende a los clientes e incluye
 * al personal). Estos tests fijan los textos que ve un cliente, un lead o un agente de IA; los identificadores
 * (`paquete: whatsapp|personal`; `full` y `lite` quedan sólo como alias de entrada) se fijan en
 * ClavesDePaqueteDeAgentesTest.
 */
class NombresDelAgentePersonalYDeWhatsappTest extends TestCase
{
    /**
     * Los pasos del correo de la prueba hablan del agente personal, no del asistente.
     *
     * @return void
     */
    public function test_el_correo_del_paso_agente_de_la_prueba_dice_agente_personal(): void
    {
        $paso = PruebaCorreoService::PASOS['agente'];

        $this->assertSame('Probá tu agente personal', $paso['asunto']);
        $this->assertSame('Hablá con tu agente personal', $paso['titulo']);
        $this->assertStringContainsString('preguntale a tu Agente personal', $paso['texto']);
        $this->assertStringNotContainsString('sistente', $paso['asunto'] . $paso['titulo'] . $paso['texto']);
    }

    /**
     * La pregunta de la encuesta de fin de prueba nombra al agente personal.
     *
     * @return void
     */
    public function test_la_encuesta_pregunta_por_el_agente_personal(): void
    {
        $preguntas = (new ReflectionClassConstant(PruebaEncuesta::class, 'PREGUNTAS'))->getValue();

        $this->assertStringContainsString('tu Agente personal', $preguntas['probo_agentes']);
        $this->assertStringNotContainsString('sistente personal', $preguntas['probo_agentes']);
    }

    /**
     * Las etiquetas visibles de la entrega (no las claves) dicen agente personal.
     *
     * @return void
     */
    public function test_las_etiquetas_de_la_entrega_personal_dicen_agente_personal(): void
    {
        $hitos_onboarding = AgentImplementation::ENTREGA_PERSONAL['onboarding']['hitos'];
        $hitos_whatsapp   = AgentImplementation::ENTREGA_PERSONAL['whatsapp']['hitos'];

        $this->assertSame('Agente personal disponible en el sistema', $hitos_onboarding['acceso_sistema_verificado']);
        $this->assertSame('Agente personal por WhatsApp activo', $hitos_whatsapp['asistente_whatsapp_activo']);
        // La clave interna no se renombra.
        $this->assertArrayHasKey('asistente_whatsapp_activo', $hitos_whatsapp);
    }

    /**
     * El texto por defecto que recibe el lead sin turno nombra al agente personal.
     *
     * @return void
     */
    public function test_el_texto_por_defecto_del_lead_sin_turno_dice_agente_personal(): void
    {
        $texto = (new ReflectionClassConstant(AsistenteDemoLeadService::class, 'DEFAULT_TEXTO_SIN_TURNO'))->getValue();

        $this->assertStringContainsString('es el agente personal de ComercioCity', $texto);
        $this->assertStringNotContainsString('asistente', $texto);
    }

    /**
     * El catálogo que lee Claude aclara qué es cada paquete y ya no habla de Full, Lite ni asistente personal
     * en las entradas de implementaciones de agentes. El parámetro es `paquete: whatsapp|personal`.
     *
     * @return void
     */
    public function test_el_catalogo_de_agentes_aclara_los_paquetes_con_los_nombres_nuevos(): void
    {
        $claves = [
            'GET api/claude/agent-implementations/{id}',
            'POST api/claude/agent-implementations',
            'PATCH api/claude/agent-implementations/{id}',
            'POST api/claude/agent-implementations/{id}/stages/{n}',
        ];
        $alta = config('claude_catalog.endpoints.POST api/claude/agent-implementations');
        $paquete = null;
        foreach ($alta['parametros'] as $parametro) {
            if ($parametro['nombre'] === 'paquete') {
                $paquete = $parametro;
            }
        }

        $this->assertNotNull($paquete, 'El parámetro paquete tiene que seguir existiendo.');
        $this->assertStringContainsString('in:whatsapp,personal', $paquete['validacion']);
        $this->assertStringContainsString('whatsapp = agente de WhatsApp, personal = agente personal', $paquete['que_es']);

        foreach ($claves as $clave) {
            $texto = json_encode(config('claude_catalog.endpoints.' . $clave), JSON_UNESCAPED_UNICODE);
            $texto = str_replace(['whatsapp|personal', 'whatsapp,personal', 'paquete_personal', 'whatsapp = agente de WhatsApp, personal = agente personal'], '', $texto);
            $this->assertSame(0, preg_match('/\b(Lite|Full)\b/', $texto), $clave . ' todavía dice Lite/Full.');
            $this->assertStringNotContainsStringIgnoringCase('asistente personal', $texto, $clave);
        }
    }
}
