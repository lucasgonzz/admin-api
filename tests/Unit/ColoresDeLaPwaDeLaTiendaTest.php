<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Services\EcommerceDistCustomizer;
use App\Services\EcommerceInstallationService;
use Illuminate\Support\Facades\Http;
use ReflectionClass;
use Tests\TestCase;

/**
 * Los colores de la app instalada (PWA) de la tienda (misión `pwa-colores-tienda`, 15/12/2026).
 *
 * Hoy el manifest de la tienda sale con `background_color: #000000` (el plugin PWA lo pone por
 * defecto) y el admin nunca lo personalizó: toda tienda instalada arranca con pantalla negra. Lo
 * que se protege acá:
 *  1. CA4 — De dónde sale el fondo: empresa-api (si ya trae la clave), tienda-api (si empresa-api es
 *     vieja o no responde) o blanco; y que los cuatro primeros valores del branding (primario, logo,
 *     origen del logo, descripción) no cambien.
 *  2. CA5 — El cableado de punta a punta de la vía de artefacto (`tienda_personalizar_dist`) con un
 *     zip armado a mano: barra (`theme_color`) y fondo (`background_color`) en el zip final.
 *  3. CA6 — La vía vieja (build en el VPS): `patch_spa_vue_config` pisa `background_color:` de
 *     `vue.config.js` si hay exactamente una línea, avisa si no hay y frena si hay más de una.
 *
 * Nada de red ni de SSH: `Http::fake`, y un servicio hijo que captura los logs y los comandos.
 */
class ColoresDeLaPwaDeLaTiendaTest extends TestCase
{
    /** URL del endpoint de branding de empresa-api que usan los tests. */
    const URL_EMPRESA = 'https://empresa.test/api/admin-sync/branding';

    /** Carpeta temporal del test. */
    private $dir;

    protected function setUp(): void
    {
        parent::setUp();

        // Sin reintentos: un 500 simulado no tiene que dormir medio segundo por intento.
        config(['services.client_api.retries' => 0, 'services.client_api.timeout' => 5]);

        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cc-colores-pwa-' . uniqid();
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->borrar_arbol($this->dir);

        parent::tearDown();
    }

    /**
     * Borra una carpeta entera.
     *
     * @param string $ruta
     *
     * @return void
     */
    private function borrar_arbol(string $ruta): void
    {
        if (! is_dir($ruta)) {
            return;
        }

        $iterador = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($ruta, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterador as $archivo) {
            $archivo->isDir() ? @rmdir($archivo->getPathname()) : @unlink($archivo->getPathname());
        }
        @rmdir($ruta);
    }

    /**
     * Servicio de prueba (sin constructor) de un cliente con `user_id` 4200 y api_key, con la API de
     * la tienda en `https://api.tienda.test`.
     *
     * @return ServicioDeColoresDeLaPwaParaTests
     */
    private function servicio(): ServicioDeColoresDeLaPwaParaTests
    {
        $reflection = new ReflectionClass(ServicioDeColoresDeLaPwaParaTests::class);
        $servicio   = $reflection->newInstanceWithoutConstructor();

        $client          = new Client();
        $client->user_id = 4200;
        $servicio->poner('client', $client);
        $servicio->poner('ecommerce', (object) ['api_url' => 'https://api.tienda.test', 'spa_url' => 'https://tienda.test']);

        return $servicio;
    }

    /**
     * Respuesta de empresa-api (`admin-sync/branding`) con las cinco claves de siempre.
     *
     * @param array<string, mixed> $extra  Claves nuevas (`background_color`, `online_template_slug`).
     *
     * @return array<string, mixed>
     */
    private function branding_de_empresa(array $extra = []): array
    {
        return ['branding' => array_merge([
            'logo_url'         => 'https://cdn.test/logo.png',
            'image_url'        => '',
            'primary_color'    => '#112233',
            'company_name'     => 'Comercio',
            'meta_description' => 'Una descripcion',
        ], $extra)];
    }

