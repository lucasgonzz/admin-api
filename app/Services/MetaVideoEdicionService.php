<?php

namespace App\Services;

use App\Jobs\AvisarEstadoDeVideoAlErpJob;
use App\Models\Client;
use App\Models\MetaVideoEdicion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * La lógica del circuito del video crudo (misión `meta-campanas-agente`, etapa E4; contrato V1 a V6 del PLAN §E4.3):
 *
 *  - Subida del crudo desde el ERP por partes (V1 alta, V2 parte, V3 completar, V4 estado, V5 enlace del editado).
 *  - Cola de Lucas: pendientes, reserva con lease, subida del editado por partes, rechazo y aviso al ERP.
 *  - Limpieza del crudo a los 30 días de editado o rechazado, y de lo abandonado (subidas y ediciones colgadas más de 7 días).
 *
 * Moldes que se copian sin modificarlos: `LeadLlamadaGrabacionService` (partes sueltas `parte_N`, unión con
 * `stream_copy_to_stream`, sha256 con `hash_file`), `IaImagenesService` (reserva con lease y hash del token) y
 * `support-message-attachment` (URL firmada con rangos vía `SignedAttachmentResponder`).
 *
 * Todos los métodos devuelven `['http' => int, 'cuerpo' => array]` y el controlador sólo los traduce a JSON. Los errores
 * salen siempre con `{code, message, error}` (+ `campo` o `faltan` cuando corresponde).
 *
 * Archivos: disco privado `local`, carpeta `meta-videos/{client_id}/{uuid}/` (parte_N, editado_parte_N, crudo.ext,
 * editado.ext). Nunca se usa el nombre del archivo que mandó el cliente para armar una ruta.
 *
 * PHP 7.4: sin nullsafe, `match`, `str_contains`, argumentos nombrados, union types ni promoción en constructor.
 */
class MetaVideoEdicionService
{
    /** Mimes aceptados en el alta (V1) y la extensión con la que se guardan. */
    const MIMES = [
        'video/mp4'       => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm'      => 'webm',
    ];

    /** Etapas del embudo que puede traer el alta. */
    const ETAPAS = ['frio', 'remarketing', 'carrito', 'contenido'];

    /** Vigencia de la URL firmada del editado (V5), en horas. */
    const HORAS_ENLACE_EDITADO = 6;

    /** Vigencia de la URL firmada para bajar el crudo desde el navegador, en horas. */
    const HORAS_ENLACE_CRUDO = 2;

    /* ==============================================================================================
     | Configuración
     |============================================================================================= */

    /**
     * Tamaño de cada parte en bytes (5 MiB por defecto; los tests lo bajan).
     *
     * @return int
     */
    public function parte_bytes()
    {
        return max(1, (int) config('services.meta_videos.parte_bytes', 5242880));
    }

    /**
     * Tope de bytes por video (1,5 GiB por defecto).
     *
     * @return int
     */
    public function max_bytes()
    {
        return (int) config('services.meta_videos.max_bytes', 1610612736);
    }

    /**
     * Minutos de vigencia del lease de Lucas.
     *
     * @return int
     */
    public function lease_minutos()
    {
        return max(1, (int) config('services.meta_videos.lease_minutos', 60));
    }

    /**
     * Días sin partes nuevas (subida) o con el lease vencido (edición) a partir de los cuales la limpieza abandona el video.
     *
     * @return int
     */
    public function dias_subida_abandonada()
    {
        return max(1, (int) config('services.meta_videos.dias_subida_abandonada', 7));
    }

    /**
     * El mime con el que se guarda y se sirve el editado: el que se indicó al iniciar, o el del crudo si no se indicó.
     *
     * @param MetaVideoEdicion $edicion
     *
     * @return string Siempre una clave de `MIMES`.
     */
    public function mime_del_editado(MetaVideoEdicion $edicion)
    {
        $mime = (string) $edicion->editado_mime;

        return isset(self::MIMES[$mime]) ? $mime : (string) $edicion->mime;
    }

    /**
     * Extensión del editado según su mime.
     *
     * @param MetaVideoEdicion $edicion
     *
     * @return string
     */
    public function extension_del_editado(MetaVideoEdicion $edicion)
    {
        return self::MIMES[$this->mime_del_editado($edicion)];
    }

    /* ==============================================================================================
     | Respuestas
     |============================================================================================= */

    /**
     * Una respuesta de error con la forma común.
     *
     * @param int                  $http    Status HTTP.
     * @param string               $codigo  Código estable (`no_en_cola`, `lease_invalido`...).
     * @param string               $mensaje Texto para quien lo lee.
     * @param array<string, mixed> $extra   Campos extra (`campo`, `faltan`).
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    private function error($http, $codigo, $mensaje, array $extra = [])
    {
        return ['http' => (int) $http, 'cuerpo' => array_merge(['code' => $codigo, 'message' => $mensaje, 'error' => $mensaje], $extra)];
    }

    /**
     * Una respuesta correcta.
     *
     * @param int                  $http
     * @param array<string, mixed> $cuerpo
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    private function ok($http, array $cuerpo)
    {
        return ['http' => (int) $http, 'cuerpo' => $cuerpo];
    }

    /**
     * La edición de un cliente por su uuid (null si no existe o es de otro cliente: nunca se distingue).
     *
     * @param Client $client
     * @param string $uuid
     * @param bool   $bloquear Si se toma el lock de la fila (dentro de una transacción).
     *
     * @return MetaVideoEdicion|null
     */
    private function de_cliente(Client $client, $uuid, $bloquear = false)
    {
        $consulta = MetaVideoEdicion::query()
            ->where('client_id', (int) $client->id)
            ->where('uuid', strtolower((string) $uuid));

        if ($bloquear) {
            $consulta->lockForUpdate();
        }

        return $consulta->first();
    }

