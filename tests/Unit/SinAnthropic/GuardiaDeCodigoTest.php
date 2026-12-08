<?php

namespace Tests\Unit\SinAnthropic;

use Tests\TestCase;

/**
 * Guardia de regresión de la misión `producto-sin-anthropic` (Lucas, 8/12/2026): ningún componente de
 * ComercioCity llama a la API de Claude/Anthropic. Este test lee el CÓDIGO EJECUTABLE de admin-api
 * (`app/`, `config/`, `routes/`, `database/seeders/`) y falla si vuelve a aparecer cualquier señal de un
 * egreso a Anthropic: la URL, los headers propios, la clave, un id de modelo `claude-*`, la herramienta de
 * búsqueda del servidor, etc.
 *
 * 🔴 Los comentarios y los docblocks NO cuentan (se descartan con `token_get_all`): hay mucha historia
 * escrita que nombra a Claude y no por eso el código le pega. Lo que cuenta es lo que PHP ejecuta: los
 * literales de texto, los nombres, las claves de config.
 *
 * 🔴 La lista blanca es mínima, explícita y está acá abajo con su motivo. Agregar una entrada es una
 * decisión de producto, no un arreglo del test: si el test falla, se arregla el código.
 *
 * Es el mismo patrón que en empresa-api (`tests/Unit/SinAnthropic/GuardiaDeCodigoTest.php`).
 */
class GuardiaDeCodigoTest extends TestCase
{
    /**
     * Carpetas ejecutables que se escanean, relativas a la raíz del repo.
     *
     * @var array<int, string>
     */
    const CARPETAS = ['app', 'config', 'routes', 'database/seeders'];

    /**
     * Patrones prohibidos en código ejecutable (expresión regular => descripción para el mensaje).
     *
     * `'x-api-key'` va sensible a mayúsculas a propósito: el header de Anthropic es en minúsculas, y el
     * `X-Admin-Api-Key` propio del admin (o el `X-API-KEY` de un buscador) no son una llamada a un LLM.
     *
     * @return array<string, string>
     */
    private static function patrones_prohibidos(): array
    {
        return [
            '/api\.anthropic\.com/'                          => 'host de Anthropic',
            '/anthropic-version/'                            => 'header anthropic-version',
            '/anthropic-beta/'                               => 'header anthropic-beta',
            '/[\'"]x-api-key[\'"]/'                          => "header 'x-api-key' (se usa Bearer)",
            '/services\.anthropic/'                          => 'config services.anthropic',
            '/ProveedorIaHelper::ANTHROPIC/'                 => 'constante ProveedorIaHelper::ANTHROPIC',
            '/claude-(haiku|sonnet|opus|instant|\d)/i'       => 'id de modelo claude-*',
            '/ANTHROPIC_(API_KEY|MODEL|BASE_URL)/'           => 'variable ANTHROPIC_API_KEY/MODEL/BASE_URL',
            '/web_search_20250305/'                          => 'herramienta de búsqueda web de Anthropic',
            '/@anthropic-ai/'                                => 'paquete @anthropic-ai',
        ];
    }

    /**
     * Lista blanca: ruta relativa => lista de patrones que ESA ruta puede contener, con el motivo.
     *
     * - `config/ia_precios.php`: los ids `claude-*` valorizan el consumo HISTÓRICO (filas viejas de
     *   `ai_token_usages`) y viajan a empresa-api como `precios_ia`. No es una llamada.
     *
     * @return array<string, array<string, string>>
     */
    private static function lista_blanca(): array
    {
        return [
            'config/ia_precios.php' => [
                '/claude-(haiku|sonnet|opus|instant|\d)/i' => 'ids claude-* que valorizan consumo histórico',
            ],
        ];
    }

    /**
     * Archivos de las filas EJEC/CONF/DEP del inventario de admin-api (A1-A19), escritos a mano.
     * Es la lista de "pistas": cada una tiene que quedar limpia.
     *
     * @return array<string, array<int, string>>
     */
    public static function pistas_del_inventario(): array
    {
        $rutas = [
            // A1-A3: agente de leads y sus satélites.
            'app/Services/LeadAiProveedor.php',
            'app/Services/LeadAiService.php',
            'app/Services/LeadCompromisoIaService.php',
            'app/Services/LeadReminderComposer.php',
            // A4-A5: llamada del closer.
            'app/Services/CallSummaryService.php',
            'app/Services/CloserFollowupService.php',
            // A6: soporte.
            'app/Services/SupportAiSuggestionService.php',
            'app/Services/SupportAiImageCollector.php',
            // A7-A9: implementación por WhatsApp.
            'app/Services/ImplementationConversationService.php',
            'app/Services/ImplementationAiInterpreter.php',
            'app/Services/EcommerceImplementationConversationService.php',
            // A10-A13.
            'app/Services/SubdomainSuggestionService.php',
            'app/Services/SistemaQueryService.php',
            'app/Services/LeadRecoveryReasonService.php',
            'app/Services/RecursosBorradorService.php',
            // A14-A15: resumen de demo.
            'app/Console/Commands/GenerateDemoSummary.php',
            'app/Http/Controllers/LeadController.php',
            // A16: probador de claves y sus controladores.
            'app/Services/ProbadorDeClaves.php',
            'app/Http/Controllers/Api/EnvBulkChangeController.php',
            'app/Http/Controllers/Api/EnvTemplateController.php',
            // A18: TLS heredado y config.
            'config/services.php',
            'app/Services/ManualRepositoryService.php',
            'app/Services/AgentPromptSyncService.php',
            'app/Services/ReleaseArtifactService.php',
            // A19: plantilla .env de clientes y despliegue.
            'database/seeders/EnvTemplateSeeder.php',
            'app/Services/DeploymentService.php',
        ];

        $casos = [];
        foreach ($rutas as $ruta) {
            $casos[$ruta] = [$ruta];
        }

        return $casos;
    }

