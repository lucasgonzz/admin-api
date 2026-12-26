<?php

namespace App\Services;

use App\Jobs\SyncClientRecapJob;
use App\Models\Client;
use App\Models\ClientRecap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Toda la lógica de los recaps anuales publicados por link (misión cruzada recap-anual-link): publicar, reemplazar, dar de
 * baja, buscar por código, registrar la vista, listar y armar el HTML que se sirve.
 *
 * Reglas que sostiene (están en el PLAN, §2):
 *
 *  - El HTML vive en el disco `local` (privado, `storage/app/recaps/`), con un nombre aleatorio que NUNCA lleva el código del
 *    link. El deploy del admin no toca `storage/`, así que sobrevive.
 *  - Reemplazar escribe primero el archivo nuevo, actualiza la fila y recién ahí borra el viejo: un corte a la mitad nunca deja
 *    un link sin archivo.
 *  - El código se conserva mientras el recap esté publicado; después de una baja se genera otro (el viejo queda muerto).
 *  - La base compara sin distinguir mayúsculas: después de buscar, el código se compara con `hash_equals`.
 *  - Todo cambio que le importa al sistema del cliente (publicar, dar de baja, reiniciar visto, primera vista) sube
 *    `state_version` y encola el push. Las vistas siguientes no.
 *  - Sobre un HTML de hasta 12 MB no se usan expresiones regulares: se busca con `stripos`/`strripos` y se corta con `substr`
 *    (el backtracking de un `preg_*` sobre 3,5 MB de base64 devuelve null y deja la página en blanco).
 */
class ClientRecapService
{
    /** Año mínimo aceptado. */
    const YEAR_MIN = 2020;

    /** Año máximo aceptado. */
    const YEAR_MAX = 2100;

    /** Carpeta del disco local donde quedan los HTML. */
    const CARPETA = 'recaps';

    /** Forma exacta de la ruta que genera `publish()`: carpeta, 40 alfanuméricos y `.html`. Cualquier otra no se sirve ni se borra. */
    const PATRON_DE_RUTA = '/^recaps\/[A-Za-z0-9]{40}\.html$/D';

    /**
     * El script del aviso de visto, con `__DESTINO__` en lugar de la URL (que se pone como string JSON ya entrecomillado).
     *
     * Vive entero en una constante para que `tests/recap-aviso.test.cjs` lo EJECUTE con node tal cual está acá.
     * Reglas: nada al cargar; sólo eventos de confianza (`isTrusted`); en `keydown` sólo Enter, espacio y flecha derecha; una sola
     * vez por carga; `sendBeacon` y, si no sale o no existe (el TypeError se atrapa), `fetch` POST `keepalive` `no-cors`. Todo en
     * try/catch: un fallo del aviso no puede frenar el recap.
     */
    const AVISO_JS = <<<'JS'
(function(){try{
var enviado=false;var destino=__DESTINO__;
function avisar(evento){try{
if(enviado||!evento||evento.isTrusted!==true){return;}
if(evento.type==="keydown"&&evento.key!=="Enter"&&evento.key!==" "&&evento.key!=="ArrowRight"){return;}
enviado=true;var salio=false;
try{salio=navigator.sendBeacon(destino);}catch(e){}
if(!salio){try{fetch(destino,{method:"POST",keepalive:true,mode:"no-cors"});}catch(e){}}
}catch(e){}}
["pointerup","click","keydown"].forEach(function(tipo){document.addEventListener(tipo,avisar,true);});
}catch(e){}})();
JS;

    /** Largo del código del link. */
    const LARGO_DEL_CODIGO = 24;

    /** Bytes del comienzo donde tiene que estar el `<meta charset`. */
    const BYTES_PARA_EL_CHARSET = 2048;

    /* ------------------------------------------------------------------------------------------
     | Validación del archivo
     |----------------------------------------------------------------------------------------- */

