<?php

namespace Tests\Feature\MetaVideos;

use App\Models\Client;
use App\Models\MetaVideoEdicion;
use Illuminate\Http\Testing\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\IaApp\BaseDeLaAppIa;

/**
 * Subida del video crudo desde el ERP al admin (misión `meta-campanas-agente`, etapa E4, contrato V1 a V5 del
 * PLAN §E4.3; criterios E4-CA1, E4-CA2 y E4-CA4).
 *
 * ============================================================================================================
 * LO QUE ESTE ARCHIVO FIJA (nombres exactos; la implementación se ajusta a esto, no al revés)
 * ============================================================================================================
 *
 * Rutas del ERP (middleware `admin.inbound.strict`, header `X-Admin-Api-Key` = `clients.inbound_api_key`):
 *   V1 POST api/inbound/meta-videos                        {uuid, nombre_archivo, bytes, mime, etapa?, guion?, notas?}
 *   V2 POST api/inbound/meta-videos/{uuid}/partes          multipart {indice, sha256, parte}
 *   V3 POST api/inbound/meta-videos/{uuid}/completar       {}
 *   V4 GET  api/inbound/meta-videos/{uuid}
 *   V5 POST api/inbound/meta-videos/{uuid}/enlace          {}
 *
 * Modelo y tabla: `App\Models\MetaVideoEdicion` / `meta_video_ediciones` (columnas del PLAN §E4.4).
 * Estados: `subiendo`, `en_cola`, `editando`, `editado`, `rechazado` (constantes `MetaVideoEdicion::ESTADO_*`).
 *
 * Disco de los archivos: `local` (molde de `LeadLlamadaGrabacionService`); acá se falsea con `Storage::fake('local')`.
 *
 * TAMAÑO DE PARTE (parametrizable para los tests): `config('services.meta_videos.parte_bytes')`, por defecto
 * 5242880 (5 MiB, el valor que el contrato V1 devuelve en `parte_bytes`). Los tests de flujo completo lo bajan a
 * {@see self::PARTE_CHICA} bytes para trabajar con archivos de unos pocos KB; un único test usa el valor real
 * (12 MiB en 3 partes de 5+5+2, tal cual el criterio E4-CA1).
 * Tope por video: `config('services.meta_videos.max_bytes')`, por defecto 1610612736 (1,5 GiB).
 * Vigencia de la URL firmada de V5: 6 horas.
 *
 * Rutas de Lucas (las usa ColaDeEdicionTest): `claude/meta-videos/*` (middleware `claude.task.key`) y
 * `admin/meta-videos/*` (sanctum, admin-spa).
 */
class SubidaDesdeElErpTest extends BaseDeLaAppIa
{
    /** Tamaño de parte (bytes) con el que los tests de flujo reemplazan los 5 MiB reales. */
    const PARTE_CHICA = 4096;

    /** Tamaño del crudo de los tests de flujo: 4096 + 4096 + 1808 = 3 partes. */
    const CRUDO_CHICO = 10000;

    /**
     * Cada test arranca con el disco `local` falso y las partes chicas.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['services.meta_videos.parte_bytes' => self::PARTE_CHICA]);
    }

    /**
     * El header de la clave del ERP (`clients.inbound_api_key`).
     *
     * @param Client $client
     *
     * @return array<string, string>
     */
    private function clave(Client $client): array
    {
        return ['X-Admin-Api-Key' => (string) $client->inbound_api_key, 'Accept' => 'application/json'];
    }

    /**
     * El cuerpo de V1 con valores válidos.
     *
     * @param array<string, mixed> $cambios
     *
     * @return array<string, mixed>
     */
    private function alta(array $cambios = []): array
    {
        return array_merge([
            'uuid'           => (string) Str::uuid(),
            'nombre_archivo' => 'reel-cruces.mp4',
            'bytes'          => self::CRUDO_CHICO,
            'mime'           => 'video/mp4',
            'etapa'          => 'frio',
            'guion'          => 'Abrir con el problema del stock descuadrado.',
            'notas'          => 'Cortar los silencios.',
        ], $cambios);
    }