    /**
     * Respuesta de tienda-api (`/api/commerce/{id}`).
     *
     * @param array<string, mixed>       $online_configuration
     * @param array<string, mixed>|null  $online_template
     *
     * @return array<string, mixed>
     */
    private function commerce_de_tienda(array $online_configuration, ?array $online_template = null): array
    {
        if ($online_template !== null) {
            $online_configuration['online_template'] = $online_template;
        }

        return ['commerce' => ['image_url' => '', 'online_configuration' => $online_configuration]];
    }

    /** Las 4 piezas de siempre cuando gana empresa-api con la respuesta de `branding_de_empresa()`. */
    private function tupla_de_empresa(): array
    {
        return ['#112233', 'https://cdn.test/logo.png', 'tienda', 'Una descripcion'];
    }

    /**
     * Cuántas llamadas HTTP se hicieron a tienda-api.
     *
     * @return int
     */
    private function llamadas_a_tienda_api(): int
    {
        $cantidad = 0;
        foreach (Http::recorded() as $par) {
            if (strpos((string) $par[0]->url(), '/api/commerce/') !== false) {
                $cantidad++;
            }
        }

        return $cantidad;
    }

    /* ------------------------------------------------------------------------------------------
     | CA4 — de dónde sale el fondo
     |----------------------------------------------------------------------------------------- */

    /** CA4a: empresa-api nueva trae el fondo y la plantilla: no se consulta la tienda-api. */
    public function test_fondo_desde_empresa_nueva(): void
    {
        Http::fake([
            '*/api/admin-sync/branding*' => Http::response($this->branding_de_empresa([
                'background_color' => '#EDEDED', 'online_template_slug' => 'comerciocity',
            ])),
            '*/api/commerce/*' => Http::response([], 500),
        ]);

        $tupla = $this->servicio()->branding();

        $this->assertSame('#EDEDED', $tupla[4]);
        $this->assertSame(0, $this->llamadas_a_tienda_api());
        $this->assertSame($this->tupla_de_empresa(), array_slice($tupla, 0, 4));
    }

    /** CA4b: empresa-api nueva con el fondo en null: sale el de la plantilla, sin llamar a tienda-api. */
    public function test_fondo_desde_empresa_nueva_sin_color(): void
    {
        Http::fake([
            '*/api/admin-sync/branding*' => Http::response($this->branding_de_empresa([
                'background_color' => null, 'online_template_slug' => 'comerciocity',
            ])),
            '*/api/commerce/*' => Http::response([], 500),
        ]);

        $tupla = $this->servicio()->branding();

        $this->assertSame('#EDEDED', $tupla[4]);
        $this->assertSame(0, $this->llamadas_a_tienda_api());
        $this->assertSame($this->tupla_de_empresa(), array_slice($tupla, 0, 4));
    }

    /** CA4c: empresa-api vieja (sin las claves) cae a tienda-api sólo para el fondo. */
    public function test_fondo_empresa_vieja_cae_a_tienda(): void
    {
        Http::fake([
            '*/api/admin-sync/branding*' => Http::response($this->branding_de_empresa()),
            '*/api/commerce/*'           => Http::response($this->commerce_de_tienda([
                'background_color' => '#F5F5F5', 'primary_color' => '#999999', 'logo_url' => 'https://otro.test/logo.png',
            ])),
        ]);

        $tupla = $this->servicio()->branding();

        $this->assertSame('#F5F5F5', $tupla[4]);
        $this->assertSame($this->tupla_de_empresa(), array_slice($tupla, 0, 4), 'Primario y logo siguen saliendo de empresa-api.');
    }

    /** CA4d: empresa-api vieja + tienda-api sin color pero con plantilla comerciocity. */
    public function test_fondo_empresa_vieja_plantilla_comerciocity(): void
    {
        Http::fake([
            '*/api/admin-sync/branding*' => Http::response($this->branding_de_empresa()),
            '*/api/commerce/*'           => Http::response($this->commerce_de_tienda(
                ['background_color' => null],
                ['slug' => 'comerciocity']
            )),
        ]);

        $tupla = $this->servicio()->branding();

        $this->assertSame('#EDEDED', $tupla[4]);
        $this->assertSame($this->tupla_de_empresa(), array_slice($tupla, 0, 4));
    }

