<?php

namespace Tests\Feature\RecapAnual;

use App\Jobs\SyncClientRecapJob;
use App\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * La página pública del recap anual (misión cruzada recap-anual-link, contrato C4): `GET /recap/{token}`,
 * `POST /recap/{token}/visto` y `GET /recap-portada`.
 *
 * Cubre CA4, CA5, CA6 y CA7 del PLAN. Todo con HTML y nombres inventados y un texto centinela: nada de un cliente real.
 */
class PaginaPublicaDelRecapTest extends TestCase
{
    use DatabaseTransactions;

    /** Clave de ingesta con la que el test publica por la ruta de C1. */
    const CLAVE = 'clave-de-prueba-recap-pagina';

    /** Texto que sólo está en el contenido del recap: un robot de vista previa nunca debe recibirlo. */
    const CENTINELA = 'DATO-CENTINELA-QX7413';

    /**
     * Prepara clave, disco aislado y cola simulada.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.claude_task_ingest.key' => self::CLAVE]);
        Storage::fake('local');
        Queue::fake();
    }

    /**
     * Cliente del admin con `user_id` propio.
     *
     * @param string $nombre  Nombre inventado.
     * @param int    $user_id Id del dueño.
     *
     * @return Client
     */
    private function crear_cliente(string $nombre, int $user_id): Client
    {
        $client                  = new Client();
        $client->name            = $nombre;
        $client->company_name    = 'Empresa ' . $nombre;
        $client->slug            = Str::slug($nombre) . '-' . Str::random(8);
        $client->api_url         = 'https://ejemplo.test';
        $client->api_key         = 'clave-api-de-prueba';
        $client->inbound_api_key = 'clave-inbound';
        $client->is_active       = true;
        $client->user_id         = $user_id;
        $client->save();

        return $client;
    }

    /**
     * HTML mínimo de recap con título "{nombre} {año}: tu año" y el centinela en el cuerpo.
     *
     * @param string $nombre Nombre del negocio (se escapa en el título).
     * @param int    $year   Año.
     * @param string $relleno HTML extra dentro del <body> (antes del cierre).
     *
     * @return string
     */
    private function html_de_prueba(string $nombre, int $year = 2026, string $relleno = ''): string
    {
        $titulo = htmlspecialchars($nombre . ' ' . $year . ': tu año', ENT_QUOTES, 'UTF-8');

        return '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>' . $titulo . '</title>'
            . '<style>body{margin:0}</style></head><body><p>' . self::CENTINELA . '</p>' . $relleno . '</body></html>';
    }

    /**
     * Publica un recap por la ruta de C1 y devuelve la fila de la base y el código.
     *
     * @param string $nombre Nombre del negocio.
     * @param string $html   Contenido (por defecto, el mínimo).
     * @param int    $user_id Id del dueño.
     *
     * @return array {client: Client, url: string, token: string}
     */
    private function publicar(string $nombre = 'Ferreteria Aurora', $html = null, int $user_id = 6100): array
    {
        $client = $this->crear_cliente($nombre, $user_id);
        $html   = $html === null ? $this->html_de_prueba($nombre) : $html;

        $respuesta = $this->post('/api/claude/clients/' . $client->id . '/recaps/2026', [
            'archivo' => UploadedFile::fake()->createWithContent('recap.html', $html),
            'nombre'  => $nombre,
            'user_id' => $user_id,
        ], ['X-Claude-Task-Key' => self::CLAVE, 'Accept' => 'application/json']);
        $respuesta->assertStatus(201);

        $url = $respuesta->json('recap.url');

        return ['client' => $client, 'url' => $url, 'token' => substr($url, strrpos($url, '/') + 1)];
    }

    /**
     * La fila del recap en la base, sin pasar por el modelo.
     *
     * @param int $client_id Cliente.
     *
     * @return object
     */
    private function fila(int $client_id)
    {
        return DB::table('client_recaps')->where('client_id', $client_id)->first();
    }