    /**
     * El estado de la subida que devuelven V1 (alta) y su repetición idempotente.
     *
     * @param MetaVideoEdicion $edicion
     *
     * @return array<string, mixed>
     */
    private function plan_de_subida(MetaVideoEdicion $edicion)
    {
        return [
            'uuid'             => $edicion->uuid,
            'estado'           => $edicion->estado,
            'parte_bytes'      => (int) $edicion->parte_bytes,
            'partes_totales'   => (int) $edicion->partes_totales,
            'partes_recibidas' => $edicion->indices_recibidos(),
        ];
    }

    /**
     * Cantidad de partes de un archivo.
     *
     * @param int $bytes
     * @param int $parte_bytes
     *
     * @return int
     */
    private function cantidad_de_partes($bytes, $parte_bytes)
    {
        return (int) ceil(((int) $bytes) / max(1, (int) $parte_bytes));
    }

    /**
     * Bytes que tiene que medir la parte `$indice`: `parte_bytes` en todas menos la última, que mide lo que sobra.
     *
     * @param int $indice
     * @param int $total       Cantidad de partes.
     * @param int $bytes       Tamaño total del archivo.
     * @param int $parte_bytes Tamaño de parte.
     *
     * @return int
     */
    private function bytes_esperados($indice, $total, $bytes, $parte_bytes)
    {
        return $indice < $total - 1 ? (int) $parte_bytes : (int) $bytes - ($total - 1) * (int) $parte_bytes;
    }

    /**
     * Las partes que faltan (índices) dado el mapa de las recibidas.
     *
     * @param array<int|string, string> $mapa
     * @param int                       $total
     *
     * @return int[]
     */
    private function faltantes(array $mapa, $total)
    {
        $faltan = [];
        for ($indice = 0; $indice < $total; $indice++) {
            if (! isset($mapa[$indice])) {
                $faltan[] = $indice;
            }
        }

        return $faltan;
    }

    /* ==============================================================================================
     | V1 · alta de la subida
     |============================================================================================= */

