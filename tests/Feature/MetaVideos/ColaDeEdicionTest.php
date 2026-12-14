<?php

namespace Tests\Feature\MetaVideos;

use App\Jobs\AvisarEstadoDeVideoAlErpJob;
use App\Models\Admin;
use App\Models\Client;
use App\Models\MetaVideoEdicion;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\IaApp\BaseDeLaAppIa;

/**
 * La cola de edición de Lucas sobre el video crudo (misión `meta-campanas-agente`, etapa E4; criterio E4-CA3 y
 * contrato V6 del PLAN §E4.3). La subida del crudo desde el ERP (V1 a V5) está en `SubidaDesdeElErpTest`.
 *
 * ============================================================================================================
 * LO QUE ESTE ARCHIVO FIJA (nombres exactos)
 * ============================================================================================================
 *
 * Rutas de la PC de Lucas con Claude Code (middleware `claude.task.key`, header `X-Claude-Task-Key`; molde `ia-imagenes`):
 *   GET  claude/meta-videos/pendientes                       {videos:[{id, uuid, client_id, nombre_archivo, bytes, mime, etapa, guion, notas, estado}]}
 *                                                            sólo los `en_cola` y los `editando` con el lease vencido.
 *   POST claude/meta-videos/{id}/reservar                    {worker_id, lease_token?} -> 200 {id, uuid, estado:'editando', lease_token, lease_expires_at}
 *                                                            409 {code:'no_en_cola'} · 423 {code:'reservado_por_otro'} si otro worker tiene el lease vigente
 *   GET  claude/meta-videos/{id}/crudo                       baja el crudo (con rangos); 404 si ya se borró
 *   POST claude/meta-videos/{id}/editado/iniciar             {lease_token, bytes} -> 200 {parte_bytes, partes_totales, partes_recibidas:int[]}
 *   POST claude/meta-videos/{id}/editado/partes              multipart {lease_token, indice, sha256, parte} -> 200 {indice, recibidas}
 *   POST claude/meta-videos/{id}/editado/completar           {lease_token, duracion_segundos?} -> 200 {estado:'editado', sha256}; 409 {error, faltan}
 *   POST claude/meta-videos/{id}/rechazar                    {nota, lease_token?} -> 200 {estado:'rechazado'}; 422 sin nota; 409 si está `subiendo`
 *   Sin lease válido en iniciar/partes/completar: 423 {code:'lease_invalido'}.
 *
 * Rutas de admin-spa (sanctum, mismas formas y mismos códigos, prefijo `admin/meta-videos`):
 *   GET  admin/meta-videos                                   {videos:[...]} (todos los estados salvo `subiendo`, los más nuevos primero)
 *   POST admin/meta-videos/{id}/reservar · .../editado/iniciar · .../editado/partes · .../editado/completar · .../rechazar
 *   GET  admin/meta-videos/{id}/crudo/enlace                 {url, vence_at}: URL firmada para descargar el crudo desde el navegador.
 *
 * Ciclo de estados: subiendo -> en_cola -> editando (lease) -> editado | rechazado.
 * Lease: `config('services.meta_videos.lease_minutos')` (por defecto 60); el test lo baja a 10.
 * Tamaño de parte: `config('services.meta_videos.parte_bytes')`, acá 4096 (ver `SubidaDesdeElErpTest`).
 *
 * Aviso al ERP (V6): `App\Jobs\AvisarEstadoDeVideoAlErpJob` (constructor con el id de la edición y accesor `edicion_id()`), POST
 * `{api del cliente}/api/admin-sync/meta-videos/{uuid}/estado` JSON `{estado, nota?, bytes?, duracion_segundos?}` con
 * `X-Admin-Api-Key` = `clients.api_key`. Si responde 200 `{ok:true}` queda `avisado_at`; con un fallo (5xx, sin conexión)
 * sube `aviso_intentos` y deja `aviso_proximo_at` a futuro, sin cambiar el estado del video.
 *
 * Limpieza: comando `meta-videos:limpiar`, borra el crudo de lo `editado`/`rechazado` hace 30 días o más y deja
 * `crudo_borrado_at`; el editado no se toca y un crudo todavía `en_cola` tampoco.
 */
