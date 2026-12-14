<?php

namespace Tests\Feature\MetaVideos;

use App\Models\Admin;
use App\Models\Client;
use App\Models\MetaVideoEdicion;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\IaApp\BaseDeLaAppIa;

/**
 * Ronda 2 de la etapa E4 (misión `meta-campanas-agente`): limpieza de lo abandonado, reanudación del editado tras una pausa
 * mayor al lease, mime propio del editado y 409 (no 500) cuando falta una parte en disco.
 *
 * Archivo nuevo: no toca los tests de aceptación de `ColaDeEdicionTest` ni de `SubidaDesdeElErpTest`.
 *
 * Lo que fija:
 *  - `meta-videos:limpiar` marca `abandonado` (estado nuevo) lo que sigue `subiendo` sin partes nuevas hace más de
 *    `services.meta_videos.dias_subida_abandonada` (7) días, borra sus partes y deja `crudo_borrado_at`; un `editando` con el
 *    lease vencido hace más de 7 días vuelve a `en_cola` sin sus `editado_parte_N` y conserva el crudo.
 *  - `abandonado` no sale en el listado de admin-spa.
 *  - `reservar` con el mismo worker y el mismo token renueva el lease aunque haya vencido (si nadie más lo tomó) y conserva
 *    las partes; sólo la reserva de OTRO worker las descarta.
 *  - `editado/iniciar` acepta `mime` (video/mp4 | video/quicktime | video/webm; por defecto el del crudo) y el editado se guarda
 *    (`editado_mime`, extensión) y se sirve con ese mime.
 *  - Si falta en disco una parte marcada como recibida, completar da 409 `{error, faltan:[i]}` y la saca de recibidas.
 */