    /**
     * Valida el HTML a publicar.
     *
     * @param string $html         Contenido completo del archivo.
     * @param string $display_name Nombre del negocio que se declaró.
     * @param int    $year         Año del recap.
     *
     * @return array|null null si es válido; si no, ['error' => código, 'message' => texto].
     */
    public function validate_html($html, $display_name, $year)
    {
        $maximo = (int) config('services.recap.max_bytes', 12582912);

        if (strlen($html) > $maximo) {
            return ['error' => 'validacion', 'message' => 'El archivo pesa más de ' . round($maximo / 1048576) . ' MB.'];
        }

        if (! mb_check_encoding($html, 'UTF-8')) {
            return ['error' => 'validacion', 'message' => 'El archivo no es UTF-8.'];
        }

        if (stripos(substr($html, 0, self::BYTES_PARA_EL_CHARSET), '<meta charset') === false) {
            return ['error' => 'validacion', 'message' => 'Falta <meta charset> en los primeros ' . self::BYTES_PARA_EL_CHARSET . ' bytes.'];
        }

        if (stripos($html, '</body>') === false) {
            return ['error' => 'validacion', 'message' => 'Falta el cierre </body>.'];
        }

        // El título tiene que nombrar al negocio y al año: es la segunda llave contra publicar el recap de uno en el link de otro.
        $titulo = $this->extract_title($html);

        if ($titulo === null || mb_stripos($titulo, $display_name) === false || strpos($titulo, (string) $year) === false) {
            return ['error' => 'titulo_no_coincide', 'message' => 'El <title> del HTML tiene que contener el nombre del negocio y el año.'];
        }

        return null;
    }