    /**
     * Un contenido de prueba determinístico (no se repite entre partes).
     *
     * @param int $bytes
     *
     * @return string
     */
    private function contenido(int $bytes): string
    {
        $bloque = hash('sha256', 'crudo-de-prueba', true);

        return substr(str_repeat($bloque, (int) ceil($bytes / 32)), 0, $bytes);
    }

    /**
     * Manda una parte por V2.
     *
     * @param Client      $client
     * @param string      $uuid
     * @param int         $indice
     * @param string      $trozo   Bytes de la parte.
     * @param string|null $sha     Si es null se calcula del trozo; se puede forzar uno distinto.
     *
     * @return \Illuminate\Testing\TestResponse
     */
    private function parte(Client $client, string $uuid, int $indice, string $trozo, ?string $sha = null)
    {
        return $this->post('/api/inbound/meta-videos/' . $uuid . '/partes', [
            'indice' => $indice,
            'sha256' => $sha !== null ? $sha : hash('sha256', $trozo),
            'parte'  => File::createWithContent('parte-' . $indice . '.bin', $trozo),
        ], $this->clave($client));
    }

    /**
     * Corta un contenido en las partes del tamaño configurado.
     *
     * @param string $contenido
     * @param int    $tamano
     *
     * @return string[]
     */
    private function cortar(string $contenido, int $tamano = self::PARTE_CHICA): array
    {
        return str_split($contenido, $tamano);
    }

    /* ------------------------------------------------------------------------------------------ E4-CA1 */