class RondaDosVideosTest extends BaseDeLaAppIa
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
            'services.meta_videos.parte_bytes'   => self::PARTE_CHICA,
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
     * Da de alta un crudo y sube sólo las partes pedidas (sin completar).
     *
     * @param Client $client
     * @param int[]  $indices
     * @param string $mime
     *
     * @return MetaVideoEdicion
     */
    private function crudo_subiendo(Client $client, array $indices, string $mime = 'video/mp4'): MetaVideoEdicion
    {
        $uuid      = (string) Str::uuid();
        $contenido = $this->contenido(self::CRUDO_CHICO);

        $this->postJson('/api/inbound/meta-videos', [
            'uuid' => $uuid, 'nombre_archivo' => 'crudo.mp4', 'bytes' => self::CRUDO_CHICO, 'mime' => $mime,
        ], $this->clave($client))->assertStatus(201);

        foreach (str_split($contenido, self::PARTE_CHICA) as $indice => $trozo) {
            if (! in_array($indice, $indices, true)) {
                continue;
            }
            $this->post('/api/inbound/meta-videos/' . $uuid . '/partes', [
                'indice' => $indice, 'sha256' => hash('sha256', $trozo),
                'parte'  => File::createWithContent('p' . $indice . '.bin', $trozo),
            ], $this->clave($client))->assertOk();
        }

        return MetaVideoEdicion::where('uuid', $uuid)->firstOrFail();
    }

    /**
     * Crudo completo y `en_cola`.
     *
     * @param Client $client
     * @param string $mime
     *
     * @return MetaVideoEdicion
     */
    private function crudo_en_cola(Client $client, string $mime = 'video/mp4'): MetaVideoEdicion
    {
        $video = $this->crudo_subiendo($client, [0, 1, 2], $mime);
        $this->postJson('/api/inbound/meta-videos/' . $video->uuid . '/completar', [], $this->clave($client))->assertOk();

        return $video->fresh();
    }

    /**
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

        return $this->postJson('/api/claude/meta-videos/' . $id . '/reservar', $cuerpo, $this->headers_claude());
    }

    /**
     * Inicia el editado y sube las partes pedidas (sin completar).
     *
     * @param int         $id
     * @param string      $token
     * @param string      $editado
     * @param int[]       $indices
     * @param string|null $mime
     *
     * @return void
     */
    private function subir_partes_del_editado(int $id, string $token, string $editado, array $indices, ?string $mime = null): void
    {
        $cuerpo = ['lease_token' => $token, 'bytes' => strlen($editado)];
        if ($mime !== null) {
            $cuerpo['mime'] = $mime;
        }
        $this->postJson('/api/claude/meta-videos/' . $id . '/editado/iniciar', $cuerpo, $this->headers_claude())->assertOk();

        foreach (str_split($editado, self::PARTE_CHICA) as $indice => $trozo) {
            if (! in_array($indice, $indices, true)) {
                continue;
            }
            $this->post('/api/claude/meta-videos/' . $id . '/editado/partes', [
                'lease_token' => $token, 'indice' => $indice, 'sha256' => hash('sha256', $trozo),
                'parte'       => File::createWithContent('e' . $indice . '.bin', $trozo),
            ], $this->headers_claude())->assertOk();
        }
    }

    /* ---------------------------------------------------------------------------------- 1. limpieza de abandonados */

    public function test_limpiar_marca_abandonado_lo_que_lleva_mas_de_7_dias_subiendo_sin_partes_nuevas(): void
    {
        $client = $this->crear_cliente('aband');
        $video  = $this->crudo_subiendo($client, [0, 1]);
        $parte  = $video->carpeta() . '/parte_0';
        $this->assertTrue(Storage::disk('local')->exists($parte));

        // A los 6 días todavía no.
        $this->travel(6)->days();
        Artisan::call('meta-videos:limpiar');
        $this->assertSame('subiendo', $video->fresh()->estado);
        $this->assertTrue(Storage::disk('local')->exists($parte));

        // A los 8 días: abandonado, sin partes en disco y con la marca de crudo borrado.
        $this->travel(2)->days();
        Artisan::call('meta-videos:limpiar');
        $fresco = $video->fresh();
        $this->assertSame('abandonado', $fresco->estado);
        $this->assertNotNull($fresco->crudo_borrado_at);
        $this->assertFalse(Storage::disk('local')->exists($video->carpeta() . '/parte_0'));
        $this->assertFalse(Storage::disk('local')->exists($video->carpeta() . '/parte_1'));

        // Correrlo de nuevo no cambia nada.
        $marca = $fresco->crudo_borrado_at;
        Artisan::call('meta-videos:limpiar');
        $this->assertTrue($marca->equalTo($video->fresh()->crudo_borrado_at));
    }

    public function test_una_parte_nueva_reinicia_el_plazo_de_los_7_dias(): void
    {
        $client = $this->crear_cliente('aband2');
        $video  = $this->crudo_subiendo($client, [0]);

        // A los 6 días llega otra parte: el plazo cuenta desde ahí.
        $this->travel(6)->days();
        $trozos = str_split($this->contenido(self::CRUDO_CHICO), self::PARTE_CHICA);
        $this->post('/api/inbound/meta-videos/' . $video->uuid . '/partes', [
            'indice' => 1, 'sha256' => hash('sha256', $trozos[1]),
            'parte'  => File::createWithContent('p1.bin', $trozos[1]),
        ], $this->clave($client))->assertOk();

        // 8 días desde el alta, 2 desde la última parte: sigue subiendo.
        $this->travel(2)->days();
        Artisan::call('meta-videos:limpiar');
        $this->assertSame('subiendo', $video->fresh()->estado);
    }

    public function test_un_abandonado_no_aparece_en_el_listado_de_admin_spa(): void
    {
        $client   = $this->crear_cliente('aband3');
        $video    = $this->crudo_subiendo($client, [0]);
        $en_cola  = $this->crudo_en_cola($client);

        $this->travel(8)->days();
        Artisan::call('meta-videos:limpiar');
        $this->assertSame('abandonado', $video->fresh()->estado);

        $admin           = new Admin();
        $admin->name     = 'Lucas';
        $admin->email    = 'lucas-ronda2@example.test';
        $admin->password = bcrypt('x');
        $admin->save();
        $this->actingAs($admin, 'sanctum');

        $ids = array_column($this->getJson('/api/admin/meta-videos', ['Accept' => 'application/json'])->assertOk()->json('videos'), 'id');
        $this->assertNotContains($video->id, $ids);
    }

    public function test_limpiar_devuelve_a_la_cola_un_editando_con_el_lease_vencido_hace_mas_de_7_dias(): void
    {
        Queue::fake();
        $client = $this->crear_cliente('editando7');
        $video  = $this->crudo_en_cola($client);
        $token  = $this->reservar($video->id)->assertOk()->json('lease_token');
        $this->subir_partes_del_editado($video->id, $token, $this->contenido(9000, 'e'), [0, 1]);
        $parte = $video->carpeta() . '/editado_parte_0';
        $this->assertTrue(Storage::disk('local')->exists($parte));

        // Lease vencido hace 6 días: todavía se respeta.
        $this->travel(6)->days();
        Artisan::call('meta-videos:limpiar');
        $this->assertSame('editando', $video->fresh()->estado);
        $this->assertTrue(Storage::disk('local')->exists($parte));

        // Vencido hace más de 7: vuelve a la cola sin las partes del editado y con el crudo intacto.
        $this->travel(2)->days();
        Artisan::call('meta-videos:limpiar');
        $fresco = $video->fresh();
        $this->assertSame('en_cola', $fresco->estado);
        $this->assertNull($fresco->worker_id);
        $this->assertNull($fresco->lease_hash);
        $this->assertSame(0, (int) $fresco->editado_partes_totales);
        $this->assertSame([], (array) $fresco->editado_partes_recibidas);
        $this->assertFalse(Storage::disk('local')->exists($video->carpeta() . '/editado_parte_0'));
        $this->assertFalse(Storage::disk('local')->exists($video->carpeta() . '/editado_parte_1'));
        $this->assertTrue(Storage::disk('local')->exists($video->crudo_path));
        $this->assertNull($fresco->crudo_borrado_at);
    }

    /* ---------------------------------------------------------------------------------- 2. retomar tras el lease */

    public function test_el_mismo_worker_retoma_con_su_token_aunque_el_lease_haya_vencido_y_conserva_las_partes(): void
    {
        Queue::fake();
        $client  = $this->crear_cliente('retoma');
        $video   = $this->crudo_en_cola($client);
        $token   = $this->reservar($video->id)->assertOk()->json('lease_token');
        $editado = $this->contenido(9000, 'e');
        $this->subir_partes_del_editado($video->id, $token, $editado, [0]);

        // Una pausa de 30 minutos, mayor al lease de 10.
        $this->travel(30)->minutes();
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/iniciar', ['lease_token' => $token, 'bytes' => strlen($editado)], $this->headers_claude())
            ->assertStatus(423)->assertJsonPath('code', 'lease_invalido');

        // Renueva con el mismo token: sigue siendo el mismo y la parte 0 está.
        $this->reservar($video->id, 'pc-lucas', $token)->assertOk()->assertJsonPath('lease_token', $token);
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/iniciar', ['lease_token' => $token, 'bytes' => strlen($editado)], $this->headers_claude())
            ->assertOk()->assertJsonPath('partes_recibidas', [0]);
        $this->assertTrue(Storage::disk('local')->exists($video->carpeta() . '/editado_parte_0'));

        // Y puede terminar de subir.
        foreach (str_split($editado, self::PARTE_CHICA) as $indice => $trozo) {
            if ($indice === 0) {
                continue;
            }
            $this->post('/api/claude/meta-videos/' . $video->id . '/editado/partes', [
                'lease_token' => $token, 'indice' => $indice, 'sha256' => hash('sha256', $trozo),
                'parte'       => File::createWithContent('e' . $indice . '.bin', $trozo),
            ], $this->headers_claude())->assertOk();
        }
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/completar', ['lease_token' => $token], $this->headers_claude())
            ->assertOk()->assertJsonPath('estado', 'editado');
    }

    public function test_la_reserva_de_otro_worker_con_el_lease_vencido_descarta_las_partes_del_anterior(): void
    {
        $client = $this->crear_cliente('descarta');
        $video  = $this->crudo_en_cola($client);
        $token  = $this->reservar($video->id)->assertOk()->json('lease_token');
        $this->subir_partes_del_editado($video->id, $token, $this->contenido(9000, 'e'), [0, 1]);

        $this->travel(30)->minutes();
        $nuevo = $this->reservar($video->id, 'otra-pc')->assertOk()->json('lease_token');
        $this->assertNotSame($token, $nuevo);
        $this->assertFalse(Storage::disk('local')->exists($video->carpeta() . '/editado_parte_0'));

        // El primer worker ya no puede retomar con su token: lo tomó otro.
        $this->reservar($video->id, 'pc-lucas', $token)->assertStatus(423)->assertJsonPath('code', 'reservado_por_otro');
    }

    /* ---------------------------------------------------------------------------------- 3. mime del editado */

    public function test_el_editado_se_guarda_y_se_sirve_con_el_mime_que_se_indico(): void
    {
        Queue::fake();
        $client  = $this->crear_cliente('mime');
        $video   = $this->crudo_en_cola($client, 'video/mp4');
        $token   = $this->reservar($video->id)->assertOk()->json('lease_token');
        $editado = $this->contenido(9000, 'e');

        $this->subir_partes_del_editado($video->id, $token, $editado, [0, 1, 2], 'video/quicktime');
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/completar', ['lease_token' => $token], $this->headers_claude())
            ->assertOk()->assertJsonPath('estado', 'editado');

        $fresco = $video->fresh();
        $this->assertSame('video/quicktime', $fresco->editado_mime);
        $this->assertSame('mp4', pathinfo($fresco->crudo_path, PATHINFO_EXTENSION));
        $this->assertSame('mov', pathinfo($fresco->editado_path, PATHINFO_EXTENSION));

        $url = $this->postJson('/api/inbound/meta-videos/' . $video->uuid . '/enlace', [], $this->clave($client))->assertOk()->json('url');
        $this->get($url)->assertStatus(200)->assertHeader('Content-Type', 'video/quicktime');
    }

    public function test_sin_mime_el_editado_usa_el_del_crudo_y_un_mime_raro_da_422(): void
    {
        Queue::fake();
        $client  = $this->crear_cliente('mime2');
        $video   = $this->crudo_en_cola($client, 'video/webm');
        $token   = $this->reservar($video->id)->assertOk()->json('lease_token');
        $editado = $this->contenido(9000, 'e');

        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/iniciar', ['lease_token' => $token, 'bytes' => 9000, 'mime' => 'application/pdf'], $this->headers_claude())
            ->assertStatus(422)->assertJsonPath('campo', 'mime');

        $this->subir_partes_del_editado($video->id, $token, $editado, [0, 1, 2]);
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/completar', ['lease_token' => $token], $this->headers_claude())->assertOk();

        $fresco = $video->fresh();
        $this->assertSame('video/webm', $fresco->editado_mime);
        $this->assertSame('webm', pathinfo($fresco->editado_path, PATHINFO_EXTENSION));
    }

    /* ---------------------------------------------------------------------------------- 4. parte faltante en disco */

    public function test_completar_el_editado_con_una_parte_ausente_en_disco_da_409_y_la_saca_de_recibidas(): void
    {
        Queue::fake();
        $client  = $this->crear_cliente('falta');
        $video   = $this->crudo_en_cola($client);
        $token   = $this->reservar($video->id)->assertOk()->json('lease_token');
        $editado = $this->contenido(9000, 'e');
        $this->subir_partes_del_editado($video->id, $token, $editado, [0, 1, 2]);

        Storage::disk('local')->delete($video->carpeta() . '/editado_parte_1');

        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/completar', ['lease_token' => $token], $this->headers_claude())
            ->assertStatus(409)->assertJsonPath('faltan', [1])->assertJsonStructure(['error']);
        $this->assertSame([0, 2], $video->fresh()->indices_editado_recibidos());

        // Se resube la parte que faltaba y se completa.
        $trozos = str_split($editado, self::PARTE_CHICA);
        $this->post('/api/claude/meta-videos/' . $video->id . '/editado/partes', [
            'lease_token' => $token, 'indice' => 1, 'sha256' => hash('sha256', $trozos[1]),
            'parte'       => File::createWithContent('e1.bin', $trozos[1]),
        ], $this->headers_claude())->assertOk();
        $this->postJson('/api/claude/meta-videos/' . $video->id . '/editado/completar', ['lease_token' => $token], $this->headers_claude())
            ->assertOk()->assertJsonPath('estado', 'editado');
    }

    public function test_completar_el_crudo_con_una_parte_ausente_en_disco_da_409_y_la_saca_de_recibidas(): void
    {
        $client = $this->crear_cliente('falta2');
        $video  = $this->crudo_subiendo($client, [0, 1, 2]);

        Storage::disk('local')->delete($video->carpeta() . '/parte_2');

        $this->postJson('/api/inbound/meta-videos/' . $video->uuid . '/completar', [], $this->clave($client))
            ->assertStatus(409)->assertJsonPath('faltan', [2])->assertJsonStructure(['error']);
        $this->assertSame([0, 1], $video->fresh()->indices_recibidos());
        $this->assertSame('subiendo', $video->fresh()->estado);
    }
}
