<?php

namespace Tests\Feature\DiagnosticoWhatsapp;

use App\Services\Diagnostico\DiagnosticoSugerenciaPrompt;
use App\Services\PreciosVigentesSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Misión diagnostico-martin-seguimiento (13/12/2026), parte «Martín»: para el lead del diagnóstico web todo lo que sale del número de Lucas lo
 * firma Martín (aunque Lucas lo revise o lo mande a mano), y el norte de las sugerencias es dejar agendada la videollamada con Lucas con todos los
 * que deciden. Cubre los CA2 a CA6 del PLAN (el CA1 vive en `BurbujasDelPrimerContactoTest` y `PrimerContactoProgramacionTest`).
 *
 * 🔴 Hoy están EN ROJO: el prompt sigue diciendo «Sos Lucas», rotula los turnos `Lucas:` sin fecha y no tiene la advertencia `se_presenta_como_lucas`.
 */
class MartinEnElDiagnosticoTest extends BaseDeDiagnosticoWhatsapp
{
    /** @var \App\Models\LeadCuestionario Diagnóstico de José (teléfono `TEL_CLIENTE`). */
    private $cuestionario;

    /**
     * Un diagnóstico de José, el push simulado y DeepSeek contestando una respuesta cualquiera.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->cuestionario = $this->crear_cuestionario(['telefono' => self::TEL_CLIENTE]);
        $this->espiar_push();
        $this->fakear_http($this->stub_de_deepseek(['burbujas' => ['Hola José, qué tal'], 'razonamiento' => 'Saludo.']));
    }

    /**
     * Siembra una charla corta (con fechas conocidas, el reloj es sábado 12/12/2026 10:00) y corre el comando que arma la sugerencia automática.
     *
     * @return string Todo el texto que viajó a DeepSeek (system + mensajes).
     */
    private function texto_enviado_a_la_ia(): string
    {
        $chat = self::TEL_CLIENTE;
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'in', 'cuerpo' => 'Hola. Quisiera un control de stock eficiente', 'sent_at' => $this->a_las('2026-12-12 09:50:00')]);
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'out', 'origen' => 'business_app', 'cuerpo' => 'Hola José! Cómo estás', 'sent_at' => $this->a_las('2026-12-12 09:52:00')]);
        $this->sembrar_mensaje(['chat_telefono' => $chat, 'direccion' => 'in', 'cuerpo' => 'Bien, ¿cuánto sale?', 'sent_at' => $this->a_las('2026-12-12 09:57:00')]);

        Artisan::call('diagnostico:sugerir-respuestas');

        $pedidos = $this->pedidos_a_deepseek();
        $this->assertNotEmpty($pedidos, 'Salió una llamada a DeepSeek.');

        return $this->texto_del_pedido($pedidos[0]);
    }

    /**
     * Esperado de CA2: el `system` presenta a Martín coordinando la agenda de Lucas y ya no tiene nada de «Sos Lucas».
     *
     * @return void
     */
    public function test_la_identidad_es_martin(): void
    {
        $texto = $this->texto_enviado_a_la_ia();

        foreach (['Sos Martín', 'coordinás la agenda de Lucas González', 'videollamada con Lucas', 'Nunca digas que sos Lucas ni firmes como Lucas', 'Habla Martín de ComercioCity'] as $debe) {
            $this->assertStringContainsString($debe, $texto, 'Falta en el sistema: ' . $debe);
        }
        foreach (['Sos Lucas', 'acá sos Lucas', 'Habla Lucas'] as $no_debe) {
            $this->assertStringNotContainsString($no_debe, $texto, 'No puede quedar en el sistema: ' . $no_debe);
        }
        $this->assertDoesNotMatchRegularExpression('/^Lucas: /mu', $texto, 'Ningún turno de ejemplo ni del chat va rotulado Lucas.');
    }

    /**
     * Esperado de CA3: cada mensaje del chat va como turno con día, fecha y hora ART, y el cierre pide la respuesta de Martín.
     *
     * @return void
     */
    public function test_los_turnos_llevan_fecha_y_martin(): void
    {
        $texto = $this->texto_enviado_a_la_ia();

        $this->assertStringContainsString('[sábado 12/12 09:52] Martín: Hola José! Cómo estás', $texto);
        $this->assertStringContainsString('[sábado 12/12 09:50] Cliente: Hola. Quisiera un control de stock eficiente', $texto);
        $this->assertStringContainsString('Escribí la próxima respuesta de Martín', $texto);
    }

    /**
     * Esperado de CA4: una burbuja que se presenta o firma como Lucas dispara `se_presenta_como_lucas`; hablar de Lucas en tercera persona no. Y una
     * sugerencia automática cuya IA dijo «Habla Lucas…» queda `lista` con la advertencia guardada.
     *
     * @return void
     */
    public function test_advertencia_si_se_presenta_como_lucas(): void
    {
        $prompt = app(DiagnosticoSugerenciaPrompt::class);
        $codigos = function (array $burbujas) use ($prompt) {
            return array_column($prompt->advertencias($burbujas), 'codigo');
        };

        $this->assertContains('se_presenta_como_lucas', $codigos(['Hola José, soy Lucas de ComercioCity']));
        $this->assertContains('se_presenta_como_lucas', $codigos(['Dale, nos vemos', 'Abrazo, Lucas']));
        $this->assertNotContains('se_presenta_como_lucas', $codigos(['En la reunión con Lucas te muestra el stock']));

        /* La automática: la IA se presenta como Lucas y la advertencia queda en la fila. */
        $this->fakear_http($this->stub_de_deepseek(['burbujas' => ['Hola José', 'Habla Lucas de ComercioCity'], 'razonamiento' => 'Saludo.']));
        $this->sembrar_mensaje(['chat_telefono' => self::TEL_CLIENTE, 'direccion' => 'in', 'cuerpo' => 'Hola', 'sent_at' => Carbon::now()->subSeconds(150)]);
        Artisan::call('diagnostico:sugerir-respuestas');

        $fila = DB::table('diagnostico_sugerencias')->where('lead_cuestionario_id', $this->cuestionario->id)->first();
        $this->assertNotNull($fila);
        $this->assertSame('lista', $fila->estado);
        $guardadas = array_column((array) json_decode((string) $fila->advertencias, true), 'codigo');
        $this->assertContains('se_presenta_como_lucas', $guardadas);
    }

    /**
     * Esperado de CA5: el `system` fija como norte la videollamada con Lucas con todos los que deciden, y no pierde ninguna regla de antes.
     *
     * @return void
     */
    public function test_el_norte_es_la_reunion_con_todos_los_que_deciden(): void
    {
        $texto = $this->texto_enviado_a_la_ia();

        foreach (['dejar agendada la videollamada con Lucas', 'decide solo o si hay alguien más', 'estén todas en la reunión con Lucas', 'Al confirmar la reunión'] as $debe) {
            $this->assertStringContainsString($debe, $texto, 'Falta la regla: ' . $debe);
        }

        /* Lo de hoy no se pierde. */
        $this->assertMatchesRegularExpression('/d[ií]a y hora/i', $texto);
        $this->assertStringContainsString('USD 400', $texto);
        $this->assertMatchesRegularExpression('/prueba gratuita/i', $texto);
        $this->assertMatchesRegularExpression('/deriv/i', $texto);
        $this->assertMatchesRegularExpression('/apertura/i', $texto);
        $this->assertStringContainsString('Las equivalencias se cargan por número de pieza', $texto);
        $this->assertStringContainsString('Hola Santi buenos días', $texto);
        $primera_linea_de_precios = trim((string) strtok(PreciosVigentesSettings::bloque_para_el_agente(), "\n"));
        $this->assertNotSame('', $primera_linea_de_precios);
        $this->assertStringContainsString($primera_linea_de_precios, $texto);
    }

    /**
     * Esperado de CA6: la respuesta de ejemplo a José (4ª burbuja) pregunta si decide solo o hay alguien más.
     *
     * @return void
     */
    public function test_el_ejemplo_de_jose_pregunta_quien_mas_decide(): void
    {
        $ejemplo = DiagnosticoSugerenciaPrompt::RESPUESTA_DE_EJEMPLO_A_JOSE;

        $this->assertStringContainsString('decidís vos solo o hay alguien más', implode("\n", $ejemplo));
    }
}