    /**
     * Cabeceras de una respuesta sin las que cambian solas (fecha).
     *
     * @param \Illuminate\Testing\TestResponse $respuesta Respuesta.
     *
     * @return array
     */
    private function cabeceras_estables($respuesta): array
    {
        $cabeceras = $respuesta->headers->all();
        // La fecha y el contador de pedidos que quedan (X-RateLimit-Remaining) cambian solos en cada pedido.
        unset($cabeceras['date'], $cabeceras['x-ratelimit-remaining']);
        ksort($cabeceras);

        return $cabeceras;
    }

    /**
     * Afirma que la respuesta no deja ninguna cookie.
     *
     * @param \Illuminate\Testing\TestResponse $respuesta Respuesta.
     *
     * @return void
     */
    private function assert_sin_cookies($respuesta): void
    {
        $this->assertSame([], $respuesta->headers->getCookies(), 'La respuesta no puede dejar cookies.');
        $this->assertFalse($respuesta->headers->has('Set-Cookie'));
    }

    /* ------------------------------------------------------------------------------------------
     | CA4 — la página
     |----------------------------------------------------------------------------------------- */

    /**
     * `GET /recap/{token}` sin sesión da 200 con el HTML completo, las cabeceras de seguridad y sin Set-Cookie.
     *
     * @return void
     */
    public function test_sirve_sin_sesion_ni_cookies(): void
    {
        $recap = $this->publicar();

        $respuesta = $this->get('/recap/' . $recap['token']);

        $respuesta->assertStatus(200);
        $cuerpo = $respuesta->getContent();
        $this->assertStringContainsString(self::CENTINELA, $cuerpo);
        $this->assert_sin_cookies($respuesta);

        // Cabeceras de toda respuesta de /recap/*.
        $respuesta->assertHeader('Cache-Control', 'no-store, private');
        $respuesta->assertHeader('Referrer-Policy', 'no-referrer');
        $respuesta->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $respuesta->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('text/html', (string) $respuesta->headers->get('Content-Type'));

        // La política de seguridad de la página: origen explícito (no 'self') y sandbox sin allow-same-origin.
        $origen = preg_replace('~^(https?://[^/]+)/.*$~', '$1', $recap['url']);
        $esperada = "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data: blob:; font-src data:; "
            . "media-src data: blob:; connect-src " . $origen . "; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; "
            . 'sandbox allow-scripts allow-popups allow-popups-to-escape-sandbox allow-downloads';
        $respuesta->assertHeader('Content-Security-Policy', $esperada);
        $this->assertStringNotContainsString("'self'", (string) $respuesta->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('allow-same-origin', (string) $respuesta->headers->get('Content-Security-Policy'));

        // Las etiquetas de vista previa van pegadas al <meta charset>: dentro de los primeros 4096 bytes.
        $primeros = substr($cuerpo, 0, 4096);
        $this->assertStringContainsString('og:title', $primeros);
        $this->assertStringContainsString('og:image', $primeros);
        $posicion_meta = stripos($cuerpo, '<meta charset');
        $posicion_og   = strpos($cuerpo, 'og:title');
        $this->assertGreaterThan($posicion_meta, $posicion_og);
        $this->assertLessThan(1500, $posicion_og - $posicion_meta, 'Las etiquetas og tienen que ir pegadas al <meta charset>.');
    }

    /**
     * El aviso de visto va antes del ÚLTIMO </body>, aunque haya otro </body> escrito antes en un texto del recap.
     *
     * @return void
     */
    public function test_el_aviso_va_antes_del_ultimo_cierre_de_body(): void
    {
        $relleno = '<script>var texto = "</body>";</script>';
        $recap   = $this->publicar('Libreria Delta', $this->html_de_prueba('Libreria Delta', 2026, $relleno), 6200);

        $cuerpo = $this->get('/recap/' . $recap['token'])->assertStatus(200)->getContent();

        $posicion_aviso = strpos($cuerpo, 'sendBeacon');
        $this->assertNotFalse($posicion_aviso);
        $this->assertGreaterThan(strpos($cuerpo, '"</body>"'), $posicion_aviso, 'El aviso no puede quedar antes del primer </body> escrito en el texto.');
        $this->assertLessThan(strripos($cuerpo, '</body>'), $posicion_aviso, 'El aviso va antes del último </body>.');
        $this->assertSame(1, substr_count($cuerpo, 'sendBeacon'), 'Un solo aviso por página.');
        $this->assertStringContainsString($recap['url'] . '/visto', $cuerpo);
        $this->assertStringEndsWith('</body></html>', $cuerpo);
    }

    /**
     * Un archivo del tamaño del real (3,5 MB, con una fuente en base64 en el <head>) se sirve entero y con las inserciones en su lugar.
     *
     * Protege contra el backtracking de las expresiones regulares: sobre 3,5 MB un `preg_*` puede devolver null y dejar la página en blanco.
     *
     * @return void
     */
    public function test_sirve_un_archivo_de_3_5_mb(): void
    {
        $fuente = base64_encode(str_repeat('0123456789abcdef', 3 * 1024 * 1024 / 16 * 3 / 4));
        $titulo = htmlspecialchars('Corralon Omega 2026: tu año', ENT_QUOTES, 'UTF-8');
        $html   = '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>' . $titulo . '</title>'
            . '<style>@font-face{font-family:G;src:url(data:font/woff2;base64,' . $fuente . ') format("woff2")}</style></head>'
            . '<body><p>' . self::CENTINELA . '</p><script>var s="x";</script></body></html>';
        $this->assertGreaterThan(3 * 1024 * 1024, strlen($html));

        $recap = $this->publicar('Corralon Omega', $html, 6300);

        $respuesta = $this->get('/recap/' . $recap['token']);
        $respuesta->assertStatus(200);
        $cuerpo = $respuesta->getContent();

        $this->assertGreaterThan(strlen($html), strlen($cuerpo));
        $this->assertLessThan(strlen($html) + 20000, strlen($cuerpo), 'Sólo se agregan las etiquetas y el aviso.');
        $this->assertStringContainsString('og:title', substr($cuerpo, 0, 4096));
        $this->assertSame(1, substr_count($cuerpo, 'sendBeacon'));
        $this->assertStringContainsString($fuente, $cuerpo, 'El contenido original llega intacto.');
        $this->assertStringEndsWith('</body></html>', $cuerpo);

        // El robot de vista previa, con el mismo archivo enorme, recibe una página chica.
        $robot = $this->get('/recap/' . $recap['token'], ['User-Agent' => 'WhatsApp/2.23.20.0 A']);
        $this->assertLessThan(5120, strlen($robot->getContent()));
    }

    /* ------------------------------------------------------------------------------------------
     | CA5 — robots de vista previa
     |----------------------------------------------------------------------------------------- */

    /**
     * Un robot de vista previa recibe una página mínima con las etiquetas og y NUNCA los datos del recap; ver no cuenta como vista.
     *
     * @return void
     */
    public function test_robot_recibe_solo_la_vista_previa(): void
    {
        $recap = $this->publicar('Ferreteria Aurora');

        $robot = $this->get('/recap/' . $recap['token'], ['User-Agent' => 'WhatsApp/2.23.20.0 A']);

        $robot->assertStatus(200);
        $cuerpo = $robot->getContent();
        $this->assertLessThan(5120, strlen($cuerpo));
        $this->assertStringContainsString('og:title', $cuerpo);
        $this->assertStringContainsString('Ferreteria Aurora: tu 2026 en ComercioCity', $cuerpo);
        $this->assertStringContainsString('og:description', $cuerpo);
        $this->assertStringContainsString('Un repaso de tu año, listo para ver.', $cuerpo);
        $this->assertStringContainsString('og:image', $cuerpo);
        $this->assertStringContainsString('/recap-portada', $cuerpo);
        $this->assertStringNotContainsString(self::CENTINELA, $cuerpo);
        $this->assertStringNotContainsString('sendBeacon', $cuerpo);
        $this->assert_sin_cookies($robot);
        $robot->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

        // Un navegador común: la página completa. Ni uno ni otro cuentan como vista.
        $this->get('/recap/' . $recap['token'], ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/120.0'])->assertStatus(200);
        $fila = $this->fila($recap['client']->id);
        $this->assertSame(0, (int) $fila->views_count);
        $this->assertNull($fila->first_viewed_at);
    }

    /**
     * Todos los robots de la lista reciben la página mínima; "WhatsApp/" en el medio del agente NO es un robot.
     *
     * @return void
     */
    public function test_los_robots_de_la_lista_y_el_ancla_de_whatsapp(): void
    {
        $recap = $this->publicar('Ferreteria Aurora');

        $robots = ['facebookexternalhit/1.1', 'Facebot', 'Twitterbot/1.0', 'TelegramBot (like TwitterBot)', 'Slackbot-LinkExpanding 1.0',
            'LinkedInBot/1.0', 'Mozilla/5.0 (compatible; Discordbot/2.0)', 'Mozilla/5.0 (compatible; Googlebot/2.1)', 'Mozilla/5.0 (compatible; bingbot/2.0)'];

        foreach ($robots as $agente) {
            $cuerpo = $this->get('/recap/' . $recap['token'], ['User-Agent' => $agente])->getContent();
            $this->assertStringNotContainsString(self::CENTINELA, $cuerpo, 'El robot ' . $agente . ' no puede recibir los datos.');
            $this->assertStringContainsString('og:title', $cuerpo);
        }

        $humano = $this->get('/recap/' . $recap['token'], ['User-Agent' => 'Mozilla/5.0 (Linux) MiWhatsApp/1.0']);
        $this->assertStringContainsString(self::CENTINELA, $humano->getContent(), '"WhatsApp/" en el medio del agente no es un robot.');
    }

    /**
     * El nombre del negocio se escapa en las etiquetas: nada de HTML suelto en la vista previa.
     *
     * @return void
     */
    public function test_escapa_el_nombre(): void
    {
        $nombre = 'Panaderia <b>Z</b> & "Hijos"';
        $recap  = $this->publicar($nombre, null, 6400);

        $robot  = $this->get('/recap/' . $recap['token'], ['User-Agent' => 'WhatsApp/2.23.20.0 A'])->getContent();
        $this->assertStringNotContainsString('<b>Z</b>', $robot);
        $this->assertStringContainsString(e($nombre . ': tu 2026 en ComercioCity'), $robot);

        $completa = $this->get('/recap/' . $recap['token'])->getContent();
        $this->assertStringNotContainsString('<b>Z</b>', substr($completa, 0, 4096));
        $this->assertStringContainsString(e($nombre . ': tu 2026 en ComercioCity'), substr($completa, 0, 4096));
    }

    /* ------------------------------------------------------------------------------------------
     | CA6 — la vista
     |----------------------------------------------------------------------------------------- */

    /**
     * Ver la página (GET, con o sin ?prueba=1) no cuenta como visto.
     *
     * @return void
     */
    public function test_ver_la_pagina_no_cuenta(): void
    {
        $recap = $this->publicar();

        $this->get('/recap/' . $recap['token'])->assertStatus(200);
        $this->get('/recap/' . $recap['token'] . '?prueba=1')->assertStatus(200);

        $fila = $this->fila($recap['client']->id);
        $this->assertSame(0, (int) $fila->views_count);
        $this->assertNull($fila->first_viewed_at);
        $this->assertNull($fila->last_viewed_at);
    }

    /**
     * El primer POST …/visto da 204, marca visto y encola UN push; el segundo sube vistas a 2 y no encola otro.
     *
     * @return void
     */
    public function test_primer_visto_encola_un_push(): void
    {
        $recap   = $this->publicar();
        $version = (int) $this->fila($recap['client']->id)->state_version;

        // Se descartan los pushes de la publicación: lo que interesa es lo que encola la vista.
        Queue::fake();

        $primero = $this->post('/recap/' . $recap['token'] . '/visto', [], ['Origin' => 'null']);
        $primero->assertStatus(204);
        $this->assert_sin_cookies($primero);

        $fila = $this->fila($recap['client']->id);
        $this->assertSame(1, (int) $fila->views_count);
        $this->assertNotNull($fila->first_viewed_at);
        $this->assertNotNull($fila->last_viewed_at);
        $this->assertSame($version + 1, (int) $fila->state_version, 'La primera vista sube la versión del estado.');
        Queue::assertPushed(SyncClientRecapJob::class, 1);
        Queue::assertPushed(SyncClientRecapJob::class, function ($job) {
            return $job->connection === 'database';
        });

        $segundo = $this->post('/recap/' . $recap['token'] . '/visto', [], ['Origin' => 'null']);
        $segundo->assertStatus(204);

        $fila = $this->fila($recap['client']->id);
        $this->assertSame(2, (int) $fila->views_count);
        $this->assertSame($version + 1, (int) $fila->state_version, 'Las vistas siguientes no suben la versión.');
        Queue::assertPushed(SyncClientRecapJob::class, 1);
    }

    /**
     * Con ?prueba=1 la página no trae el aviso de visto (para revisarla sin marcarla); sin él, sí.
     *
     * @return void
     */
    public function test_modo_prueba_no_avisa(): void
    {
        $recap = $this->publicar();

        $normal = $this->get('/recap/' . $recap['token'])->getContent();
        $this->assertStringContainsString('sendBeacon', $normal);
        $this->assertStringContainsString('pointerup', $normal);
        $this->assertStringContainsString('isTrusted', $normal);

        $prueba = $this->get('/recap/' . $recap['token'] . '?prueba=1')->getContent();
        $this->assertStringNotContainsString('sendBeacon', $prueba);
        $this->assertStringNotContainsString('/visto', $prueba);
        $this->assertStringContainsString(self::CENTINELA, $prueba);
        $this->assertStringContainsString('og:title', substr($prueba, 0, 4096));
    }

    /* ------------------------------------------------------------------------------------------
     | CA7 — los 404
     |----------------------------------------------------------------------------------------- */

    /**
     * Código inexistente, mal formado, dado de baja, con otra mayúscula y con el archivo faltante: 404 con cuerpo y cabeceras idénticos.
     *
     * @return void
     */
    public function test_los_404_son_identicos(): void
    {
        $vivo  = $this->publicar('Ferreteria Aurora', null, 6501);
        $baja  = $this->publicar('Libreria Delta', null, 6502);
        $falta = $this->publicar('Kiosco Epsilon', null, 6503);

        // Dado de baja.
        $this->deleteJson('/api/claude/clients/' . $baja['client']->id . '/recaps/2026', [], ['X-Claude-Task-Key' => self::CLAVE])->assertStatus(200);

        // Archivo faltante (alguien lo borró del disco).
        foreach (Storage::disk('local')->allFiles('recaps') as $archivo) {
            if (Storage::disk('local')->get($archivo) === $this->html_de_prueba('Kiosco Epsilon')) {
                Storage::disk('local')->delete($archivo);
            }
        }

        // Con otra mayúscula: la base compara sin distinguirlas, el código tiene que rechazarlo igual.
        $otra_capitalizacion = strtolower($vivo['token']) === $vivo['token'] ? strtoupper($vivo['token']) : strtolower($vivo['token']);
        $this->assertNotSame($vivo['token'], $otra_capitalizacion);

        $casos = [
            'inexistente'      => 'abcdefghijklmnopqrstuvwx',
            'mal formado'      => 'abc',
            'con símbolos'     => 'abcdefghijklmnopqrstuv..',
            'largo'            => str_repeat('a', 200),
            'dado de baja'     => $baja['token'],
            'otra mayúscula'   => $otra_capitalizacion,
            'archivo faltante' => $falta['token'],
        ];

        $referencia = null;
        foreach ($casos as $nombre => $codigo) {
            $respuesta = $this->get('/recap/' . $codigo);

            $respuesta->assertStatus(404);
            $this->assert_sin_cookies($respuesta);
            $this->assertStringContainsString('Este link ya no está disponible', $respuesta->getContent(), $nombre);
            $this->assertStringNotContainsString(self::CENTINELA, $respuesta->getContent());
            $respuesta->assertHeader('Cache-Control', 'no-store, private');
            $respuesta->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

            $actual = ['cuerpo' => $respuesta->getContent(), 'cabeceras' => $this->cabeceras_estables($respuesta)];
            if ($referencia === null) {
                $referencia = $actual;
            }
            $this->assertSame($referencia, $actual, 'El 404 de "' . $nombre . '" tiene que ser idéntico a los demás.');
        }

        // Un robot con un código malo recibe el mismo 404 (no una vista previa).
        $robot = $this->get('/recap/abcdefghijklmnopqrstuvwx', ['User-Agent' => 'WhatsApp/2.23.20.0 A']);
        $robot->assertStatus(404);
        $this->assertSame($referencia['cuerpo'], $robot->getContent());

        // El aviso de visto de un código que no vale también es 404, y no cuenta nada.
        $this->post('/recap/' . $baja['token'] . '/visto')->assertStatus(404);
        $this->post('/recap/abcdefghijklmnopqrstuvwx/visto')->assertStatus(404);
        $this->post('/recap/' . $otra_capitalizacion . '/visto')->assertStatus(404);
        $this->assertSame(0, (int) $this->fila($vivo['client']->id)->views_count);
    }

    /**
     * Después de una baja, publicar de nuevo da un código distinto y el viejo sigue en 404.
     *
     * @return void
     */
    public function test_la_baja_cambia_el_codigo(): void
    {
        $recap = $this->publicar('Verduleria Eta', null, 6600);
        $this->get('/recap/' . $recap['token'])->assertStatus(200);

        $this->deleteJson('/api/claude/clients/' . $recap['client']->id . '/recaps/2026', [], ['X-Claude-Task-Key' => self::CLAVE])->assertStatus(200);
        $this->get('/recap/' . $recap['token'])->assertStatus(404);

        $nuevo = $this->post('/api/claude/clients/' . $recap['client']->id . '/recaps/2026', [
            'archivo' => UploadedFile::fake()->createWithContent('recap.html', $this->html_de_prueba('Verduleria Eta')),
            'nombre'  => 'Verduleria Eta',
            'user_id' => 6600,
        ], ['X-Claude-Task-Key' => self::CLAVE, 'Accept' => 'application/json']);
        $nuevo->assertStatus(201);
        $token_nuevo = substr($nuevo->json('recap.url'), strrpos($nuevo->json('recap.url'), '/') + 1);

        $this->assertNotSame($recap['token'], $token_nuevo);
        $this->get('/recap/' . $token_nuevo)->assertStatus(200);
        $this->get('/recap/' . $recap['token'])->assertStatus(404);
    }

    /* ------------------------------------------------------------------------------------------
     | Ronda 2 — `file_path` con una forma que el servicio nunca genera
     |----------------------------------------------------------------------------------------- */

    /**
     * Si `file_path` no tiene la forma exacta `recaps/<40 alfanuméricos>.html` (alguien lo escribió por otra vía), el recap no se sirve
     * (404 uniforme, también para robots), no se borra ese archivo al dar de baja ni al reemplazar, y el otro archivo nunca se lee.
     *
     * @return void
     */
    public function test_un_file_path_raro_no_se_sirve_ni_se_borra(): void
    {
        $rutas_raras = [
            'otro/secreto.txt',
            'recaps/../otro/secreto.txt',
            'recaps/' . str_repeat('a', 39) . '.html',
            'recaps/' . str_repeat('a', 41) . '.html',
            'recaps/' . str_repeat('a', 40) . '.htm',
            'recaps/' . str_repeat('a', 38) . '/.html',
            '/recaps/' . str_repeat('a', 40) . '.html',
        ];

        // El 404 de referencia: el de un código que no existe.
        $referencia = $this->get('/recap/abcdefghijklmnopqrstuvwx')->getContent();

        foreach ($rutas_raras as $indice => $ruta) {
            $recap = $this->publicar('Negocio ' . $indice, null, 6700 + $indice);
            // Con `..` el disco no deja escribir: el archivo ajeno vive en `otro/secreto.txt` y la fila apunta a él por el camino torcido.
            $donde = strpos($ruta, '..') !== false ? 'otro/secreto.txt' : $ruta;
            Storage::disk('local')->put($donde, 'SECRETO-AJENO-' . $indice);
            DB::table('client_recaps')->where('client_id', $recap['client']->id)->update(['file_path' => $ruta]);

            foreach ([null, 'WhatsApp/2.23.20.0 A'] as $agente) {
                $respuesta = $this->get('/recap/' . $recap['token'], $agente === null ? [] : ['User-Agent' => $agente]);
                $respuesta->assertStatus(404);
                $this->assertSame($referencia, $respuesta->getContent(), $ruta);
                $this->assertStringNotContainsString('SECRETO-AJENO', $respuesta->getContent());
            }

            // Reemplazar tampoco borra el archivo ajeno (y deja un archivo propio válido).
            $this->post('/api/claude/clients/' . $recap['client']->id . '/recaps/2026', [
                'archivo' => UploadedFile::fake()->createWithContent('recap.html', $this->html_de_prueba('Negocio ' . $indice)),
                'nombre'  => 'Negocio ' . $indice,
                'user_id' => 6700 + $indice,
            ], ['X-Claude-Task-Key' => self::CLAVE, 'Accept' => 'application/json'])->assertStatus(200);
            $this->assertSame('SECRETO-AJENO-' . $indice, Storage::disk('local')->get($donde), 'El reemplazo borró un archivo ajeno: ' . $ruta);

            // Si la fila vuelve a apuntar al archivo ajeno, dar de baja tampoco lo borra.
            DB::table('client_recaps')->where('client_id', $recap['client']->id)->update(['file_path' => $ruta]);
            $this->deleteJson('/api/claude/clients/' . $recap['client']->id . '/recaps/2026', [], ['X-Claude-Task-Key' => self::CLAVE])->assertStatus(200);
            $this->assertSame('SECRETO-AJENO-' . $indice, Storage::disk('local')->get($donde), 'La baja borró un archivo ajeno: ' . $ruta);
        }
    }

    /* ------------------------------------------------------------------------------------------
     | Imagen de vista previa y tope de pedidos
     |----------------------------------------------------------------------------------------- */

    /**
     * `GET /recap-portada` entrega la imagen de vista previa: JPEG 1200x630 de menos de 300 KB, cacheable un día y sin cookies.
     *
     * @return void
     */
    public function test_la_portada_es_un_jpeg_chico_y_cacheable(): void
    {
        $respuesta = $this->get('/recap-portada');

        $respuesta->assertStatus(200);
        $respuesta->assertHeader('Content-Type', 'image/jpeg');
        $cache = (string) $respuesta->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cache);
        $this->assertStringContainsString('max-age=86400', $cache);
        $this->assert_sin_cookies($respuesta);

        // El archivo que se sirve: 1200x630, JPEG real, menos de 300 KB.
        $ruta = resource_path('recap/portada.jpg');
        $this->assertFileExists($ruta);
        $this->assertLessThan(300 * 1024, filesize($ruta));
        $medidas = getimagesize($ruta);
        $this->assertSame([1200, 630], [$medidas[0], $medidas[1]]);
        $this->assertSame(IMAGETYPE_JPEG, $medidas[2]);
    }

    /**
     * El tope de pedidos por minuto: pasado el límite, 429 sin cookies (y el 404 anterior tampoco las dejaba).
     *
     * @return void
     */
    public function test_el_tope_da_429_sin_cookies(): void
    {
        $ultimo = null;
        for ($i = 0; $i < 61; $i++) {
            $ultimo = $this->get('/recap/abcdefghijklmnopqrstuvwx');
            if ($i < 60) {
                $this->assertSame(404, $ultimo->getStatusCode(), 'El pedido ' . ($i + 1) . ' todavía está dentro del tope.');
            }
        }

        $this->assertSame(429, $ultimo->getStatusCode());
        $this->assert_sin_cookies($ultimo);
    }
}
