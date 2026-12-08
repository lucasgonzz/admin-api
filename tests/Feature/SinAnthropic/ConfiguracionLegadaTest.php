<?php

namespace Tests\Feature\SinAnthropic;

use App\Models\AiSystemPrompt;
use App\Models\Lead;
use App\Models\SyncedGithubFile;
use App\Services\LeadAiProveedor;
use App\Services\LeadAiService;
use App\Services\WhatsappProtocolService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Tests\Fakes\HttpFactorySinSalida;
use Tests\TestCase;

/**
 * CA3 (d) y (e) de `producto-sin-anthropic` para admin-api: las configuraciones ANTIGUAS no llevan de vuelta a
 * Anthropic y lo histórico se conserva.
 *
 * - `LEAD_AI_PROVEEDOR=anthropic` (un `.env` viejo) se IGNORA con un warning: el agente de leads corre DeepSeek.
 * - Sin `DEEPSEEK_API_KEY` el agente NO cae a Claude aunque `ANTHROPIC_API_KEY` siga cargada en el `.env`: falla
 *   claro, nombrando la variable que falta, y no sale ningún pedido.
 * - Se conservan `config/ia_precios.php` (valoriza consumo histórico), el espejo de tokens con su default
 *   'anthropic' para filas viejas sin proveedor y las columnas `clients.ai_*`.
 */
class ConfiguracionLegadaTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave falsa de DeepSeek. */
    const CLAVE_DEEPSEEK = 'sk-deepseek-legado-0001';

    /** Clave falsa ANTIGUA de Anthropic: no debería salir nunca. */
    const CLAVE_ANTIGUA = 'sk-ant-legado-0001';

    /**
     * Arranca como un admin con el `.env` VIEJO: clave de Anthropic cargada y el interruptor en 'anthropic'.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic'            => ['api_key' => self::CLAVE_ANTIGUA, 'model' => 'claude-sonnet-4-20250514', 'ca_bundle' => null, 'verify_ssl' => true],
            'services.lead_ai.proveedor'    => 'anthropic',
            'services.deepseek.api_key'     => self::CLAVE_DEEPSEEK,
            'services.deepseek.base_url'    => 'https://api.deepseek.com/anthropic',
            'services.deepseek.model_leads' => 'deepseek-flash',
        ]);

        /* El aviso de "se ignora LEAD_AI_PROVEEDOR" es uno por proceso: cada test lo vuelve a armar. */
        LeadAiProveedor::reiniciar_avisos();
    }

    /**
     * Con el interruptor viejo y la clave de DeepSeek, el proveedor es DeepSeek y lo dice en todos lados.
     *
     * @return void
     */
    public function test_el_interruptor_viejo_a_anthropic_se_ignora(): void
    {
        $this->assertTrue(LeadAiProveedor::es_deepseek());
        $this->assertSame('deepseek', LeadAiProveedor::nombre());
        $this->assertSame('DeepSeek', LeadAiProveedor::etiqueta());
        $this->assertSame(self::CLAVE_DEEPSEEK, LeadAiProveedor::api_key());
        $this->assertSame('deepseek-flash', LeadAiProveedor::modelo());
        $this->assertSame('https://api.deepseek.com/anthropic/v1/messages', LeadAiProveedor::url_messages());
    }

    /**
     * Un `.env` viejo con `LEAD_AI_PROVEEDOR=anthropic` y la clave de DeepSeek cargada: el agente de leads le pega
     * a DeepSeek (con Bearer, sin los headers de Anthropic) y deja UN warning, aunque se lo use varias veces.
     *
     * @return void
     */
    public function test_el_agente_le_pega_a_deepseek_y_avisa_con_un_warning(): void
    {
        $this->sembrar_protocolo_de_leads();

        Http::fake([
            'api.deepseek.com/*' => Http::response([
                'stop_reason' => 'end_turn',
                'content'     => [['type' => 'text', 'text' => json_encode([
                    'mensaje_sugerido' => 'Dale, seguimos.',
                    'estado_sugerido'  => 'calificado',
                    'razonamiento'     => '',
                    'tipo_respuesta'   => 'conversacional',
                    'fuentes_kb'       => [],
                ], JSON_UNESCAPED_UNICODE)]],
            ], 200),
            '*'                  => Http::response(['ok' => true], 200),
        ]);

        config([
            'logging.default'                    => 'memoria_de_prueba',
            'logging.channels.memoria_de_prueba' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ]);
        Log::forgetChannel('memoria_de_prueba');

        try {
            $mensaje = app(LeadAiService::class)->generate_suggestion($this->crear_lead(), false);
            app(LeadAiService::class)->generate_suggestion($this->crear_lead(), false);

            $anthropic = array_merge(
                array_map(function ($par) {
                    return $par[0]->url();
                }, Http::recorded(function (Request $request) {
                    return strpos((string) parse_url($request->url(), PHP_URL_HOST), 'anthropic.com') !== false;
                })->all()),
                HttpFactorySinSalida::frenados()
            );
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        $this->assertStringContainsString('Dale, seguimos', (string) $mensaje->content);
        $this->assertSame([], $anthropic, 'No sale ningún pedido a Anthropic ni queda uno frenado.');

        Http::assertSent(function (Request $request) {
            return $request->url() === 'https://api.deepseek.com/anthropic/v1/messages'
                && $request->header('Authorization') === ['Bearer ' . self::CLAVE_DEEPSEEK]
                && ! $request->hasHeader('x-api-key');
        });

        $avisos = [];
        foreach (Log::channel('memoria_de_prueba')->getLogger()->getHandlers() as $handler) {
            foreach ($handler->getRecords() as $registro) {
                if ($registro['level_name'] === 'WARNING' && strpos($registro['message'], 'LEAD_AI_PROVEEDOR') !== false) {
                    $avisos[] = $registro;
                }
            }
        }

        $this->assertCount(1, $avisos, 'Un solo warning por proceso, aunque el agente se use dos veces.');
        $this->assertSame('anthropic', $avisos[0]['context']['configurado']);
    }

    /**
     * Sin `DEEPSEEK_API_KEY` y con `ANTHROPIC_API_KEY` todavía cargada: el agente NO cae a Claude. Falla claro,
     * nombrando la variable que falta, y no sale NINGÚN pedido.
     *
     * @return void
     */
    public function test_sin_clave_de_deepseek_falla_claro_y_no_cae_a_claude(): void
    {
        $this->sembrar_protocolo_de_leads();
        config(['services.deepseek.api_key' => '']);

        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        try {
            try {
                app(LeadAiService::class)->generate_suggestion($this->crear_lead(), false);
                $this->fail('Tendría que haber lanzado una excepción nombrando DEEPSEEK_API_KEY.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('DEEPSEEK_API_KEY', $e->getMessage());
                $this->assertStringNotContainsString('ANTHROPIC', $e->getMessage());
            }

            $frenados = HttpFactorySinSalida::frenados();
        } finally {
            HttpFactorySinSalida::vaciar();
        }

        Http::assertNothingSent();
        $this->assertSame([], $frenados, 'Ni siquiera un intento frenado.');
        $this->assertSame('', LeadAiProveedor::api_key(), 'Sin clave de DeepSeek el proveedor NO devuelve la de Anthropic.');
    }

    /**
     * (e) Lo histórico se conserva: los precios de los modelos de Claude (valorizan filas viejas de consumo), el
     * default 'anthropic' del espejo de tokens y las columnas `clients.ai_*`.
     *
     * @return void
     */
    public function test_lo_historico_se_conserva(): void
    {
        $this->assertStringContainsString('claude-', (string) file_get_contents(base_path('config/ia_precios.php')), 'config/ia_precios.php conserva los ids claude-* para valorizar historia.');

        $this->assertTrue(Schema::hasColumns('clients', ['ai_proveedor', 'ai_pensamiento', 'ai_modelo']), 'Las columnas clients.ai_* se conservan.');

        $espejo = (string) file_get_contents(base_path('app/Services/ClientAiTokensSyncService.php'));
        $this->assertStringContainsString("'anthropic'", $espejo, "El espejo de tokens conserva el default 'anthropic' para filas viejas sin proveedor.");
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ayudas
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Lead mínimo.
     *
     * @return Lead
     */
    private function crear_lead(): Lead
    {
        $lead               = new Lead();
        $lead->uuid         = (string) Str::uuid();
        $lead->contact_name = 'Lead de prueba';
        $lead->company_name = 'Empresa de prueba';
        $lead->status       = 'calificado';
        $lead->save();

        return $lead->refresh();
    }

    /**
     * Lo mínimo que `LeadAiService::build_system_prompt()` exige en la base.
     *
     * @return void
     */
    private function sembrar_protocolo_de_leads(): void
    {
        AiSystemPrompt::create([
            'contenido'   => 'System prompt de prueba.',
            'descripcion' => 'Fila mínima.',
            'activa'      => true,
        ]);

        SyncedGithubFile::create([
            'key'       => WhatsappProtocolService::SYSTEM_BASE_KEY,
            'repo_path' => 'agentes/lead/recursos/README.md',
            'content'   => 'System base de prueba.',
            'synced_at' => now(),
        ]);
    }
}