    /**
     * Texto del `<title>` del HTML, con las entidades decodificadas (null si no hay).
     *
     * @param string $html Contenido completo.
     *
     * @return string|null
     */
    private function extract_title($html)
    {
        $inicio = stripos($html, '<title');
        if ($inicio === false) {
            return null;
        }

        $cierre_de_apertura = strpos($html, '>', $inicio);
        if ($cierre_de_apertura === false) {
            return null;
        }

        $fin = stripos($html, '</title>', $cierre_de_apertura);
        if ($fin === false) {
            return null;
        }

        return html_entity_decode(substr($html, $cierre_de_apertura + 1, $fin - $cierre_de_apertura - 1), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /* ------------------------------------------------------------------------------------------
     | Identidad del negocio
     |----------------------------------------------------------------------------------------- */

    /**
     * Si otro cliente del admin tiene el mismo `user_id` que éste.
     *
     * Pasa de verdad (El Kiosco Verde y Feitoamao, los dos con user_id=1): en ese caso el `user_id` solo no dice de quién es el
     * recap y el título se compara con el `nombre` del mismo pedido, o sea que tampoco lo prueba. Hace falta el campo `cliente`.
     *
     * @param Client $client Cliente de la URL.
     *
     * @return bool
     */
    public function shares_user_id(Client $client)
    {
        return $client->user_id !== null
            && Client::where('user_id', $client->user_id)->where('id', '!=', $client->id)->exists();
    }

    /**
     * Si el texto `cliente` del pedido nombra al cliente de la URL: igual (sin distinguir mayúsculas, tildes ni espacios de más)
     * a su `name`, su `company_name` o su `slug`. Igual, no "contiene": "Panadería" no alcanza para "Panadería Ñandú".
     *
     * @param Client $client Cliente de la URL.
     * @param string $texto  Texto recibido en `cliente`.
     *
     * @return bool
     */
    public function client_matches(Client $client, $texto)
    {
        $buscado = $this->normalize_name($texto);

        if ($buscado === '') {
            return false;
        }

        foreach ([$client->name, $client->company_name, $client->slug] as $candidato) {
            if ($candidato !== null && $this->normalize_name($candidato) === $buscado) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pasa un nombre a minúsculas, sin tildes y con los espacios colapsados, para compararlo.
     *
     * @param string $texto Nombre.
     *
     * @return string
     */
    private function normalize_name($texto)
    {
        $simple = Str::ascii(mb_strtolower(trim((string) $texto), 'UTF-8'));

        return trim((string) preg_replace('/\s+/', ' ', $simple));
    }

    /* ------------------------------------------------------------------------------------------
     | Publicar, dar de baja
     |----------------------------------------------------------------------------------------- */

    /**
     * Publica el recap de un cliente y año, o lo reemplaza si ya estaba publicado. Asume el HTML ya validado.
     *
     * @param Client $client          Cliente dueño.
     * @param int    $year            Año.
     * @param string $display_name    Nombre del negocio (vista previa).
     * @param string $html            Contenido ya validado.
     * @param bool   $reiniciar_visto Si vuelve a "no visto" (borra las fechas, conserva el contador).
     *
     * @return array [ClientRecap $recap, bool $creado] — creado = publicación nueva (o posterior a una baja): 201; false = reemplazo: 200.
     */
    public function publish(Client $client, $year, $display_name, $html, $reiniciar_visto = false)
    {
        $disco = Storage::disk('local');

        // Archivo nuevo con nombre aleatorio (sin el código): primero se escribe, recién después se toca la fila.
        $ruta_nueva = self::CARPETA . '/' . Str::random(40) . '.html';
        $disco->put($ruta_nueva, $html);

        // Qué pasó adentro de la transacción: se llena en el closure y se usa después de confirmar.
        $creado     = false;
        $ruta_vieja = null;

        try {
            /* Todo en UNA transacción y con la fila bloqueada (`lockForUpdate`): el guardado y la suba de `state_version` se
               confirman juntos o no se confirma nada, y una vista que llegue en ese instante espera en vez de pisar la versión. */
            $recap = DB::transaction(function () use ($client, $year, $display_name, $html, $reiniciar_visto, $ruta_nueva, &$creado, &$ruta_vieja) {
                $recap = ClientRecap::where('client_id', $client->id)->where('year', $year)->lockForUpdate()->first();

                // Publicación nueva si no había fila o si estaba dada de baja; si no, es un reemplazo.
                $creado     = $recap === null || ! $recap->is_published();
                $ruta_vieja = $recap === null ? null : $recap->file_path;

                if ($recap === null) {
                    $recap = new ClientRecap();
                    $recap->client_id = $client->id;
                    $recap->year      = $year;
                }

                if ($creado) {
                    $recap->token = $this->new_token();
                }

                $recap->display_name  = $display_name;
                $recap->file_path     = $ruta_nueva;
                $recap->file_bytes    = strlen($html);
                $recap->published_at  = now();
                // Con la fila bloqueada, leer y sumar es seguro.
                $recap->state_version = (int) $recap->state_version + 1;

                if ($reiniciar_visto) {
                    $recap->first_viewed_at = null;
                    $recap->last_viewed_at  = null;
                }

                $recap->save();

                return $recap;
            });
        } catch (\Throwable $error) {
            // La transacción no se confirmó (se deshizo todo): el archivo nuevo quedaría huérfano y el viejo sigue siendo el vigente.
            $disco->delete($ruta_nueva);

            throw $error;
        }

        // Recién con la fila apuntando al archivo nuevo se borra el viejo.
        $this->delete_file($ruta_vieja, $ruta_nueva);

        $this->enqueue_push($recap);

        return [$recap, $creado];
    }

    /**
     * Da de baja el recap de un cliente y año: borra el código y el archivo, y conserva las vistas. Idempotente.
     *
     * @param Client $client Cliente dueño.
     * @param int    $year   Año.
     *
     * @return ClientRecap|null null si nunca se publicó nada para ese cliente y año.
     */
    public function unpublish(Client $client, $year)
    {
        $recap = ClientRecap::where('client_id', $client->id)->where('year', $year)->first();

        if ($recap === null) {
            return null;
        }

        // Ya estaba de baja: nada que cambiar ni que empujar.
        if (! $recap->is_published()) {
            return $recap;
        }

        $ruta_vieja = $recap->file_path;

        // Una sola transacción con la fila bloqueada: la baja y la suba de la versión se confirman juntas.
        $hubo_baja = false;

        $recap = DB::transaction(function () use ($recap, &$ruta_vieja, &$hubo_baja) {
            $fila = ClientRecap::where('id', $recap->id)->lockForUpdate()->first();

            // Otra baja se adelantó mientras esperábamos el bloqueo: nada que cambiar.
            if ($fila === null || ! $fila->is_published()) {
                return $fila === null ? $recap : $fila;
            }

            $ruta_vieja = $fila->file_path;

            $fila->token         = null;
            $fila->file_path     = null;
            $fila->file_bytes    = 0;
            $fila->state_version = (int) $fila->state_version + 1;
            $fila->save();

            $hubo_baja = true;

            return $fila;
        });

        if (! $hubo_baja) {
            return $recap;
        }

        $this->delete_file($ruta_vieja, null);

        $this->enqueue_push($recap);

        return $recap;
    }

    /**
     * Genera un código que no esté usado.
     *
     * @return string 24 caracteres alfanuméricos (142 bits).
     */
    private function new_token()
    {
        do {
            $token = Str::random(self::LARGO_DEL_CODIGO);
        } while (ClientRecap::where('token', $token)->exists());

        return $token;
    }

    /**
     * Si una ruta guardada en la fila tiene la forma exacta que genera el servicio (`recaps/<40 alfanuméricos>.html`).
     *
     * La fila es escribible por otras vías (rutas genéricas del panel, un script): un `file_path` distinto podría apuntar a
     * cualquier archivo del disco. Con una ruta de otra forma el recap no se sirve y el archivo no se borra.
     *
     * @param string|null $ruta Ruta guardada.
     *
     * @return bool
     */
    public function is_valid_path($ruta)
    {
        return is_string($ruta) && preg_match(self::PATRON_DE_RUTA, $ruta) === 1;
    }

    /**
     * Borra un archivo del disco sin que un fallo tumbe la operación (queda un huérfano, no un error).
     *
     * @param string|null $ruta       Ruta a borrar.
     * @param string|null $ruta_viva  Ruta que NO se puede borrar (la que quedó en uso).
     *
     * @return void
     */
    private function delete_file($ruta, $ruta_viva)
    {
        // Una ruta que el servicio nunca genera no se toca: podría ser cualquier archivo del disco.
        if (! $this->is_valid_path($ruta) || $ruta === $ruta_viva) {
            return;
        }

        try {
            Storage::disk('local')->delete($ruta);
        } catch (\Throwable $error) {
            Log::warning('ClientRecapService: no se pudo borrar un archivo viejo.', ['error' => get_class($error)]);
        }
    }

    /**
     * Encola el push al sistema del cliente, siempre en la conexión `database` (nunca inline en el request).
     *
     * @param ClientRecap $recap Recap cuyo estado cambió.
     *
     * @return void
     */
    private function enqueue_push(ClientRecap $recap)
    {
        SyncClientRecapJob::dispatch($recap->id)->onConnection('database');
    }

    /* ------------------------------------------------------------------------------------------
     | Buscar y registrar vistas
     |----------------------------------------------------------------------------------------- */

    /**
     * Busca el recap publicado de un código.
     *
     * La base compara sin distinguir mayúsculas, así que después de encontrar la fila el código se compara de nuevo con
     * `hash_equals` (en tiempo constante): una letra con otra mayúscula es otro código y da null.
     *
     * @param string $token Código recibido en la URL.
     *
     * @return ClientRecap|null
     */
    public function find_by_token($token)
    {
        if (! is_string($token) || ! preg_match('/^[A-Za-z0-9]{' . self::LARGO_DEL_CODIGO . '}$/', $token)) {
            return null;
        }

        $recap = ClientRecap::where('token', $token)->first();

        if ($recap === null || ! is_string($recap->token) || ! hash_equals($recap->token, $token)) {
            return null;
        }

        return $recap;
    }

    /**
     * Registra que alguien empezó el recap.
     *
     * El contador sube con un UPDATE atómico. La primera vista se marca con `whereNull(first_viewed_at)->update()`: sólo quien
     * consigue cambiar la fila es "la primera", sube `state_version` y encola el push. Las siguientes no.
     *
     * @param ClientRecap $recap Recap visto.
     *
     * @return bool true si fue la primera vista.
     */
    public function register_view(ClientRecap $recap)
    {
        $ahora = now();

        DB::table('client_recaps')->where('id', $recap->id)->update([
            'views_count'    => DB::raw('views_count + 1'),
            'last_viewed_at' => $ahora,
            'updated_at'     => $ahora,
        ]);

        $es_la_primera = DB::table('client_recaps')
            ->where('id', $recap->id)
            ->whereNull('first_viewed_at')
            ->update([
                'first_viewed_at' => $ahora,
                'state_version'   => DB::raw('state_version + 1'),
            ]) === 1;

        if ($es_la_primera) {
            $this->enqueue_push($recap);
        }

        return $es_la_primera;
    }

    /* ------------------------------------------------------------------------------------------
     | Armar lo que se sirve
     |----------------------------------------------------------------------------------------- */

    /**
     * Si el archivo del recap está en el disco.
     *
     * @param ClientRecap $recap Recap.
     *
     * @return bool
     */
    public function file_exists(ClientRecap $recap)
    {
        return $this->is_valid_path($recap->file_path) && Storage::disk('local')->exists($recap->file_path);
    }

    /**
     * Arma el HTML a servir: las etiquetas de vista previa pegadas al `<meta charset>` y, salvo en modo prueba, el aviso de
     * visto antes del ÚLTIMO `</body>`.
     *
     * @param ClientRecap $recap       Recap publicado.
     * @param bool        $modo_prueba Con true no se inserta el aviso (para revisarlo sin marcarlo visto).
     *
     * @return string|null null si el archivo falta en el disco.
     */
    public function build_page(ClientRecap $recap, $modo_prueba)
    {
        if (! $this->file_exists($recap)) {
            return null;
        }

        $html = Storage::disk('local')->get($recap->file_path);

        if (! is_string($html) || $html === '') {
            return null;
        }

        $etiquetas = $this->preview_tags($recap);

        // Punto de inserción de las etiquetas: justo después del `>` del <meta charset>. La fuente en base64 pesa MB y está más
        // adelante en el <head>: las etiquetas tienen que quedar arriba de ella.
        $despues_del_charset = $this->position_after_charset($html);

        // Punto del aviso: antes del último </body> (puede haber otro escrito dentro de un texto).
        $cierre_del_body = $modo_prueba ? false : strripos($html, '</body>');

        if ($cierre_del_body === false || $cierre_del_body < $despues_del_charset) {
            return substr($html, 0, $despues_del_charset) . $etiquetas . substr($html, $despues_del_charset)
                . ($modo_prueba ? '' : $this->seen_script($recap));
        }

        // Se arma de una sola vez para no copiar varias veces un string de MB.
        return substr($html, 0, $despues_del_charset)
            . $etiquetas
            . substr($html, $despues_del_charset, $cierre_del_body - $despues_del_charset)
            . $this->seen_script($recap)
            . substr($html, $cierre_del_body);
    }

    /**
     * Posición donde van las etiquetas de vista previa: después del `>` que cierra el `<meta charset`.
     *
     * Si por algún motivo no estuviera, después del `<head>`; y si tampoco, al principio.
     *
     * @param string $html Contenido completo.
     *
     * @return int
     */
    private function position_after_charset($html)
    {
        $meta = stripos($html, '<meta charset');

        if ($meta !== false) {
            $cierre = strpos($html, '>', $meta);

            if ($cierre !== false) {
                return $cierre + 1;
            }
        }

        $head = stripos($html, '<head');

        if ($head !== false) {
            $cierre = strpos($html, '>', $head);

            if ($cierre !== false) {
                return $cierre + 1;
            }
        }

        return 0;
    }

    /**
     * Las etiquetas de vista previa (una sola fuente con la página mínima del robot: la vista `recap.vista-previa`).
     *
     * @param ClientRecap $recap Recap publicado.
     *
     * @return string
     */
    public function preview_tags(ClientRecap $recap)
    {
        return view('recap.vista-previa', $this->preview_data($recap, false))->render();
    }

    /**
     * La página mínima que reciben los robots de vista previa: sólo las etiquetas, nunca los datos del recap.
     *
     * @param ClientRecap $recap Recap publicado.
     *
     * @return string
     */
    public function preview_page(ClientRecap $recap)
    {
        return view('recap.vista-previa', $this->preview_data($recap, true))->render();
    }

    /**
     * Datos de la vista de vista previa.
     *
     * @param ClientRecap $recap           Recap publicado.
     * @param bool        $pagina_completa Si se arma la página mínima (true) o sólo las etiquetas (false).
     *
     * @return array
     */
    private function preview_data(ClientRecap $recap, $pagina_completa)
    {
        return [
            'titulo'          => $recap->display_name . ': tu ' . $recap->year . ' en ComercioCity',
            'descripcion'     => 'Un repaso de tu año, listo para ver.',
            'imagen'          => ClientRecap::public_origin() . '/recap-portada',
            'url'             => ClientRecap::public_url_for($recap->token),
            'pagina_completa' => $pagina_completa,
        ];
    }

    /**
     * El aviso de visto que se inserta en la página.
     *
     * Escucha `pointerup`, `click` y `keydown` (sólo Enter, espacio y flecha derecha) con `isTrusted`; una vez por carga manda
     * `navigator.sendBeacon(<link>/visto)` y, si no puede (o no existe: el TypeError se atrapa), `fetch` POST `keepalive`
     * `no-cors`. Todo en try/catch: un fallo del aviso no puede frenar el recap. Independiente del motor del recap. La URL es absoluta: la página corre en un sandbox sin
     * `allow-same-origin` (origen opaco), una ruta relativa no llegaría.
     *
     * @param ClientRecap $recap Recap publicado.
     *
     * @return string Bloque <script> listo para insertar.
     */
    public function seen_script(ClientRecap $recap)
    {
        $url_del_aviso = json_encode(ClientRecap::public_url_for($recap->token) . '/visto', JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return '<script>' . str_replace('__DESTINO__', $url_del_aviso, self::AVISO_JS) . '</script>';
    }

    /* ------------------------------------------------------------------------------------------
     | Cómo se le muestra un recap a Claude (contrato C1)
     |----------------------------------------------------------------------------------------- */

    /**
     * Arma el objeto `Recap` del contrato C1.
     *
     * @param ClientRecap $recap   Fila del recap.
     * @param int|null    $user_id `clients.user_id` del cliente.
     *
     * @return array
     */
    public function recap_as_array(ClientRecap $recap, $user_id)
    {
        $publicado = $recap->is_published();
        $url       = $publicado ? ClientRecap::public_url_for($recap->token) : null;

        return [
            'client_id'       => (int) $recap->client_id,
            'user_id'         => $user_id === null ? null : (int) $user_id,
            'nombre'          => $recap->display_name,
            'year'            => (int) $recap->year,
            'publicado'       => $publicado,
            'url'             => $url,
            'url_de_prueba'   => $url === null ? null : $url . '?prueba=1',
            'bytes'           => $publicado ? (int) $recap->file_bytes : null,
            'publicado_at'    => $publicado && $recap->published_at !== null ? $recap->published_at->toIso8601String() : null,
            'visto'           => $recap->first_viewed_at !== null,
            'visto_at'        => $recap->first_viewed_at === null ? null : $recap->first_viewed_at->toIso8601String(),
            'ultima_vista_at' => $recap->last_viewed_at === null ? null : $recap->last_viewed_at->toIso8601String(),
            'vistas'          => (int) $recap->views_count,
            'sistema'         => [
                'estado'          => $recap->sync_status === null ? ClientRecapSyncService::ESTADO_PENDIENTE : $recap->sync_status,
                'al_dia'          => (int) $recap->synced_version >= (int) $recap->state_version,
                'mensaje'         => $recap->sync_message,
                'sincronizado_at' => $recap->synced_at === null ? null : $recap->synced_at->toIso8601String(),
            ],
        ];
    }
}