    /**
     * V1: da de alta la subida de un crudo (idempotente por uuid).
     *
     * @param Client               $client
     * @param array<string, mixed> $datos `{uuid, nombre_archivo, bytes, mime, etapa?, guion?, notas?}` tal cual llegaron.
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 201 nuevo · 200 repetido · 413 tope · 422 `{campo}`.
     */
    public function alta(Client $client, array $datos)
    {
        $uuid = isset($datos['uuid']) && is_string($datos['uuid']) ? strtolower(trim($datos['uuid'])) : '';
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) !== 1) {
            return $this->error(422, 'validacion', 'El uuid no es válido.', ['campo' => 'uuid']);
        }

        $nombre = isset($datos['nombre_archivo']) && is_string($datos['nombre_archivo']) ? trim($datos['nombre_archivo']) : '';
        if ($nombre === '' || mb_strlen($nombre) > 200) {
            return $this->error(422, 'validacion', 'El nombre del archivo es obligatorio y admite hasta 200 caracteres.', ['campo' => 'nombre_archivo']);
        }

        $bytes_crudos = isset($datos['bytes']) ? $datos['bytes'] : null;
        if (! (is_int($bytes_crudos) || (is_string($bytes_crudos) && ctype_digit($bytes_crudos))) || (int) $bytes_crudos < 1) {
            return $this->error(422, 'validacion', 'El tamaño del archivo tiene que ser un entero mayor a cero.', ['campo' => 'bytes']);
        }
        $bytes = (int) $bytes_crudos;

        $mime = isset($datos['mime']) && is_string($datos['mime']) ? strtolower(trim($datos['mime'])) : '';
        if (! isset(self::MIMES[$mime])) {
            return $this->error(422, 'validacion', 'El tipo de video no está admitido (mp4, mov o webm).', ['campo' => 'mime']);
        }

        $etapa = isset($datos['etapa']) ? $datos['etapa'] : null;
        if ($etapa !== null && (! is_string($etapa) || ! in_array($etapa, self::ETAPAS, true))) {
            return $this->error(422, 'validacion', 'La etapa no es válida.', ['campo' => 'etapa']);
        }

        $guion = isset($datos['guion']) ? $datos['guion'] : null;
        if ($guion !== null && (! is_string($guion) || mb_strlen($guion) > 5000)) {
            return $this->error(422, 'validacion', 'El guion admite hasta 5000 caracteres.', ['campo' => 'guion']);
        }

        $notas = isset($datos['notas']) ? $datos['notas'] : null;
        if ($notas !== null && (! is_string($notas) || mb_strlen($notas) > 1000)) {
            return $this->error(422, 'validacion', 'Las notas admiten hasta 1000 caracteres.', ['campo' => 'notas']);
        }

        // La repetición del alta con el mismo uuid devuelve el estado actual y no crea nada.
        $existente = $this->de_cliente($client, $uuid);
        if ($existente !== null) {
            return $this->ok(200, $this->plan_de_subida($existente));
        }

        if ($bytes > $this->max_bytes()) {
            return $this->error(413, 'demasiado_grande', 'El video supera el tamaño máximo permitido (' . $this->max_bytes() . ' bytes).');
        }

        $parte_bytes = $this->parte_bytes();

        $edicion = new MetaVideoEdicion();
        $edicion->client_id        = (int) $client->id;
        $edicion->uuid             = $uuid;
        $edicion->nombre_archivo   = $nombre;
        $edicion->mime             = $mime;
        $edicion->bytes            = $bytes;
        $edicion->parte_bytes      = $parte_bytes;
        $edicion->partes_totales   = $this->cantidad_de_partes($bytes, $parte_bytes);
        $edicion->partes_recibidas = [];
        $edicion->estado           = MetaVideoEdicion::ESTADO_SUBIENDO;
        $edicion->etapa            = $etapa;
        $edicion->guion            = $guion;
        $edicion->notas            = $notas;
        $edicion->save();

        return $this->ok(201, $this->plan_de_subida($edicion));
    }

    /* ==============================================================================================
     | Recepción de una parte (la comparten el crudo y el editado)
     |============================================================================================= */

    /**
     * Valida y guarda una parte. La fila ya viene bloqueada por el llamador (dentro de una transacción).
     *
     * @param MetaVideoEdicion $edicion
     * @param string           $tipo    `crudo` o `editado`.
     * @param mixed            $indice  Tal cual llegó (se valida acá).
     * @param mixed            $sha     Tal cual llegó (se valida acá).
     * @param mixed            $archivo Lo que haya llegado en el campo `parte`.
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 200 `{indice, recibidas}` o el error.
     */
    private function recibir_parte(MetaVideoEdicion $edicion, $tipo, $indice, $sha, $archivo)
    {
        $es_crudo = $tipo === 'crudo';

        // Tamaño total, cantidad de partes y mapa de recibidas según el tramo (crudo o editado).
        $bytes_totales = $es_crudo ? (int) $edicion->bytes : (int) $edicion->editado_bytes;
        $total         = $es_crudo ? (int) $edicion->partes_totales : (int) $edicion->editado_partes_totales;
        $mapa          = $es_crudo ? (array) $edicion->partes_recibidas : (array) $edicion->editado_partes_recibidas;
        $prefijo       = $es_crudo ? 'parte_' : 'editado_parte_';

        if ($total < 1) {
            return $this->error(409, 'sin_iniciar', 'Primero hay que iniciar la subida del editado.');
        }

        if (! (is_int($indice) || (is_string($indice) && preg_match('/^-?\d+$/', $indice) === 1))
            || (int) $indice < 0 || (int) $indice >= $total) {
            return $this->error(422, 'validacion', 'El índice de la parte tiene que estar entre 0 y ' . ($total - 1) . '.', ['campo' => 'indice']);
        }
        $indice = (int) $indice;

        $sha = is_string($sha) ? strtolower(trim($sha)) : '';
        if (preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
            return $this->error(422, 'validacion', 'El sha256 de la parte no es válido.', ['campo' => 'sha256']);
        }

        if (! $archivo instanceof UploadedFile || ! $archivo->isValid() || $archivo->getRealPath() === false) {
            return $this->error(422, 'validacion', 'Falta el archivo de la parte.', ['campo' => 'parte']);
        }

        $esperados = $this->bytes_esperados($indice, $total, $bytes_totales, (int) $edicion->parte_bytes);
        if ((int) $archivo->getSize() !== $esperados) {
            return $this->error(422, 'validacion', 'La parte ' . $indice . ' tiene que medir ' . $esperados . ' bytes.', ['campo' => 'parte']);
        }

        $calculado = (string) hash_file('sha256', $archivo->getRealPath());
        if (! hash_equals($calculado, $sha)) {
            return $this->error(422, 'validacion', 'La parte llegó dañada: el sha256 no coincide.', ['campo' => 'sha256']);
        }

        $nombre = $prefijo . $indice;
        $ruta   = $edicion->carpeta() . '/' . $nombre;

        // Una parte repetida con el mismo sha (y el archivo todavía en el disco) no se reescribe.
        $repetida = isset($mapa[$indice]) && hash_equals((string) $mapa[$indice], $sha) && Storage::disk('local')->exists($ruta);
        if (! $repetida) {
            Storage::disk('local')->putFileAs($edicion->carpeta(), $archivo, $nombre);
            $mapa[$indice] = $sha;

            if ($es_crudo) {
                $edicion->partes_recibidas = $mapa;
            } else {
                $edicion->editado_partes_recibidas = $mapa;
            }
            $edicion->save();
        }

        return $this->ok(200, ['indice' => $indice, 'recibidas' => count($mapa)]);
    }

    /**
     * Une las partes `{prefijo}0 ... {prefijo}N-1` en un solo archivo copiando de a flujos (nunca se carga entero en memoria).
     *
     * @param MetaVideoEdicion $edicion
     * @param string           $prefijo        `parte_` o `editado_parte_`.
     * @param int              $total          Cantidad de partes.
     * @param string           $ruta_relativa  Destino dentro del disco `local`.
     *
     * @return void
     *
     * @throws \RuntimeException Si no se puede leer una parte o escribir el destino.
     */
    private function unir_las_partes(MetaVideoEdicion $edicion, $prefijo, $total, $ruta_relativa)
    {
        $disco   = Storage::disk('local');
        $destino = $disco->path($ruta_relativa);

        $salida = @fopen($destino, 'wb');
        if ($salida === false) {
            throw new \RuntimeException('No se pudo escribir el video unido.');
        }

        try {
            for ($indice = 0; $indice < $total; $indice++) {
                $entrada = @fopen($disco->path($edicion->carpeta() . '/' . $prefijo . $indice), 'rb');
                if ($entrada === false) {
                    throw new \RuntimeException('No se pudo leer la parte ' . $indice . '.');
                }
                try {
                    stream_copy_to_stream($entrada, $salida);
                } finally {
                    fclose($entrada);
                }
            }
        } finally {
            fclose($salida);
        }
    }

    /**
     * Si alguna parte marcada como recibida ya no está en el disco, la saca de `recibidas` (el que sube la vuelve a mandar),
     * guarda la fila y devuelve el 409 `{error, faltan:[i]}`; si están todas devuelve null y se puede unir.
     * La fila ya viene bloqueada por el llamador, dentro de su transacción (el 409 se devuelve, no se lanza, así que se confirma).
     *
     * @param MetaVideoEdicion $edicion
     * @param string           $tipo    `crudo` o `editado`.
     * @param string           $prefijo `parte_` o `editado_parte_`.
     * @param int              $total   Cantidad de partes.
     *
     * @return array{http: int, cuerpo: array<string, mixed>}|null
     */
    private function error_si_falta_alguna_parte(MetaVideoEdicion $edicion, $tipo, $prefijo, $total)
    {
        $es_crudo = $tipo === 'crudo';
        $mapa     = $es_crudo ? (array) $edicion->partes_recibidas : (array) $edicion->editado_partes_recibidas;

        // Índices cuyo archivo no está en el disco.
        $ausentes = [];
        for ($indice = 0; $indice < $total; $indice++) {
            if (! Storage::disk('local')->exists($edicion->carpeta() . '/' . $prefijo . $indice)) {
                $ausentes[] = $indice;
                unset($mapa[$indice]);
            }
        }

        if ($ausentes === []) {
            return null;
        }

        if ($es_crudo) {
            $edicion->partes_recibidas = $mapa;
        } else {
            $edicion->editado_partes_recibidas = $mapa;
        }
        $edicion->save();

        return $this->error(409, 'faltan_partes', 'Faltan partes del video en el servidor: volvé a mandar las que se listan.', ['faltan' => $ausentes]);
    }

    /**
     * Borra del disco las partes sueltas de un tramo.
     *
     * @param MetaVideoEdicion $edicion
     * @param string           $prefijo
     * @param int              $total
     *
     * @return void
     */
    private function borrar_partes(MetaVideoEdicion $edicion, $prefijo, $total)
    {
        for ($indice = 0; $indice < $total; $indice++) {
            Storage::disk('local')->delete($edicion->carpeta() . '/' . $prefijo . $indice);
        }
    }

    /* ==============================================================================================
     | V2 · V3 · V4 · V5 (ERP)
     |============================================================================================= */

    /**
     * V2: recibe una parte del crudo.
     *
     * @param Client $client
     * @param string $uuid
     * @param mixed  $indice
     * @param mixed  $sha
     * @param mixed  $archivo
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function subir_parte(Client $client, $uuid, $indice, $sha, $archivo)
    {
        return DB::transaction(function () use ($client, $uuid, $indice, $sha, $archivo) {
            $edicion = $this->de_cliente($client, $uuid, true);

            if ($edicion === null) {
                return $this->error(404, 'no_existe', 'No existe ese video.');
            }

            if ($edicion->estado !== MetaVideoEdicion::ESTADO_SUBIENDO) {
                return $this->error(409, 'ya_completo', 'El video ya está completo: no recibe más partes.');
            }

            return $this->recibir_parte($edicion, 'crudo', $indice, $sha, $archivo);
        });
    }

    /**
     * V3: une las partes, calcula el sha256 del crudo y lo deja `en_cola`.
     *
     * @param Client $client
     * @param string $uuid
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 200 `{estado, sha256}` · 409 `{faltan}`.
     */
    public function completar(Client $client, $uuid)
    {
        return DB::transaction(function () use ($client, $uuid) {
            $edicion = $this->de_cliente($client, $uuid, true);

            if ($edicion === null) {
                return $this->error(404, 'no_existe', 'No existe ese video.');
            }

            // Completar otra vez (el ERP no vio la respuesta) devuelve lo ya resuelto.
            if ($edicion->estado !== MetaVideoEdicion::ESTADO_SUBIENDO) {
                return $this->ok(200, ['estado' => $edicion->estado, 'sha256' => $edicion->sha256]);
            }

            $mapa   = (array) $edicion->partes_recibidas;
            $total  = (int) $edicion->partes_totales;
            $faltan = $this->faltantes($mapa, $total);

            if ($faltan !== []) {
                return $this->error(409, 'faltan_partes', 'Faltan ' . count($faltan) . ' partes del video.', ['faltan' => $faltan]);
            }

            $ausente = $this->error_si_falta_alguna_parte($edicion, 'crudo', 'parte_', $total);
            if ($ausente !== null) {
                return $ausente;
            }

            $ruta_relativa = $edicion->carpeta() . '/crudo.' . self::MIMES[$edicion->mime];
            $this->unir_las_partes($edicion, 'parte_', $total, $ruta_relativa);

            $ruta_absoluta = Storage::disk('local')->path($ruta_relativa);
            if ((int) filesize($ruta_absoluta) !== (int) $edicion->bytes) {
                Storage::disk('local')->delete($ruta_relativa);

                return $this->error(422, 'tamano_distinto', 'Las partes no suman el tamaño declarado: volvé a subir el video.');
            }

            $this->borrar_partes($edicion, 'parte_', $total);

            $edicion->sha256     = (string) hash_file('sha256', $ruta_absoluta);
            $edicion->crudo_path = $ruta_relativa;
            $edicion->estado     = MetaVideoEdicion::ESTADO_EN_COLA;
            $edicion->save();

            return $this->ok(200, ['estado' => $edicion->estado, 'sha256' => $edicion->sha256]);
        });
    }

    /**
     * V4: estado del video para el ERP.
     *
     * @param Client $client
     * @param string $uuid
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function estado(Client $client, $uuid)
    {
        $edicion = $this->de_cliente($client, $uuid);

        if ($edicion === null) {
            return $this->error(404, 'no_existe', 'No existe ese video.');
        }

        $editado = null;
        if ($edicion->estado === MetaVideoEdicion::ESTADO_EDITADO) {
            $editado = [
                'bytes'             => (int) $edicion->editado_bytes,
                'duracion_segundos' => $edicion->editado_duracion_segundos !== null ? (int) $edicion->editado_duracion_segundos : null,
            ];
        }

        return $this->ok(200, [
            'uuid'             => $edicion->uuid,
            'estado'           => $edicion->estado,
            'partes_recibidas' => $edicion->indices_recibidos(),
            'editado'          => $editado,
            'nota'             => $edicion->nota,
        ]);
    }

    /**
     * V5: URL firmada (6 horas, con rangos) del video editado.
     *
     * @param Client $client
     * @param string $uuid
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 409 si todavía no está `editado`.
     */
    public function enlace_del_editado(Client $client, $uuid)
    {
        $edicion = $this->de_cliente($client, $uuid);

        if ($edicion === null) {
            return $this->error(404, 'no_existe', 'No existe ese video.');
        }

        if ($edicion->estado !== MetaVideoEdicion::ESTADO_EDITADO
            || $edicion->editado_path === null
            || ! Storage::disk('local')->exists($edicion->editado_path)) {
            return $this->error(409, 'no_editado', 'El video todavía no está editado.');
        }

        $vence = now()->addHours(self::HORAS_ENLACE_EDITADO);
        $url   = URL::temporarySignedRoute('meta-videos.editado.file', $vence, ['id' => (int) $edicion->id]);

        return $this->ok(200, ['url' => $url, 'vence_at' => $vence->toIso8601String()]);
    }

    /* ==============================================================================================
     | Cola de Lucas
     |============================================================================================= */

    /**
     * La fila como la ve Lucas (PC o admin-spa).
     *
     * @param MetaVideoEdicion $edicion
     *
     * @return array<string, mixed>
     */
    public function a_json(MetaVideoEdicion $edicion)
    {
        return [
            'id'                        => (int) $edicion->id,
            'uuid'                      => $edicion->uuid,
            'client_id'                 => (int) $edicion->client_id,
            'cliente'                   => $edicion->relationLoaded('client') && $edicion->client !== null
                ? (string) ($edicion->client->company_name !== null && $edicion->client->company_name !== '' ? $edicion->client->company_name : $edicion->client->name)
                : null,
            'nombre_archivo'            => $edicion->nombre_archivo,
            'bytes'                     => (int) $edicion->bytes,
            'mime'                      => $edicion->mime,
            'etapa'                     => $edicion->etapa,
            'guion'                     => $edicion->guion,
            'notas'                     => $edicion->notas,
            'estado'                    => $edicion->estado,
            'nota'                      => $edicion->nota,
            'worker_id'                 => $edicion->worker_id,
            'lease_expires_at'          => $edicion->lease_expires_at !== null ? $edicion->lease_expires_at->toIso8601String() : null,
            'editado_bytes'             => $edicion->editado_bytes !== null ? (int) $edicion->editado_bytes : null,
            'editado_mime'              => $edicion->editado_bytes !== null || $edicion->editado_path !== null ? $this->mime_del_editado($edicion) : null,
            'editado_duracion_segundos' => $edicion->editado_duracion_segundos !== null ? (int) $edicion->editado_duracion_segundos : null,
            'crudo_borrado'             => $edicion->crudo_borrado_at !== null,
            'avisado'                   => $edicion->avisado_at !== null,
            'resuelto_at'               => $edicion->resuelto_at !== null ? $edicion->resuelto_at->toIso8601String() : null,
            'created_at'                => $edicion->created_at !== null ? $edicion->created_at->toIso8601String() : null,
        ];
    }

    /**
     * Lo que la PC de Lucas puede tomar: los `en_cola` y los `editando` con el lease vencido, los más viejos primero.
     *
     * @return array{videos: array<int, array<string, mixed>>}
     */
    public function pendientes()
    {
        $filas = MetaVideoEdicion::query()
            ->where(function ($consulta) {
                $consulta->where('estado', MetaVideoEdicion::ESTADO_EN_COLA)
                    ->orWhere(function ($vencidos) {
                        $vencidos->where('estado', MetaVideoEdicion::ESTADO_EDITANDO)
                            ->where(function ($lease) {
                                $lease->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', now());
                            });
                    });
            })
            ->orderBy('id')
            ->limit(100)
            ->get();

        return ['videos' => $filas->map(function (MetaVideoEdicion $fila) {
            return $this->a_json($fila);
        })->values()->all()];
    }

    /**
     * Todo lo que ya terminó de subirse (cualquier estado menos `subiendo` y `abandonado`), lo más nuevo primero, para admin-spa.
     *
     * @return array{videos: array<int, array<string, mixed>>}
     */
    public function listado()
    {
        $filas = MetaVideoEdicion::query()
            ->with('client')
            ->whereNotIn('estado', [MetaVideoEdicion::ESTADO_SUBIENDO, MetaVideoEdicion::ESTADO_ABANDONADO])
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return ['videos' => $filas->map(function (MetaVideoEdicion $fila) {
            return $this->a_json($fila);
        })->values()->all()];
    }

    /**
     * Si el token es el del lease vigente de un video que está `editando`.
     *
     * @param MetaVideoEdicion $edicion
     * @param string|null      $token
     *
     * @return bool
     */
    private function lease_valido(MetaVideoEdicion $edicion, $token)
    {
        return $edicion->estado === MetaVideoEdicion::ESTADO_EDITANDO
            && $edicion->lease_coincide($token)
            && $edicion->lease_vigente();
    }

    /**
     * La respuesta de un lease que no sirve (vencido, de otro worker o inexistente).
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    private function lease_invalido()
    {
        return $this->error(423, 'lease_invalido', 'La reserva no es válida o venció: volvé a reservar el video.');
    }

    /**
     * Reserva un video con lease (o renueva el propio).
     *
     * @param int         $id
     * @param string      $worker Quién lo toma (`pc-lucas`, `admin-spa`).
     * @param string|null $token  Token propio para renovar.
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 409 `no_en_cola` · 423 `reservado_por_otro`.
     */
    public function reservar($id, $worker, $token = null)
    {
        return DB::transaction(function () use ($id, $worker, $token) {
            $edicion = MetaVideoEdicion::where('id', (int) $id)->lockForUpdate()->first();

            if ($edicion === null) {
                return $this->error(404, 'no_existe', 'No existe ese video.');
            }

            // Renueva el mismo worker con su mismo token mientras siga `editando` y nadie más lo haya tomado (si otro lo
            // reservó, el hash del token cambió y no coincide). Vale aunque el lease haya vencido: así una pausa larga no
            // le hace perder las partes ya subidas.
            $renueva = $edicion->estado === MetaVideoEdicion::ESTADO_EDITANDO
                && $edicion->lease_coincide($token)
                && $edicion->worker_id === mb_substr((string) $worker, 0, 60);

            if (! $renueva) {
                if ($edicion->estado === MetaVideoEdicion::ESTADO_EDITANDO && $edicion->lease_vigente()) {
                    return $this->error(423, 'reservado_por_otro', 'Otro proceso está editando este video.');
                }

                $libre = $edicion->estado === MetaVideoEdicion::ESTADO_EN_COLA
                    || $edicion->estado === MetaVideoEdicion::ESTADO_EDITANDO;

                if (! $libre) {
                    return $this->error(409, 'no_en_cola', 'El video no está en la cola, está ' . $edicion->estado . '.');
                }

                // Una reserva de OTRO worker (o sin el token propio) arranca limpia: lo que quedó a medio subir del lease anterior
                // se descarta.
                $this->borrar_partes($edicion, 'editado_parte_', (int) $edicion->editado_partes_totales);
                $edicion->editado_bytes          = null;
                $edicion->editado_mime           = null;
                $edicion->editado_partes_totales = 0;
                $edicion->editado_partes_recibidas = [];

                $token                = Str::random(64);
                $edicion->worker_id   = mb_substr((string) $worker, 0, 60);
                $edicion->lease_hash  = hash('sha256', $token);
                $edicion->estado      = MetaVideoEdicion::ESTADO_EDITANDO;
            }

            $edicion->lease_expires_at = now()->addMinutes($this->lease_minutos());
            $edicion->save();

            return $this->ok(200, array_merge($this->a_json($edicion), [
                'lease_token'      => $token,
                'lease_expires_at' => $edicion->lease_expires_at->toIso8601String(),
            ]));
        });
    }

    /**
     * Arranca (o retoma) la subida del editado.
     *
     * @param int    $id
     * @param string $token
     * @param mixed  $bytes Tamaño del editado.
     * @param mixed  $mime  Tipo del editado (`video/mp4`, `video/quicktime` o `video/webm`); null = el del crudo.
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 200 `{parte_bytes, partes_totales, partes_recibidas}`.
     */
    public function editado_iniciar($id, $token, $bytes, $mime = null)
    {
        return DB::transaction(function () use ($id, $token, $bytes, $mime) {
            $edicion = MetaVideoEdicion::where('id', (int) $id)->lockForUpdate()->first();

            if ($edicion === null) {
                return $this->error(404, 'no_existe', 'No existe ese video.');
            }

            if (! $this->lease_valido($edicion, $token)) {
                return $this->lease_invalido();
            }

            if (! (is_int($bytes) || (is_string($bytes) && ctype_digit($bytes))) || (int) $bytes < 1) {
                return $this->error(422, 'validacion', 'El tamaño del editado tiene que ser un entero mayor a cero.', ['campo' => 'bytes']);
            }

            if ((int) $bytes > $this->max_bytes()) {
                return $this->error(413, 'demasiado_grande', 'El editado supera el tamaño máximo permitido.');
            }

            // El mime es opcional: sin él vale el del crudo (y se guarda ese). Uno que no sea de video admitido es un 422.
            $mime_editado = (string) $edicion->mime;
            if ($mime !== null && $mime !== '') {
                $mime_editado = is_string($mime) ? strtolower(trim($mime)) : '';
                if (! isset(self::MIMES[$mime_editado])) {
                    return $this->error(422, 'validacion', 'El tipo de video no está admitido (mp4, mov o webm).', ['campo' => 'mime']);
                }
            }
            $edicion->editado_mime = $mime_editado;

            // Iniciar de nuevo con el mismo tamaño retoma lo ya subido; con otro tamaño arranca de cero.
            if ((int) $edicion->editado_bytes !== (int) $bytes || (int) $edicion->editado_partes_totales < 1) {
                $this->borrar_partes($edicion, 'editado_parte_', (int) $edicion->editado_partes_totales);
                $edicion->editado_bytes            = (int) $bytes;
                $edicion->editado_partes_totales   = $this->cantidad_de_partes((int) $bytes, (int) $edicion->parte_bytes);
                $edicion->editado_partes_recibidas = [];
            }

            $edicion->lease_expires_at = now()->addMinutes($this->lease_minutos());
            $edicion->save();

            return $this->ok(200, [
                'parte_bytes'      => (int) $edicion->parte_bytes,
                'partes_totales'   => (int) $edicion->editado_partes_totales,
                'partes_recibidas' => $edicion->indices_editado_recibidos(),
            ]);
        });
    }

    /**
     * Recibe una parte del editado (renueva el lease: mientras suba partes, la reserva sigue viva).
     *
     * @param int    $id
     * @param string $token
     * @param mixed  $indice
     * @param mixed  $sha
     * @param mixed  $archivo
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function editado_parte($id, $token, $indice, $sha, $archivo)
    {
        return DB::transaction(function () use ($id, $token, $indice, $sha, $archivo) {
            $edicion = MetaVideoEdicion::where('id', (int) $id)->lockForUpdate()->first();

            if ($edicion === null) {
                return $this->error(404, 'no_existe', 'No existe ese video.');
            }

            if (! $this->lease_valido($edicion, $token)) {
                return $this->lease_invalido();
            }

            $resultado = $this->recibir_parte($edicion, 'editado', $indice, $sha, $archivo);

            if ($resultado['http'] === 200) {
                $edicion->lease_expires_at = now()->addMinutes($this->lease_minutos());
                $edicion->save();
            }

            return $resultado;
        });
    }

    /**
     * Une las partes del editado y deja el video `editado`; avisa al ERP.
     *
     * @param int      $id
     * @param string   $token
     * @param mixed    $duracion Duración en segundos (opcional).
     *
     * @return array{http: int, cuerpo: array<string, mixed>} 200 `{estado, sha256}` · 409 `{faltan}`.
     */
    public function editado_completar($id, $token, $duracion = null)
    {
        $avisar_id = null;

        $resultado = DB::transaction(function () use ($id, $token, $duracion, &$avisar_id) {
            $edicion = MetaVideoEdicion::where('id', (int) $id)->lockForUpdate()->first();

            if ($edicion === null) {
                return $this->error(404, 'no_existe', 'No existe ese video.');
            }

            // Repetir el completar con el mismo lease no cambia nada ni vuelve a avisar.
            if ($edicion->estado === MetaVideoEdicion::ESTADO_EDITADO && $edicion->lease_coincide($token)) {
                return $this->ok(200, ['estado' => $edicion->estado, 'sha256' => $edicion->editado_sha256]);
            }

            if (! $this->lease_valido($edicion, $token)) {
                return $this->lease_invalido();
            }

            if ($duracion !== null && $duracion !== '' && (! (is_int($duracion) || (is_string($duracion) && ctype_digit($duracion))) || (int) $duracion < 0)) {
                return $this->error(422, 'validacion', 'La duración tiene que ser un entero de segundos.', ['campo' => 'duracion_segundos']);
            }

            $total  = (int) $edicion->editado_partes_totales;
            $faltan = $total < 1
                ? [0]
                : $this->faltantes((array) $edicion->editado_partes_recibidas, $total);

            if ($faltan !== []) {
                return $this->error(409, 'faltan_partes', 'Faltan partes del video editado.', ['faltan' => $faltan]);
            }

            $ausente = $this->error_si_falta_alguna_parte($edicion, 'editado', 'editado_parte_', $total);
            if ($ausente !== null) {
                return $ausente;
            }

            // El editado se guarda con la extensión de su propio mime (puede no ser el del crudo).
            $ruta_relativa = $edicion->carpeta() . '/editado.' . $this->extension_del_editado($edicion);
            $this->unir_las_partes($edicion, 'editado_parte_', $total, $ruta_relativa);

            $ruta_absoluta = Storage::disk('local')->path($ruta_relativa);
            if ((int) filesize($ruta_absoluta) !== (int) $edicion->editado_bytes) {
                Storage::disk('local')->delete($ruta_relativa);

                return $this->error(422, 'tamano_distinto', 'Las partes no suman el tamaño declarado: volvé a subir el editado.');
            }

            $this->borrar_partes($edicion, 'editado_parte_', $total);

            $edicion->editado_sha256              = (string) hash_file('sha256', $ruta_absoluta);
            $edicion->editado_path                = $ruta_relativa;
            $edicion->editado_bytes               = (int) filesize($ruta_absoluta);
            $edicion->editado_duracion_segundos   = ($duracion !== null && $duracion !== '') ? (int) $duracion : null;
            $edicion->editado_partes_totales      = 0;
            $edicion->editado_partes_recibidas    = [];
            $edicion->estado                      = MetaVideoEdicion::ESTADO_EDITADO;
            $edicion->lease_expires_at            = null;
            $edicion->resuelto_at                 = now();
            $edicion->nota                        = null;
            $edicion->save();

            $avisar_id = (int) $edicion->id;

            return $this->ok(200, ['estado' => $edicion->estado, 'sha256' => $edicion->editado_sha256]);
        });

        // Se avisa fuera de la transacción: el worker no puede ver el video antes de que esté confirmado.
        if ($avisar_id !== null) {
            $this->despachar_aviso($avisar_id);
        }

        return $resultado;
    }

    /**
     * Rechaza el video (la nota le llega al dueño) y avisa al ERP.
     *
     * @param int         $id
     * @param mixed       $nota  Obligatoria.
     * @param string|null $token Obligatorio sólo si otro tiene el lease vigente.
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function rechazar($id, $nota, $token = null)
    {
        $avisar_id = null;

        $resultado = DB::transaction(function () use ($id, $nota, $token, &$avisar_id) {
            $edicion = MetaVideoEdicion::where('id', (int) $id)->lockForUpdate()->first();

            if ($edicion === null) {
                return $this->error(404, 'no_existe', 'No existe ese video.');
            }

            $nota = is_string($nota) ? trim($nota) : '';
            if ($nota === '' || mb_strlen($nota) > 1000) {
                return $this->error(422, 'validacion', 'La nota es obligatoria y admite hasta 1000 caracteres.', ['campo' => 'nota']);
            }

            $abierto = $edicion->estado === MetaVideoEdicion::ESTADO_EN_COLA
                || $edicion->estado === MetaVideoEdicion::ESTADO_EDITANDO;

            if (! $abierto) {
                return $this->error(409, 'no_rechazable', 'El video no se puede rechazar en el estado ' . $edicion->estado . '.');
            }

            // Si otro tiene la reserva vigente, sólo la puede cerrar quien tenga su token.
            if ($edicion->estado === MetaVideoEdicion::ESTADO_EDITANDO && $edicion->lease_vigente() && ! $edicion->lease_coincide($token)) {
                return $this->error(423, 'reservado_por_otro', 'Otro proceso está editando este video.');
            }

            $this->borrar_partes($edicion, 'editado_parte_', (int) $edicion->editado_partes_totales);

            $edicion->estado                   = MetaVideoEdicion::ESTADO_RECHAZADO;
            $edicion->nota                     = $nota;
            $edicion->lease_expires_at         = null;
            $edicion->editado_bytes            = null;
            $edicion->editado_partes_totales   = 0;
            $edicion->editado_partes_recibidas = [];
            $edicion->resuelto_at              = now();
            $edicion->save();

            $avisar_id = (int) $edicion->id;

            return $this->ok(200, ['estado' => $edicion->estado]);
        });

        if ($avisar_id !== null) {
            $this->despachar_aviso($avisar_id);
        }

        return $resultado;
    }

    /**
     * Encola el aviso V6 al ERP (cola `database`, la que levanta el scheduler).
     *
     * @param int $edicion_id
     *
     * @return void
     */
    private function despachar_aviso($edicion_id)
    {
        AvisarEstadoDeVideoAlErpJob::dispatch((int) $edicion_id)->onConnection('database');
    }

    /* ==============================================================================================
     | Archivos
     |============================================================================================= */

    /**
     * Ruta absoluta del crudo si todavía está en el disco (null si se borró o nunca se unió).
     *
     * @param MetaVideoEdicion $edicion
     *
     * @return string|null
     */
    public function ruta_del_crudo(MetaVideoEdicion $edicion)
    {
        if ($edicion->crudo_path === null || $edicion->crudo_borrado_at !== null || ! Storage::disk('local')->exists($edicion->crudo_path)) {
            return null;
        }

        return Storage::disk('local')->path($edicion->crudo_path);
    }

    /**
     * Ruta absoluta del editado si está en el disco (null si no).
     *
     * @param MetaVideoEdicion $edicion
     *
     * @return string|null
     */
    public function ruta_del_editado(MetaVideoEdicion $edicion)
    {
        if ($edicion->estado !== MetaVideoEdicion::ESTADO_EDITADO || $edicion->editado_path === null || ! Storage::disk('local')->exists($edicion->editado_path)) {
            return null;
        }

        return Storage::disk('local')->path($edicion->editado_path);
    }

    /**
     * URL firmada para bajar el crudo desde el navegador (admin-spa).
     *
     * @param int $id
     *
     * @return array{http: int, cuerpo: array<string, mixed>}
     */
    public function enlace_del_crudo($id)
    {
        $edicion = MetaVideoEdicion::find((int) $id);

        if ($edicion === null) {
            return $this->error(404, 'no_existe', 'No existe ese video.');
        }

        if ($this->ruta_del_crudo($edicion) === null) {
            return $this->error(404, 'crudo_borrado', 'El crudo ya no está en el servidor.');
        }

        $vence = now()->addHours(self::HORAS_ENLACE_CRUDO);
        $url   = URL::temporarySignedRoute('meta-videos.crudo.file', $vence, ['id' => (int) $edicion->id]);

        return $this->ok(200, ['url' => $url, 'vence_at' => $vence->toIso8601String()]);
    }

    /* ==============================================================================================
     | Limpieza
     |============================================================================================= */

    /**
     * Limpieza diaria. Se puede correr las veces que se quiera.
     *
     *  1. Borra el crudo de lo `editado` o `rechazado` hace 30 días o más y deja `crudo_borrado_at` (el editado no se toca).
     *  2. Abandona lo que sigue `subiendo` sin partes nuevas hace más de `dias_subida_abandonada` días: borra sus partes, lo
     *     marca `abandonado` y deja `crudo_borrado_at`.
     *  3. Devuelve a `en_cola` lo `editando` con el lease vencido hace más de esos días: borra sus `editado_parte_N` y
     *     conserva el crudo.
     *
     * @return int Cantidad de crudos borrados por antigüedad (punto 1).
     */
    public function limpiar()
    {
        $limite   = now()->subDays((int) config('services.meta_videos.retencion_dias', 30));
        $borrados = 0;

        $filas = MetaVideoEdicion::query()
            ->whereIn('estado', [MetaVideoEdicion::ESTADO_EDITADO, MetaVideoEdicion::ESTADO_RECHAZADO])
            ->whereNull('crudo_borrado_at')
            ->whereNotNull('resuelto_at')
            ->where('resuelto_at', '<=', $limite)
            ->orderBy('id')
            ->get();

        foreach ($filas as $fila) {
            if ($fila->crudo_path !== null) {
                Storage::disk('local')->delete($fila->crudo_path);
            }

            $fila->crudo_borrado_at = now();
            $fila->save();
            $borrados++;

            Log::info('MetaVideoEdicionService: crudo borrado por antigüedad.', ['edicion_id' => (int) $fila->id, 'client_id' => (int) $fila->client_id]);
        }

        $this->abandonar_subidas_colgadas();
        $this->liberar_ediciones_colgadas();

        return $borrados;
    }

    /**
     * Pasa a `abandonado` las subidas del crudo que llevan más de `dias_subida_abandonada` días sin recibir partes nuevas
     * (`updated_at` cambia con cada parte nueva): borra las partes sueltas y deja `crudo_borrado_at`.
     *
     * @return int Cantidad de subidas abandonadas.
     */
    private function abandonar_subidas_colgadas()
    {
        $limite     = now()->subDays($this->dias_subida_abandonada());
        $abandonadas = 0;

        $filas = MetaVideoEdicion::query()
            ->where('estado', MetaVideoEdicion::ESTADO_SUBIENDO)
            ->where('updated_at', '<=', $limite)
            ->orderBy('id')
            ->get();

        foreach ($filas as $fila) {
            $this->borrar_partes($fila, 'parte_', (int) $fila->partes_totales);

            $fila->estado           = MetaVideoEdicion::ESTADO_ABANDONADO;
            $fila->partes_recibidas = [];
            $fila->crudo_borrado_at = now();
            $fila->save();
            $abandonadas++;

            Log::info('MetaVideoEdicionService: subida abandonada.', ['edicion_id' => (int) $fila->id, 'client_id' => (int) $fila->client_id]);
        }

        return $abandonadas;
    }

    /**
     * Devuelve a `en_cola` lo que quedó `editando` con el lease vencido hace más de `dias_subida_abandonada` días: borra las
     * partes del editado a medio subir y suelta la reserva. El crudo no se toca.
     *
     * @return int Cantidad de ediciones liberadas.
     */
    private function liberar_ediciones_colgadas()
    {
        $limite    = now()->subDays($this->dias_subida_abandonada());
        $liberadas = 0;

        $filas = MetaVideoEdicion::query()
            ->where('estado', MetaVideoEdicion::ESTADO_EDITANDO)
            ->whereNotNull('lease_expires_at')
            ->where('lease_expires_at', '<=', $limite)
            ->orderBy('id')
            ->get();

        foreach ($filas as $fila) {
            $this->borrar_partes($fila, 'editado_parte_', (int) $fila->editado_partes_totales);

            $fila->estado                   = MetaVideoEdicion::ESTADO_EN_COLA;
            $fila->worker_id                = null;
            $fila->lease_hash               = null;
            $fila->lease_expires_at         = null;
            $fila->editado_bytes            = null;
            $fila->editado_mime             = null;
            $fila->editado_partes_totales   = 0;
            $fila->editado_partes_recibidas = [];
            $fila->save();
            $liberadas++;

            Log::info('MetaVideoEdicionService: edición colgada devuelta a la cola.', ['edicion_id' => (int) $fila->id, 'client_id' => (int) $fila->client_id]);
        }

        return $liberadas;
    }
}