class ColaDeEdicionTest extends BaseDeLaAppIa
{
    /** Tamaño de parte de los tests. */
    const PARTE_CHICA = 4096;

    /** Tamaño del crudo: 3 partes. */
    const CRUDO_CHICO = 10000;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'services.meta_videos.parte_bytes'  => self::PARTE_CHICA,
            'services.meta_videos.lease_minutos' => 10,
        ]);
    }

    /**
     * @param Client $client
     *
     * @return array<string, string>
     */
    private function clave(Client $client): array
    {
        return ['X-Admin-Api-Key' => (string) $client->inbound_api_key, 'Accept' => 'application/json'];
    }

    /**
     * @param int    $bytes
     * @param string $semilla
     *
     * @return string
     */
    private function contenido(int $bytes, string $semilla = 'crudo'): string
    {
        $bloque = hash('sha256', $semilla, true);

        return substr(str_repeat($bloque, (int) ceil($bytes / 32)), 0, $bytes);
    }

    /**
     * Sube un crudo completo por V1 a V3 y devuelve la fila, ya `en_cola`.
     *
     * @param Client $client
     *
     * @return MetaVideoEdicion
     */
    private function crudo_en_cola(Client $client): MetaVideoEdicion
    {
        $uuid      = (string) Str::uuid();
        $contenido = $this->contenido(self::CRUDO_CHICO);

        $this->postJson('/api/inbound/meta-videos', [
            'uuid' => $uuid, 'nombre_archivo' => 'crudo.mp4', 'bytes' => self::CRUDO_CHICO, 'mime' => 'video/mp4',
            'etapa' => 'frio', 'guion' => 'Guion del reel.', 'notas' => 'Sin música.',
        ], $this->clave($client))->assertStatus(201);

        foreach (str_split($contenido, self::PARTE_CHICA) as $indice => $trozo) {
            $this->post('/api/inbound/meta-videos/' . $uuid . '/partes', [
                'indice' => $indice, 'sha256' => hash('sha256', $trozo),
                'parte'  => File::createWithContent('p' . $indice . '.bin', $trozo),
            ], $this->clave($client))->assertOk();
        }
        $this->postJson('/api/inbound/meta-videos/' . $uuid . '/completar', [], $this->clave($client))->assertOk();

        return MetaVideoEdicion::where('uuid', $uuid)->firstOrFail();
    }

    /**
     * @return array<string, string>
     */
    private function headers_lucas(): array
    {
        return $this->headers_claude();
    }

    /**
     * Reserva por la PC de Lucas.
     *
     * @param int         $id
     * @param string      $worker
     * @param string|null $token
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function reservar(int $id, string $worker = 'pc-lucas', ?string $token = null)
    {
        $cuerpo = ['worker_id' => $worker];
        if ($token !== null) {
            $cuerpo['lease_token'] = $token;
        }

        return $this->postJson('/api/claude/meta-videos/' . $id . '/reservar', $cuerpo, $this->headers_lucas());
    }

    /**
     * Sube el editado entero (iniciar, partes, completar) contra `$base` (`claude/meta-videos` o `admin/meta-videos`).
     *
     * @param string               $base
     * @param int                  $id
     * @param string               $token
     * @param string               $editado
     * @param array<string,string> $headers
     * @param int|null             $duracion
     *
     * @return \Illuminate\Testing\TestResponse La respuesta de `completar`.
     */
    private function subir_editado(string $base, int $id, string $token, string $editado, array $headers, ?int $duracion = 42)
    {
        $this->postJson('/api/' . $base . '/' . $id . '/editado/iniciar', ['lease_token' => $token, 'bytes' => strlen($editado)], $headers)
            ->assertOk()->assertJson(['parte_bytes' => self::PARTE_CHICA, 'partes_totales' => 3, 'partes_recibidas' => []]);

        foreach (str_split($editado, self::PARTE_CHICA) as $indice => $trozo) {
            $this->post('/api/' . $base . '/' . $id . '/editado/partes', [
                'lease_token' => $token, 'indice' => $indice, 'sha256' => hash('sha256', $trozo),
                'parte'       => File::createWithContent('e' . $indice . '.bin', $trozo),
            ], $headers)->assertOk()->assertJson(['indice' => $indice, 'recibidas' => $indice + 1]);
        }

        $cuerpo = ['lease_token' => $token];
        if ($duracion !== null) {
            $cuerpo['duracion_segundos'] = $duracion;
        }

        return $this->postJson('/api/' . $base . '/' . $id . '/editado/completar', $cuerpo, $headers);
    }

    /* ---------------------------------------------------------------------------------- la cola y el lease */

    public function test_las_rutas_de_la_pc_de_lucas_piden_la_clave_de_claude(): void
    {
        $this->getJson('/api/claude/meta-videos/pendientes')->assertStatus(401);
        $this->postJson('/api/claude/meta-videos/1/reservar', ['worker_id' => 'x'])->assertStatus(401);
        $this->getJson('/api/claude/meta-videos/pendientes', ['X-Claude-Task-Key' => 'otra'])->assertStatus(401);
    }

    public function test_pendientes_lista_lo_que_esta_en_cola_y_no_lo_que_sigue_subiendo(): void
    {
        $client   = $this->crear_cliente('pend');
        $en_cola  = $this->crudo_en_cola($client);
        $subiendo = (string) Str::uuid();
        $this->postJson('/api/inbound/meta-videos', [
            'uuid' => $subiendo, 'nombre_archivo' => 'a.mp4', 'bytes' => 100, 'mime' => 'video/mp4',
        ], $this->clave($client))->assertStatus(201);

        $respuesta = $this->getJson('/api/claude/meta-videos/pendientes', $this->headers_lucas())->assertOk();

        $this->assertSame([$en_cola->id], array_column($respuesta->json('videos'), 'id'));
        $respuesta->assertJsonPath('videos.0.uuid', $en_cola->uuid)
            ->assertJsonPath('videos.0.client_id', $client->id)
            ->assertJsonPath('videos.0.nombre_archivo', 'crudo.mp4')
            ->assertJsonPath('videos.0.bytes', self::CRUDO_CHICO)
            ->assertJsonPath('videos.0.guion', 'Guion del reel.')
            ->assertJsonPath('videos.0.estado', 'en_cola');
    }

    public function test_reservar_deja_el_video_editando_con_lease_y_lo_saca_de_pendientes(): void
    {
        $client = $this->crear_cliente('reserva');
        $video  = $this->crudo_en_cola($client);

        $respuesta = $this->reservar($video->id)->assertOk()
            ->assertJsonPath('estado', 'editando')->assertJsonPath('uuid', $video->uuid)
            ->assertJsonStructure(['id', 'uuid', 'estado', 'lease_token', 'lease_expires_at']);
        $this->assertGreaterThanOrEqual(32, strlen($respuesta->json('lease_token')));

        $video->refresh();
        $this->assertSame('editando', $video->estado);
        $this->assertSame('pc-lucas', $video->worker_id);
        $this->assertNotNull($video->lease_expires_at);

        $this->getJson('/api/claude/meta-videos/pendientes', $this->headers_lucas())
            ->assertOk()->assertExactJson(['videos' => []]);

        // El estado se ve desde el ERP (V4).
        $this->getJson('/api/inbound/meta-videos/' . $video->uuid, $this->clave($client))
            ->assertOk()->assertJsonPath('estado', 'editando');
    }

    public function test_el_lease_lo_tiene_un_solo_worker_se_renueva_con_su_token_y_vence(): void
    {
        $client = $this->crear_cliente('lease');
        $video  = $this->crudo_en_cola($client);

        $token = $this->reservar($video->id)->assertOk()->json('lease_token');

        // Otro worker no puede tomarlo mientras el lease está vigente.
        $this->reservar($video->id, 'otra-pc')->assertStatus(423)->assertJsonPath('code', 'reservado_por_otro');
        // Y el mismo worker, con su token, lo renueva (mismo token).
        $this->reservar($video->id, 'pc-lucas', $token)->assertOk()->assertJsonPath('lease_token', $token);

        // Vencido el lease (10 min), vuelve a pendientes y otro lo toma con un token nuevo.
        $this->travel(11)->minutes();
        $this->assertContains($video->id, array_column(
            $this->getJson('/api/claude/meta-videos/pendientes', $this->headers_lucas())->json('videos'), 'id'
        ));
        $nuevo = $this->reservar($video->id, 'otra-pc')->assertOk()->json('lease_token');
        $this->assertNotSame($token, $nuevo);

        // El token viejo ya no sirve para subir el editado.
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/iniciar', ['lease_token' => $token, 'bytes' => 100], $this->headers_lucas())
            ->assertStatus(423)->assertJsonPath('code', 'lease_invalido');
    }

    public function test_no_se_reserva_lo_que_no_esta_en_cola(): void
    {
        $client   = $this->crear_cliente('nocola');
        $subiendo = (string) Str::uuid();
        $this->postJson('/api/inbound/meta-videos', [
            'uuid' => $subiendo, 'nombre_archivo' => 'a.mp4', 'bytes' => 100, 'mime' => 'video/mp4',
        ], $this->clave($client))->assertStatus(201);
        $fila = MetaVideoEdicion::where('uuid', $subiendo)->firstOrFail();

        $this->reservar($fila->id)->assertStatus(409)->assertJsonPath('code', 'no_en_cola');
        $this->reservar(999999)->assertStatus(404);
    }

    public function test_el_crudo_se_baja_por_la_ruta_de_la_pc_con_la_clave_y_con_rangos(): void
    {
        $client = $this->crear_cliente('bajar');
        $video  = $this->crudo_en_cola($client);

        $this->get('/api/claude/meta-videos/' . $video->id . '/crudo')->assertStatus(401);

        $this->get('/api/claude/meta-videos/' . $video->id . '/crudo', $this->headers_lucas())
            ->assertStatus(200)->assertHeader('Content-Length', (string) self::CRUDO_CHICO);
        $this->get('/api/claude/meta-videos/' . $video->id . '/crudo', $this->headers_lucas() + ['Range' => 'bytes=0-99'])
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-99/' . self::CRUDO_CHICO);
    }

    /* ----------------------------------------------------------------- subir el editado y avisar al ERP */

    public function test_subir_el_editado_por_partes_y_completar_lo_deja_editado_y_despacha_el_aviso(): void
    {
        Queue::fake();
        $client  = $this->crear_cliente('editado');
        $video   = $this->crudo_en_cola($client);
        $token   = $this->reservar($video->id)->json('lease_token');
        $editado = $this->contenido(9000, 'editado') . 'fin';

        $this->subir_editado('claude/meta-videos', $video->id, $token, $editado, $this->headers_lucas(), 42)
            ->assertOk()->assertExactJson(['estado' => 'editado', 'sha256' => hash('sha256', $editado)]);

        $video->refresh();
        $this->assertSame('editado', $video->estado);
        $this->assertSame(strlen($editado), (int) $video->editado_bytes);
        $this->assertSame(42, (int) $video->editado_duracion_segundos);
        $this->assertNotNull($video->editado_path);
        $this->assertSame($editado, Storage::disk('local')->get($video->editado_path));
        // El lease se libera y las partes del editado se borran: quedan sólo el crudo y el editado.
        $this->assertNull($video->lease_expires_at);
        $this->assertEqualsCanonicalizing([$video->crudo_path, $video->editado_path], Storage::disk('local')->allFiles());

        Queue::assertPushed(AvisarEstadoDeVideoAlErpJob::class, 1);
        Queue::assertPushed(AvisarEstadoDeVideoAlErpJob::class, function (AvisarEstadoDeVideoAlErpJob $job) use ($video) {
            return $job->edicion_id() === (int) $video->id;
        });

        // Completar de nuevo con el mismo lease no despacha otro aviso ni cambia nada.
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/completar', ['lease_token' => $token], $this->headers_lucas());
        Queue::assertPushed(AvisarEstadoDeVideoAlErpJob::class, 1);
    }

    public function test_el_editado_sin_lease_o_con_partes_malas_o_faltantes_se_rechaza(): void
    {
        $client = $this->crear_cliente('editadomalo');
        $video  = $this->crudo_en_cola($client);
        $token  = $this->reservar($video->id)->json('lease_token');
        $trozo  = $this->contenido(self::PARTE_CHICA, 'editado');
        $base   = '/api/claude/meta-videos/' . $video->id . '/editado';

        // Sin lease_token o con uno ajeno: 423 lease_invalido.
        $this->postJson($base . '/iniciar', ['lease_token' => str_repeat('z', 64), 'bytes' => 9000], $this->headers_lucas())
            ->assertStatus(423)->assertJsonPath('code', 'lease_invalido');
        $this->post($base . '/partes', [
            'lease_token' => str_repeat('z', 64), 'indice' => 0, 'sha256' => hash('sha256', $trozo),
            'parte' => File::createWithContent('x.bin', $trozo),
        ], $this->headers_lucas())->assertStatus(423)->assertJsonPath('code', 'lease_invalido');
        $this->postJson($base . '/completar', ['lease_token' => str_repeat('z', 64)], $this->headers_lucas())
            ->assertStatus(423)->assertJsonPath('code', 'lease_invalido');

        $this->postJson($base . '/iniciar', ['lease_token' => $token, 'bytes' => 9000], $this->headers_lucas())->assertOk();

        // sha que no coincide: 422.
        $this->post($base . '/partes', [
            'lease_token' => $token, 'indice' => 0, 'sha256' => hash('sha256', 'otra'),
            'parte' => File::createWithContent('x.bin', $trozo),
        ], $this->headers_lucas())->assertStatus(422);

        // Sólo la parte 0 y se intenta completar: 409 con las que faltan (9000 = 4096 + 4096 + 808).
        $this->post($base . '/partes', [
            'lease_token' => $token, 'indice' => 0, 'sha256' => hash('sha256', $trozo),
            'parte' => File::createWithContent('x.bin', $trozo),
        ], $this->headers_lucas())->assertOk();
        $this->postJson($base . '/completar', ['lease_token' => $token], $this->headers_lucas())
            ->assertStatus(409)->assertJsonPath('faltan', [1, 2]);

        $this->assertSame('editando', $video->fresh()->estado);
    }

    public function test_el_aviso_v6_al_erp_lleva_la_clave_del_cliente_el_estado_y_los_datos_del_editado(): void
    {
        Queue::fake();
        $client  = $this->crear_cliente('aviso');
        $video   = $this->crudo_en_cola($client);
        $token   = $this->reservar($video->id)->json('lease_token');
        $editado = $this->contenido(9000, 'editado') . 'fin';
        $this->subir_editado('claude/meta-videos', $video->id, $token, $editado, $this->headers_lucas(), 42)->assertOk();

        $url = $this->base($client) . '/api/admin-sync/meta-videos/' . $video->uuid . '/estado';
        $this->fakear([$url => Http::response(['ok' => true], 200)]);

        app()->call([new AvisarEstadoDeVideoAlErpJob($video->id), 'handle']);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $pedido) use ($url, $client, $editado) {
            return $pedido->method() === 'POST'
                && $pedido->url() === $url
                && $pedido->header('X-Admin-Api-Key')[0] === $client->api_key
                && $pedido['estado'] === 'editado'
                && (int) $pedido['bytes'] === strlen($editado)
                && (int) $pedido['duracion_segundos'] === 42;
        });

        $video->refresh();
        $this->assertNotNull($video->avisado_at);
        $this->assertSame(1, (int) $video->aviso_intentos);
        $this->assertNull($video->aviso_proximo_at);
        $this->assertSame('editado', $video->estado);
    }

    public function test_un_aviso_fallido_se_reintenta_con_aviso_proximo_at_y_no_toca_el_estado(): void
    {
        Queue::fake();
        $client  = $this->crear_cliente('reintento');
        $video   = $this->crudo_en_cola($client);
        $token   = $this->reservar($video->id)->json('lease_token');
        $this->subir_editado('claude/meta-videos', $video->id, $token, $this->contenido(9000, 'e'), $this->headers_lucas())->assertOk();

        $this->fakear([$this->base($client) . '/*' => Http::response('error', 503)]);

        app()->call([new AvisarEstadoDeVideoAlErpJob($video->id), 'handle']);

        $video->refresh();
        $this->assertSame('editado', $video->estado);
        $this->assertNull($video->avisado_at);
        $this->assertSame(1, (int) $video->aviso_intentos);
        $this->assertNotNull($video->aviso_proximo_at);
        $this->assertTrue($video->aviso_proximo_at->isFuture(), 'El próximo intento tiene que quedar a futuro.');
    }

    public function test_rechazar_pide_nota_deja_rechazado_con_la_nota_y_avisa_al_erp(): void
    {
        Queue::fake();
        $client = $this->crear_cliente('rechazo');
        $video  = $this->crudo_en_cola($client);

        // La nota es obligatoria.
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/rechazar', [], $this->headers_lucas())->assertStatus(422);
        $this->assertSame('en_cola', $video->fresh()->estado);

        $this->postJson('/api/claude/meta-videos/' . $video->id . '/rechazar', ['nota' => 'El audio está cortado, volvé a grabarlo.'], $this->headers_lucas())
            ->assertOk()->assertJsonPath('estado', 'rechazado');

        $video->refresh();
        $this->assertSame('rechazado', $video->estado);
        $this->assertSame('El audio está cortado, volvé a grabarlo.', $video->nota);
        Queue::assertPushed(AvisarEstadoDeVideoAlErpJob::class, 1);

        // El ERP lo ve por V4.
        $this->getJson('/api/inbound/meta-videos/' . $video->uuid, $this->clave($client))
            ->assertOk()->assertJsonPath('estado', 'rechazado')->assertJsonPath('nota', 'El audio está cortado, volvé a grabarlo.');

        // El aviso V6 lleva la nota.
        $url = $this->base($client) . '/api/admin-sync/meta-videos/' . $video->uuid . '/estado';
        $this->fakear([$url => Http::response(['ok' => true], 200)]);
        app()->call([new AvisarEstadoDeVideoAlErpJob($video->id), 'handle']);
        Http::assertSent(function (Request $pedido) use ($url, $client) {
            return $pedido->url() === $url
                && $pedido->header('X-Admin-Api-Key')[0] === $client->api_key
                && $pedido['estado'] === 'rechazado'
                && $pedido['nota'] === 'El audio está cortado, volvé a grabarlo.';
        });
        $this->assertNotNull($video->fresh()->avisado_at);
    }

    public function test_no_se_rechaza_lo_que_sigue_subiendo(): void
    {
        $client = $this->crear_cliente('rechazosub');
        $uuid   = (string) Str::uuid();
        $this->postJson('/api/inbound/meta-videos', [
            'uuid' => $uuid, 'nombre_archivo' => 'a.mp4', 'bytes' => 100, 'mime' => 'video/mp4',
        ], $this->clave($client))->assertStatus(201);
        $fila = MetaVideoEdicion::where('uuid', $uuid)->firstOrFail();

        $this->postJson('/api/claude/meta-videos/' . $fila->id . '/rechazar', ['nota' => 'x'], $this->headers_lucas())->assertStatus(409);
    }

    /* ---------------------------------------------------------------------------------- limpieza a 30 días */

    public function test_limpiar_borra_el_crudo_a_los_30_dias_y_deja_la_marca_sin_tocar_el_editado(): void
    {
        Queue::fake();
        $client = $this->crear_cliente('limpia');
        $editado = $this->crudo_en_cola($client);
        $token   = $this->reservar($editado->id)->json('lease_token');
        $this->subir_editado('claude/meta-videos', $editado->id, $token, $this->contenido(9000, 'e'), $this->headers_lucas())->assertOk();

        $rechazado = $this->crudo_en_cola($client);
        $this->postJson('/api/claude/meta-videos/' . $rechazado->id . '/rechazar', ['nota' => 'No sirve.'], $this->headers_lucas())->assertOk();

        // Un crudo que sigue en cola no se borra nunca por antigüedad (todavía nadie lo editó).
        $en_cola = $this->crudo_en_cola($client);

        $editado->refresh();
        $rechazado->refresh();
        $en_cola->refresh();

        // A los 29 días no se borra nada.
        $this->travel(29)->days();
        $this->assertSame(0, Artisan::call('meta-videos:limpiar'));
        $this->assertTrue(Storage::disk('local')->exists($editado->crudo_path));
        $this->assertTrue(Storage::disk('local')->exists($rechazado->crudo_path));
        $this->assertNull($editado->fresh()->crudo_borrado_at);

        // A los 31 sí: se va el crudo de lo editado y de lo rechazado.
        $this->travel(2)->days();
        $this->assertSame(0, Artisan::call('meta-videos:limpiar'));

        $this->assertFalse(Storage::disk('local')->exists($editado->crudo_path));
        $this->assertFalse(Storage::disk('local')->exists($rechazado->crudo_path));
        $this->assertNotNull($editado->fresh()->crudo_borrado_at);
        $this->assertNotNull($rechazado->fresh()->crudo_borrado_at);

        // El editado se queda, y el que seguía en cola también.
        $this->assertTrue(Storage::disk('local')->exists($editado->editado_path));
        $this->assertTrue(Storage::disk('local')->exists($en_cola->crudo_path));
        $this->assertNull($en_cola->fresh()->crudo_borrado_at);
        $this->assertSame('editado', $editado->fresh()->estado);

        // Correrlo otra vez no falla ni vuelve a marcar.
        $marca = $editado->fresh()->crudo_borrado_at;
        $this->assertSame(0, Artisan::call('meta-videos:limpiar'));
        $this->assertTrue($marca->equalTo($editado->fresh()->crudo_borrado_at));
    }

    /* ------------------------------------------------------------------------------- rutas de admin-spa */

    /**
     * Un admin para autenticar con Sanctum.
     *
     * @return Admin
     */
    private function admin(): Admin
    {
        $admin           = new Admin();
        $admin->name     = 'Lucas de prueba';
        $admin->email    = 'lucas-meta-videos-' . Str::random(6) . '@test.local';
        $admin->password = bcrypt('secret');
        $admin->save();

        return $admin;
    }

    public function test_las_rutas_de_admin_spa_piden_sesion(): void
    {
        $this->getJson('/api/admin/meta-videos')->assertStatus(401);
        $this->postJson('/api/admin/meta-videos/1/reservar', ['worker_id' => 'x'])->assertStatus(401);
        $this->getJson('/api/admin/meta-videos/1/crudo/enlace')->assertStatus(401);
    }

    public function test_admin_spa_lista_baja_el_crudo_sube_el_editado_y_el_aviso_sale(): void
    {
        Queue::fake();
        $client = $this->crear_cliente('spa');
        $video  = $this->crudo_en_cola($client);
        $this->actingAs($this->admin(), 'sanctum');
        $cabeceras = ['Accept' => 'application/json'];

        $lista = $this->getJson('/api/admin/meta-videos', $cabeceras)->assertOk();
        $this->assertContains($video->id, array_column($lista->json('videos'), 'id'));
        $lista->assertJsonPath('videos.0.estado', 'en_cola')->assertJsonPath('videos.0.guion', 'Guion del reel.');

        // Descargar el crudo desde el navegador: URL firmada.
        $enlace = $this->getJson('/api/admin/meta-videos/' . $video->id . '/crudo/enlace', $cabeceras)
            ->assertOk()->assertJsonStructure(['url', 'vence_at'])->json('url');
        $this->get($enlace)->assertStatus(200)->assertHeader('Content-Length', (string) self::CRUDO_CHICO);

        $token   = $this->postJson('/api/admin/meta-videos/' . $video->id . '/reservar', ['worker_id' => 'admin-spa'], $cabeceras)
            ->assertOk()->assertJsonPath('estado', 'editando')->json('lease_token');
        $editado = $this->contenido(9000, 'spa') . 'fin';

        $this->subir_editado('admin/meta-videos', $video->id, $token, $editado, $cabeceras, null)
            ->assertOk()->assertJsonPath('estado', 'editado');

        $video->refresh();
        $this->assertSame('editado', $video->estado);
        $this->assertNull($video->editado_duracion_segundos);
        Queue::assertPushed(AvisarEstadoDeVideoAlErpJob::class, 1);
    }

    public function test_admin_spa_rechaza_con_nota(): void
    {
        Queue::fake();
        $client = $this->crear_cliente('sparechazo');
        $video  = $this->crudo_en_cola($client);
        $this->actingAs($this->admin(), 'sanctum');

        $this->postJson('/api/admin/meta-videos/' . $video->id . '/rechazar', [])->assertStatus(422);
        $this->postJson('/api/admin/meta-videos/' . $video->id . '/rechazar', ['nota' => 'Falta el logo.'])
            ->assertOk()->assertJsonPath('estado', 'rechazado');

        $this->assertSame('Falta el logo.', $video->fresh()->nota);
        Queue::assertPushed(AvisarEstadoDeVideoAlErpJob::class, 1);
    }
}