    /**
     * CA1: cada archivo de las filas EJEC/CONF/DEP del inventario queda sin una sola coincidencia.
     *
     * @dataProvider pistas_del_inventario
     *
     * @param string $ruta Ruta relativa al repo.
     *
     * @return void
     */
    public function test_cada_pista_del_inventario_queda_limpia(string $ruta): void
    {
        $archivo = base_path($ruta);
        $this->assertFileExists($archivo, "La pista del inventario {$ruta} no existe: actualizar la lista del test.");

        $this->assertSame([], self::coincidencias_de($ruta), "La pista {$ruta} todavía le habla a Anthropic.");
    }

    /**
     * CA4a: ningún archivo ejecutable de admin-api contiene un patrón prohibido (fuera de la lista blanca).
     *
     * @return void
     */
    public function test_el_codigo_ejecutable_no_le_habla_a_anthropic(): void
    {
        $encontrados = [];

        foreach (self::archivos_php() as $ruta) {
            foreach (self::coincidencias_de($ruta) as $coincidencia) {
                $encontrados[] = $ruta . ' -> ' . $coincidencia;
            }
        }

        $this->assertSame(
            [],
            $encontrados,
            "Código ejecutable que menciona a Anthropic (los comentarios no cuentan):\n" . implode("\n", $encontrados)
        );
    }

    /**
     * La config ya no tiene el bloque `services.anthropic`. (`services.lead_ai.proveedor` se conserva sólo para
     * poder avisar en el log cuando un `.env` viejo todavía pide `anthropic`: no decide nada.)
     *
     * @return void
     */
    public function test_la_config_no_tiene_bloque_anthropic(): void
    {
        $this->assertNull(config('services.anthropic'), 'config/services.php todavía define el bloque anthropic.');
    }

    /**
     * `.env.example` documenta DeepSeek como único proveedor: sin ANTHROPIC_API_KEY/MODEL y con DEEPSEEK_API_KEY.
     *
     * @return void
     */
    public function test_el_env_example_documenta_solo_deepseek(): void
    {
        $contenido = (string) file_get_contents(base_path('.env.example'));

        $this->assertSame(0, preg_match('/^\s*#?\s*ANTHROPIC_(API_KEY|MODEL)\s*=/m', $contenido), '.env.example todavía documenta ANTHROPIC_API_KEY/MODEL.');
        $this->assertSame(1, preg_match('/^\s*DEEPSEEK_API_KEY\s*=/m', $contenido), '.env.example tiene que documentar DEEPSEEK_API_KEY.');
    }

    /**
     * `phpunit.xml` ya no fuerza `DEEPSEEK_API_KEY=""` (con eso la suite corría por el camino de Anthropic).
     *
     * @return void
     */
    public function test_phpunit_no_fuerza_la_clave_de_deepseek_vacia(): void
    {
        $contenido = (string) file_get_contents(base_path('phpunit.xml'));

        $this->assertSame(0, preg_match('/name="DEEPSEEK_API_KEY"\s+value=""/', $contenido), 'phpunit.xml sigue forzando DEEPSEEK_API_KEY vacía.');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Ayudas
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Todos los archivos PHP de las carpetas ejecutables, como rutas relativas al repo.
     *
     * @return array<int, string>
     */
    private static function archivos_php(): array
    {
        $rutas = [];

        foreach (self::CARPETAS as $carpeta) {
            $raiz = base_path($carpeta);
            if (! is_dir($raiz)) {
                continue;
            }

            $iterador = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($raiz, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterador as $archivo) {
                if ($archivo->isFile() && substr($archivo->getFilename(), -4) === '.php') {
                    $rutas[] = ltrim(str_replace(base_path(), '', $archivo->getPathname()), '/\\');
                }
            }
        }

        sort($rutas);

        return $rutas;
    }

    /**
     * Código ejecutable de un archivo: todos sus tokens menos los comentarios y docblocks.
     *
     * @param string $ruta Ruta relativa al repo.
     *
     * @return string
     */
    private static function codigo_sin_comentarios(string $ruta): string
    {
        $fuente = (string) file_get_contents(base_path($ruta));
        $codigo = '';

        foreach (token_get_all($fuente) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $codigo .= $token[1];
            } else {
                $codigo .= $token;
            }
        }

        return $codigo;
    }

    /**
     * Coincidencias prohibidas de un archivo, descontando lo que la lista blanca permite para esa ruta.
     *
     * @param string $ruta Ruta relativa al repo.
     *
     * @return array<int, string> Descripciones de lo encontrado (vacío si está limpio).
     */
    private static function coincidencias_de(string $ruta): array
    {
        if (! is_file(base_path($ruta))) {
            return [];
        }

        $codigo   = self::codigo_sin_comentarios($ruta);
        $permitido = self::lista_blanca()[$ruta] ?? [];
        $hallados = [];

        foreach (self::patrones_prohibidos() as $patron => $descripcion) {
            if (isset($permitido[$patron])) {
                continue;
            }

            if (preg_match($patron, $codigo, $m) === 1) {
                $hallados[] = $descripcion . ' («' . $m[0] . '»)';
            }
        }

        return $hallados;
    }
}