    public function test_v1_crea_la_subida_y_devuelve_el_plan_de_partes_con_el_tamano_real(): void
    {
        // Con el tamaño de parte REAL (5 MiB): 12 MiB son 3 partes (5 + 5 + 2).
        config(['services.meta_videos.parte_bytes' => 5242880]);
        $client = $this->crear_cliente('v1');
        $cuerpo = $this->alta(['bytes' => 12 * 1048576]);

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))
            ->assertStatus(201)
            ->assertExactJson([
                'uuid'             => $cuerpo['uuid'],
                'estado'           => 'subiendo',
                'parte_bytes'      => 5242880,
                'partes_totales'   => 3,
                'partes_recibidas' => [],
            ]);

        $fila = MetaVideoEdicion::where('uuid', $cuerpo['uuid'])->firstOrFail();
        $this->assertSame($client->id, (int) $fila->client_id);
        $this->assertSame('subiendo', $fila->estado);
        $this->assertSame('reel-cruces.mp4', $fila->nombre_archivo);
        $this->assertSame('video/mp4', $fila->mime);
        $this->assertSame(12 * 1048576, (int) $fila->bytes);
        $this->assertSame(5242880, (int) $fila->parte_bytes);
        $this->assertSame(3, (int) $fila->partes_totales);
        $this->assertSame('frio', $fila->etapa);
        $this->assertSame('Abrir con el problema del stock descuadrado.', $fila->guion);
        $this->assertSame('Cortar los silencios.', $fila->notas);
    }

    public function test_un_crudo_de_12_mib_sube_en_3_partes_de_5_5_y_2_con_el_tamano_real(): void
    {
        config(['services.meta_videos.parte_bytes' => 5242880]);
        $client    = $this->crear_cliente('doce');
        $contenido = $this->contenido(12 * 1048576);
        $cuerpo    = $this->alta(['bytes' => strlen($contenido)]);
        $trozos    = $this->cortar($contenido, 5242880);

        $this->assertSame([5242880, 5242880, 2097152], array_map('strlen', $trozos));

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        foreach ($trozos as $indice => $trozo) {
            $this->parte($client, $cuerpo['uuid'], $indice, $trozo)
                ->assertOk()->assertJson(['indice' => $indice, 'recibidas' => $indice + 1]);
        }

        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/completar', [], $this->clave($client))
            ->assertOk()->assertExactJson(['estado' => 'en_cola', 'sha256' => hash('sha256', $contenido)]);
    }

    public function test_completar_une_las_partes_calcula_el_sha256_y_borra_las_partes(): void
    {
        $client    = $this->crear_cliente('une');
        $contenido = $this->contenido(self::CRUDO_CHICO);
        $cuerpo    = $this->alta();
        $trozos    = $this->cortar($contenido);

        $this->assertCount(3, $trozos);
        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))
            ->assertStatus(201)->assertJson(['parte_bytes' => self::PARTE_CHICA, 'partes_totales' => 3]);

        foreach ($trozos as $indice => $trozo) {
            $this->parte($client, $cuerpo['uuid'], $indice, $trozo)->assertOk();
        }

        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/completar', [], $this->clave($client))
            ->assertOk()->assertExactJson(['estado' => 'en_cola', 'sha256' => hash('sha256', $contenido)]);

        $fila = MetaVideoEdicion::where('uuid', $cuerpo['uuid'])->firstOrFail();
        $this->assertSame('en_cola', $fila->estado);
        $this->assertSame(hash('sha256', $contenido), $fila->sha256);
        $this->assertNotNull($fila->crudo_path);
        $this->assertSame($contenido, Storage::disk('local')->get($fila->crudo_path));

        // Las partes sueltas se borran: en el disco queda UN solo archivo, el crudo unido.
        $this->assertSame([$fila->crudo_path], Storage::disk('local')->allFiles());
    }

    public function test_una_parte_repetida_con_el_mismo_sha_no_se_reescribe(): void
    {
        $client    = $this->crear_cliente('repetida');
        $contenido = $this->contenido(self::CRUDO_CHICO);
        $cuerpo    = $this->alta();
        $trozos    = $this->cortar($contenido);

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        $this->parte($client, $cuerpo['uuid'], 0, $trozos[0])->assertOk()->assertJson(['recibidas' => 1]);

        // Se marca el archivo de la parte con una fecha vieja: si se reescribe, la fecha cambia.
        $archivos = Storage::disk('local')->allFiles();
        $this->assertCount(1, $archivos);
        $ruta_real = Storage::disk('local')->path($archivos[0]);
        touch($ruta_real, 1000000000);
        clearstatcache();

        $this->parte($client, $cuerpo['uuid'], 0, $trozos[0])->assertOk()->assertJson(['indice' => 0, 'recibidas' => 1]);

        clearstatcache();
        $this->assertSame(1000000000, filemtime($ruta_real), 'La parte repetida se reescribió.');
        $this->assertSame($archivos, Storage::disk('local')->allFiles());
    }

    public function test_completar_con_una_parte_faltante_da_409_con_la_lista_de_las_que_faltan(): void
    {
        $client = $this->crear_cliente('faltante');
        $cuerpo = $this->alta();
        $trozos = $this->cortar($this->contenido(self::CRUDO_CHICO));

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        $this->parte($client, $cuerpo['uuid'], 0, $trozos[0])->assertOk();
        $this->parte($client, $cuerpo['uuid'], 1, $trozos[1])->assertOk();

        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/completar', [], $this->clave($client))
            ->assertStatus(409)->assertJsonPath('faltan', [2])->assertJsonStructure(['error', 'faltan']);

        $this->assertSame('subiendo', MetaVideoEdicion::where('uuid', $cuerpo['uuid'])->firstOrFail()->estado);

        // Y sin ninguna parte faltan todas.
        $otro = $this->alta();
        $this->postJson('/api/inbound/meta-videos', $otro, $this->clave($client))->assertStatus(201);
        $this->postJson('/api/inbound/meta-videos/' . $otro['uuid'] . '/completar', [], $this->clave($client))
            ->assertStatus(409)->assertJsonPath('faltan', [0, 1, 2]);
    }

    public function test_v1_con_el_mismo_uuid_es_idempotente_y_devuelve_el_estado_actual(): void
    {
        $client = $this->crear_cliente('idem');
        $cuerpo = $this->alta();
        $trozos = $this->cortar($this->contenido(self::CRUDO_CHICO));

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        $this->parte($client, $cuerpo['uuid'], 0, $trozos[0])->assertOk();
        $this->parte($client, $cuerpo['uuid'], 2, $trozos[2])->assertOk();

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))
            ->assertStatus(200)
            ->assertExactJson([
                'uuid'             => $cuerpo['uuid'],
                'estado'           => 'subiendo',
                'parte_bytes'      => self::PARTE_CHICA,
                'partes_totales'   => 3,
                'partes_recibidas' => [0, 2],
            ]);

        $this->assertSame(1, MetaVideoEdicion::where('uuid', $cuerpo['uuid'])->count());
    }

    public function test_v2_rechaza_el_sha_que_no_coincide_el_tamano_que_no_corresponde_y_el_indice_fuera_de_rango(): void
    {
        $client = $this->crear_cliente('v2422');
        $cuerpo = $this->alta();
        $trozos = $this->cortar($this->contenido(self::CRUDO_CHICO));

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);

        // El sha no es el del contenido.
        $this->parte($client, $cuerpo['uuid'], 0, $trozos[0], hash('sha256', 'otra cosa'))->assertStatus(422);
        // Una parte del medio con menos bytes que `parte_bytes`.
        $corta = substr($trozos[0], 0, 100);
        $this->parte($client, $cuerpo['uuid'], 0, $corta)->assertStatus(422);
        // Una parte más grande que `parte_bytes`.
        $grande = $trozos[0] . 'x';
        $this->parte($client, $cuerpo['uuid'], 0, $grande)->assertStatus(422);
        // La última parte tiene que medir lo que sobra (1808), no 4096.
        $this->parte($client, $cuerpo['uuid'], 2, $trozos[0])->assertStatus(422);
        // Índices fuera de 0..n-1.
        $this->parte($client, $cuerpo['uuid'], 3, $trozos[0])->assertStatus(422);
        $this->parte($client, $cuerpo['uuid'], -1, $trozos[0])->assertStatus(422);

        // Ninguna quedó registrada.
        $this->getJson('/api/inbound/meta-videos/' . $cuerpo['uuid'], $this->clave($client))
            ->assertOk()->assertJsonPath('partes_recibidas', []);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_v2_sobre_un_video_completo_da_409(): void
    {
        $client = $this->crear_cliente('v2409');
        $cuerpo = $this->alta();
        $trozos = $this->cortar($this->contenido(self::CRUDO_CHICO));

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        foreach ($trozos as $indice => $trozo) {
            $this->parte($client, $cuerpo['uuid'], $indice, $trozo)->assertOk();
        }
        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/completar', [], $this->clave($client))->assertOk();

        $this->parte($client, $cuerpo['uuid'], 0, $trozos[0])->assertStatus(409)->assertJsonStructure(['error']);
    }

    public function test_v4_informa_el_estado_las_partes_recibidas_y_el_editado(): void
    {
        $client = $this->crear_cliente('v4');
        $cuerpo = $this->alta();
        $trozos = $this->cortar($this->contenido(self::CRUDO_CHICO));

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        $this->parte($client, $cuerpo['uuid'], 0, $trozos[0])->assertOk();
        $this->parte($client, $cuerpo['uuid'], 1, $trozos[1])->assertOk();

        $this->getJson('/api/inbound/meta-videos/' . $cuerpo['uuid'], $this->clave($client))
            ->assertOk()
            ->assertExactJson([
                'uuid'             => $cuerpo['uuid'],
                'estado'           => 'subiendo',
                'partes_recibidas' => [0, 1],
                'editado'          => null,
                'nota'             => null,
            ]);

        $this->parte($client, $cuerpo['uuid'], 2, $trozos[2])->assertOk();
        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/completar', [], $this->clave($client))->assertOk();

        $this->getJson('/api/inbound/meta-videos/' . $cuerpo['uuid'], $this->clave($client))
            ->assertOk()->assertJsonPath('estado', 'en_cola')->assertJsonPath('editado', null);
    }

    /* ------------------------------------------------------------------------------------------ E4-CA2 */

    public function test_sin_clave_es_401_y_con_una_clave_que_no_existe_tambien(): void
    {
        $uuid = (string) Str::uuid();

        $this->postJson('/api/inbound/meta-videos', $this->alta())->assertStatus(401);
        $this->postJson('/api/inbound/meta-videos/' . $uuid . '/partes', [])->assertStatus(401);
        $this->postJson('/api/inbound/meta-videos/' . $uuid . '/completar', [])->assertStatus(401);
        $this->getJson('/api/inbound/meta-videos/' . $uuid)->assertStatus(401);
        $this->postJson('/api/inbound/meta-videos/' . $uuid . '/enlace', [])->assertStatus(401);

        $mala = ['X-Admin-Api-Key' => 'clave-que-no-existe'];
        $this->postJson('/api/inbound/meta-videos', $this->alta(), $mala)->assertStatus(401);
        $this->getJson('/api/inbound/meta-videos/' . $uuid, $mala)->assertStatus(401);
    }

    public function test_un_uuid_de_otro_cliente_da_404_en_todas_las_rutas(): void
    {
        $dueno = $this->crear_cliente('dueno');
        $otro  = $this->crear_cliente('otro');
        $cuerpo = $this->alta();
        $trozos = $this->cortar($this->contenido(self::CRUDO_CHICO));

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($dueno))->assertStatus(201);
        $this->parte($dueno, $cuerpo['uuid'], 0, $trozos[0])->assertOk();

        $this->parte($otro, $cuerpo['uuid'], 1, $trozos[1])->assertStatus(404);
        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/completar', [], $this->clave($otro))->assertStatus(404);
        $this->getJson('/api/inbound/meta-videos/' . $cuerpo['uuid'], $this->clave($otro))->assertStatus(404);
        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/enlace', [], $this->clave($otro))->assertStatus(404);

        // El del dueño no se tocó.
        $this->getJson('/api/inbound/meta-videos/' . $cuerpo['uuid'], $this->clave($dueno))
            ->assertOk()->assertJsonPath('partes_recibidas', [0]);

        // Un uuid que no existe en ninguno también es 404.
        $this->getJson('/api/inbound/meta-videos/' . Str::uuid(), $this->clave($dueno))->assertStatus(404);
    }

    public function test_un_video_de_mas_de_1_5_gib_da_413_y_no_crea_nada(): void
    {
        $client = $this->crear_cliente('tope');

        $this->postJson('/api/inbound/meta-videos', $this->alta(['bytes' => 1610612737]), $this->clave($client))
            ->assertStatus(413)->assertJsonStructure(['error']);
        $this->assertSame(0, MetaVideoEdicion::where('client_id', $client->id)->count());

        // El tope exacto sí entra.
        $cuerpo = $this->alta(['bytes' => 1610612736]);
        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
    }

    public function test_v1_con_datos_invalidos_da_422_con_el_campo(): void
    {
        $client = $this->crear_cliente('v1422');

        $casos = [
            'uuid'           => ['uuid' => 'no-es-un-uuid'],
            'nombre_archivo' => ['nombre_archivo' => str_repeat('a', 201)],
            'bytes'          => ['bytes' => 0],
            'mime'           => ['mime' => 'application/pdf'],
            'etapa'          => ['etapa' => 'inventada'],
            'guion'          => ['guion' => str_repeat('g', 5001)],
            'notas'          => ['notas' => str_repeat('n', 1001)],
        ];

        foreach ($casos as $campo => $cambio) {
            $this->postJson('/api/inbound/meta-videos', $this->alta($cambio), $this->clave($client))
                ->assertStatus(422)->assertJsonPath('campo', $campo)->assertJsonStructure(['error', 'campo']);
        }

        $this->assertSame(0, MetaVideoEdicion::where('client_id', $client->id)->count());

        // Los tres mimes del contrato entran, y etapa/guion/notas son opcionales.
        foreach (['video/mp4', 'video/quicktime', 'video/webm'] as $mime) {
            $this->postJson('/api/inbound/meta-videos', ['uuid' => (string) Str::uuid(), 'nombre_archivo' => 'a.mp4', 'bytes' => 100, 'mime' => $mime], $this->clave($client))
                ->assertStatus(201);
        }
    }

    /* ------------------------------------------------------------------------------------------ E4-CA4 */

    /**
     * Deja un video ya editado, por la ruta de la PC de Lucas, y devuelve el contenido del editado.
     *
     * @param Client $client
     * @param string $uuid
     *
     * @return string Los bytes del video editado.
     */
    private function dejar_editado(Client $client, string $uuid): string
    {
        $cuerpo = $this->alta(['uuid' => $uuid]);
        $trozos = $this->cortar($this->contenido(self::CRUDO_CHICO));
        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        foreach ($trozos as $indice => $trozo) {
            $this->parte($client, $uuid, $indice, $trozo)->assertOk();
        }
        $this->postJson('/api/inbound/meta-videos/' . $uuid . '/completar', [], $this->clave($client))->assertOk();

        $id    = MetaVideoEdicion::where('uuid', $uuid)->firstOrFail()->id;
        $clave = ['X-Claude-Task-Key' => self::CLAVE_CLAUDE, 'Accept' => 'application/json'];
        $token = $this->postJson('/api/claude/meta-videos/' . $id . '/reservar', ['worker_id' => 'pc-lucas'], $clave)
            ->assertOk()->json('lease_token');

        $editado = $this->contenido(7000) . 'editado';
        $this->postJson('/api/claude/meta-videos/' . $id . '/editado/iniciar', ['lease_token' => $token, 'bytes' => strlen($editado)], $clave)->assertOk();
        foreach ($this->cortar($editado) as $indice => $trozo) {
            $this->post('/api/claude/meta-videos/' . $id . '/editado/partes', [
                'lease_token' => $token,
                'indice'      => $indice,
                'sha256'      => hash('sha256', $trozo),
                'parte'       => File::createWithContent('editado-' . $indice . '.bin', $trozo),
            ], $clave)->assertOk();
        }
        $this->postJson('/api/claude/meta-videos/' . $id . '/editado/completar', ['lease_token' => $token, 'duracion_segundos' => 42], $clave)
            ->assertOk()->assertJsonPath('estado', 'editado');

        return $editado;
    }

    public function test_v5_antes_de_editado_da_409_y_un_uuid_ajeno_404(): void
    {
        $client = $this->crear_cliente('v5409');
        $otro   = $this->crear_cliente('v5otro');
        $cuerpo = $this->alta();

        $this->postJson('/api/inbound/meta-videos', $cuerpo, $this->clave($client))->assertStatus(201);
        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/enlace', [], $this->clave($client))
            ->assertStatus(409)->assertJsonStructure(['error']);
        $this->postJson('/api/inbound/meta-videos/' . $cuerpo['uuid'] . '/enlace', [], $this->clave($otro))->assertStatus(404);
    }

    public function test_v5_devuelve_una_url_firmada_que_sirve_el_editado_con_rangos_y_vence_a_las_6_horas(): void
    {
        $client  = $this->crear_cliente('v5');
        $uuid    = (string) Str::uuid();
        $editado = $this->dejar_editado($client, $uuid);

        $respuesta = $this->postJson('/api/inbound/meta-videos/' . $uuid . '/enlace', [], $this->clave($client))
            ->assertOk()->assertJsonStructure(['url', 'vence_at']);
        $url       = $respuesta->json('url');
        $vence     = \Carbon\Carbon::parse($respuesta->json('vence_at'));

        // Vence a las 6 horas (margen de unos segundos por el tiempo del test).
        $this->assertEqualsWithDelta(6 * 3600, now()->diffInSeconds($vence, false), 30);

        // El archivo completo, sin ninguna cabecera de clave: la URL firmada es la credencial.
        $this->get($url)->assertStatus(200);

        // Con rango: 206, el trozo pedido y el Content-Range del total.
        $parcial = $this->get($url, ['Range' => 'bytes=0-9'])->assertStatus(206);
        $parcial->assertHeader('Content-Length', '10');
        $parcial->assertHeader('Content-Range', 'bytes 0-9/' . strlen($editado));

        // La firma adulterada no sirve.
        $this->get($url . 'x')->assertStatus(403);

        // Pasadas las 6 horas, tampoco.
        $this->travel(6)->hours();
        $this->travel(2)->minutes();
        $this->get($url)->assertStatus(403);
    }

    public function test_v4_informa_el_editado_con_bytes_y_duracion(): void
    {
        $client  = $this->crear_cliente('v4editado');
        $uuid    = (string) Str::uuid();
        $editado = $this->dejar_editado($client, $uuid);

        $this->getJson('/api/inbound/meta-videos/' . $uuid, $this->clave($client))
            ->assertOk()
            ->assertJsonPath('estado', 'editado')
            ->assertJsonPath('editado.bytes', strlen($editado))
            ->assertJsonPath('editado.duracion_segundos', 42)
            ->assertJsonPath('nota', null);
    }
}