    /** CA4e: empresa-api vieja + tienda-api caída: blanco y un warning que menciona el fondo. */
    public function test_fondo_sin_tienda_api_queda_blanco(): void
    {
        Http::fake([
            '*/api/admin-sync/branding*' => Http::response($this->branding_de_empresa()),
            '*/api/commerce/*'           => Http::response([], 500),
        ]);

        $servicio = $this->servicio();
        $tupla    = $servicio->branding();

        $this->assertSame('#FFFFFF', $tupla[4]);
        $this->assertSame($this->tupla_de_empresa(), array_slice($tupla, 0, 4));

        $avisos = array_filter($servicio->logs, function ($log) {
            return $log[2] === 'warning' && stripos($log[1], 'fondo') !== false;
        });
        $this->assertNotEmpty($avisos, 'Tiene que quedar un warning que mencione el fondo.');
    }

    /** CA4f: empresa-api caída + tienda-api con fondo: sale el de tienda-api (y el resto también). */
    public function test_fondo_empresa_caida(): void
    {
        Http::fake([
            '*/api/admin-sync/branding*' => Http::response([], 500),
            '*/api/commerce/*'           => Http::response($this->commerce_de_tienda([
                'background_color' => '#222222', 'primary_color' => '#334455', 'logo_url' => 'https://t.test/l.png',
                'meta_description' => 'Desde tienda',
            ])),
        ]);

        $tupla = $this->servicio()->branding();

        $this->assertSame('#222222', $tupla[4]);
        $this->assertSame(['#334455', 'https://t.test/l.png', 'tienda', 'Desde tienda'], array_slice($tupla, 0, 4));
    }

    /** CA4g: sin ninguna fuente, la tupla de siempre más el fondo blanco. */
    public function test_la_tupla_vieja_no_cambia(): void
    {
        Http::fake([
            '*/api/admin-sync/branding*' => Http::response([], 500),
            '*/api/commerce/*'           => Http::response([], 500),
        ]);
        config(['services.deploy_tienda.default_theme_color' => '#c5111d']);

        $tupla = $this->servicio()->branding();

        $this->assertSame(['#c5111d', null, null, ''], array_slice($tupla, 0, 4));
        $this->assertSame('#FFFFFF', $tupla[4]);
        $this->assertCount(5, $tupla);
    }

    /* ------------------------------------------------------------------------------------------
     | CA5 — el cableado de la vía de artefacto
     |----------------------------------------------------------------------------------------- */

    /**
     * Arma a mano el zip de un release de tienda con el manifest publicado hoy (fondo negro).
     *
     * @return string Ruta del zip.
     */
    private function zip_de_release_a_mano(): string
    {
        $index = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>__CC_SITE_NAME__</title>'
            . '<meta name="description" content="__CC_SITE_DESCRIPTION__">'
            . '<meta property="og:url" content="__CC_SITE_URL__"><meta property="og:image" content="__CC_SITE_IMAGE__">'
            . '<meta name="theme-color" content="__CC_THEME_COLOR__">'
            . '<link rel="manifest" href="/manifest.json?v=1.7.0">'
            . '</head><body><div id="app"></div></body></html>';
        $manifest = json_encode([
            'name' => '__CC_SITE_NAME__', 'short_name' => '__CC_SITE_NAME__', 'theme_color' => '__CC_THEME_COLOR__',
            'icons' => [], 'start_url' => '.', 'display' => 'standalone', 'background_color' => '#000000',
        ], JSON_UNESCAPED_SLASHES);
        $precache_nombre = 'precache-manifest.0123456789abcdef0123456789abcdef.js';
        $precache        = 'self.__precacheManifest = (self.__precacheManifest || []).concat(['
            . '{"revision": "' . md5($index) . '", "url": "/index.html"},'
            . '{"revision": "' . md5($manifest) . '", "url": "/manifest.json"}]);';
        $sw = "importScripts(\n  \"/" . $precache_nombre . "\"\n);\nworkbox.core.skipWaiting();\n";

        $ruta = $this->dir . DIRECTORY_SEPARATOR . 'release.zip';
        $zip  = new \ZipArchive();
        $this->assertTrue($zip->open($ruta, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('index.html', $index);
        $zip->addFromString('manifest.json', $manifest);
        $zip->addFromString('.htaccess', "RewriteEngine On\n");
        $zip->addFromString('seo.php', "<?php\n");
        $zip->addFromString('config.js', "window.__CC_CONFIG__ = {};\n");
        $zip->addFromString('service-worker.js', $sw);
        $zip->addFromString($precache_nombre, $precache);
        $zip->close();

        return $ruta;
    }

    /**
     * Carpeta de branding con los 17 archivos esperados.
     *
     * @return string
     */
    private function branding_a_mano(): string
    {
        $base = $this->dir . DIRECTORY_SEPARATOR . 'branding';
        foreach (EcommerceDistCustomizer::ARCHIVOS_DE_BRANDING as $relativa) {
            if (! is_dir(dirname($base . '/' . $relativa))) {
                mkdir(dirname($base . '/' . $relativa), 0755, true);
            }
            file_put_contents($base . '/' . $relativa, 'BRANDING:' . $relativa);
        }

        return $base;
    }

    /** CA5: `tienda_personalizar_dist` deja la barra (theme_color) y el fondo en el zip final. */
    public function test_personalizar_dist_deja_barra_y_fondo(): void
    {
        $destino  = $this->dir . DIRECTORY_SEPARATOR . 'salida' . DIRECTORY_SEPARATOR . 'dist.zip';
        $env_vars = [
            'VUE_APP_SITE_NAME'        => 'Mi Tienda',
            'VUE_APP_SITE_DESCRIPTION' => 'Una tienda',
            'VUE_APP_SITE_URL'         => 'https://tienda.test',
        ];

        $resumen = $this->servicio()->personalizar(
            $this->zip_de_release_a_mano(),
            $destino,
            $env_vars,
            ['VUE_APP_API_URL' => 'https://api.tienda.test/public'],
            '#1a2B3c',
            '#EDEDED',
            $this->branding_a_mano(),
            '20261215101500'
        );

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($destino) === true);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $html     = (string) $zip->getFromName('index.html');
        $zip->close();

        $this->assertSame('#1a2B3c', $manifest['theme_color']);
        $this->assertSame('#EDEDED', $manifest['background_color']);
        $this->assertStringContainsString('<meta name="theme-color" content="#1a2B3c">', $html);
        $this->assertSame('#EDEDED', $resumen['background_color']);
    }

    /* ------------------------------------------------------------------------------------------
     | CA6 — la vía vieja (build en el VPS)
     |----------------------------------------------------------------------------------------- */

    /** CA6: con una línea `background_color:` se manda un `sed` que la deja con el fondo de la tienda. */
    public function test_via_vieja_parchea_el_fondo(): void
    {
        $servicio = $this->servicio();
        $servicio->respuestas_grep = ['name:' => '1', 'background_color:' => '1'];

        $servicio->parchear('/build/spa', '#c5111d', 'Mi Tienda', '#EDEDED');

        $seds = array_filter($servicio->comandos, function ($comando) {
            return strpos($comando, 'sed -i') === 0 && strpos($comando, 'background_color') !== false;
        });
        $this->assertCount(1, $seds);
        $this->assertStringContainsString('background_color: "#EDEDED",', (string) reset($seds));
    }

    /** CA6: sin la línea no hay `sed` de fondo, hay un warning y no frena. */
    public function test_via_vieja_sin_linea_no_frena(): void
    {
        $servicio = $this->servicio();
        $servicio->respuestas_grep = ['name:' => '1', 'background_color:' => '0'];

        $servicio->parchear('/build/spa', '#c5111d', 'Mi Tienda', '#EDEDED');

        $seds = array_filter($servicio->comandos, function ($comando) {
            return strpos($comando, 'sed -i') === 0 && strpos($comando, 'background_color') !== false;
        });
        $this->assertCount(0, $seds);
        $avisos = array_filter($servicio->logs, function ($log) {
            return $log[2] === 'warning' && stripos($log[1], 'background_color') !== false;
        });
        $this->assertNotEmpty($avisos);
    }

    /** CA6: con dos líneas `background_color:` frena (el sed pisaría una equivocada). */
    public function test_via_vieja_dos_lineas_frena(): void
    {
        $servicio = $this->servicio();
        $servicio->respuestas_grep = ['name:' => '1', 'background_color:' => '2'];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('background_color');

        $servicio->parchear('/build/spa', '#c5111d', 'Mi Tienda', '#EDEDED');
    }

    /** CA6: sin el 4.º argumento los comandos son exactamente los de hoy (grep de name + 2 sed). */
    public function test_via_vieja_sin_color_igual_que_hoy(): void
    {
        $servicio = $this->servicio();
        $servicio->respuestas_grep = ['name:' => '1'];

        $servicio->parchear('/build/spa', '#c5111d', 'Mi Tienda');

        $this->assertCount(3, $servicio->comandos);
        $this->assertStringContainsString('grep -c', $servicio->comandos[0]);
        $this->assertStringContainsString('themeColor: "#c5111d",', $servicio->comandos[1]);
        $this->assertStringContainsString('name: "Mi Tienda",', $servicio->comandos[2]);
        foreach ($servicio->comandos as $comando) {
            $this->assertStringNotContainsString('background_color', $comando);
        }
    }
}

/**
 * Servicio de instalación de ecommerce para los tests de colores: sin constructor, sin SSH y sin
 * base. Captura los logs y los comandos de build, y expone con métodos públicos lo protegido que
 * los tests necesitan.
 */
class ServicioDeColoresDeLaPwaParaTests extends EcommerceInstallationService
{
    /** @var array<int, array{0: string, 1: string, 2: string}> Logs: [etapa, línea, nivel]. */
    public $logs = [];

    /** @var array<int, string> Comandos que se habrían mandado al VPS de builds. */
    public $comandos = [];

    /** @var array<string, string> Fragmento de patrón del `grep -c` => salida simulada. */
    public $respuestas_grep = [];

    /**
     * Pone una propiedad protegida del servicio.
     *
     * @param string $nombre
     * @param mixed  $valor
     *
     * @return void
     */
    public function poner(string $nombre, $valor): void
    {
        $this->{$nombre} = $valor;
    }

    /** Captura el log en memoria en vez de escribirlo en la base. */
    protected function log(string $step, string $line, string $level = 'info')
    {
        $this->logs[] = [$step, $line, $level];

        return null;
    }

    /** El endpoint de branding de empresa-api de la prueba. */
    protected function owner_empresa_branding_url(): string
    {
        return ColoresDeLaPwaDeLaTiendaTest::URL_EMPRESA;
    }

    /** Api key de la prueba. */
    protected function owner_api_key(): string
    {
        return 'clave-de-prueba';
    }

    /** Sin SSH: guarda el comando y, si es un `grep -c`, devuelve la salida simulada. */
    protected function exec_build_ssh(string $step, string $command, bool $must_succeed = true, bool $long_running = false): string
    {
        $this->comandos[] = $command;

        if (strpos($command, 'grep -c') === 0) {
            foreach ($this->respuestas_grep as $fragmento => $salida) {
                if (strpos($command, $fragmento) !== false) {
                    return $salida;
                }
            }

            return '0';
        }

        return '';
    }

    /** @return array La tupla de `fetch_online_configuration_branding()`. */
    public function branding(): array
    {
        return $this->fetch_online_configuration_branding();
    }

    /** @return void */
    public function parchear(string $ruta, string $color, string $nombre, string $fondo = null): void
    {
        if (func_num_args() >= 4) {
            $this->patch_spa_vue_config($ruta, $color, $nombre, $fondo);

            return;
        }

        $this->patch_spa_vue_config($ruta, $color, $nombre);
    }

    /** @return array Resumen de `tienda_personalizar_dist()`. */
    public function personalizar(
        string $dist_release,
        string $destino,
        array $env_vars,
        array $config_vars,
        string $primary_color,
        string $background_color,
        string $branding_dir,
        string $sello
    ): array {
        return $this->tienda_personalizar_dist(
            $dist_release,
            $destino,
            $env_vars,
            $config_vars,
            $primary_color,
            $background_color,
            $branding_dir,
            $sello
        );
    }
}
